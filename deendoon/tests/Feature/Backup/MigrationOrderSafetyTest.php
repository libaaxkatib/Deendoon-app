<?php

namespace Tests\Feature\Backup;

use App\Console\Commands\AttachmentsPurgeTrash;
use App\Models\BackupRun;
use App\Models\Customer;
use App\Models\CustomerAttachment;
use App\Models\Tenant;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Database\Seeders\SubscriptionPlanSeeder;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\UsesBackupDisks;
use Tests\TestCase;

/**
 * Deploy-order safety: the application code can go live before the three new
 * tables exist (the migration runs as a separate step). Until it has run,
 * everything that existed before must behave exactly as before, and nothing
 * new may fail loudly or break a page.
 */
class MigrationOrderSafetyTest extends TestCase
{
    use RefreshDatabase, UsesBackupDisks;

    private Tenant $tenant;

    private User $owner;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpBackupDisks();
        $this->seed(RoleSeeder::class);

        $this->tenant = Tenant::factory()->create();
        $this->owner = User::factory()->create();
        $this->owner->tenant()->associate($this->tenant);
        $this->owner->save();
        $this->owner->assignRole('admin');
        $this->customer = Customer::factory()->for($this->tenant, 'tenant')->create();
    }

    protected function tearDown(): void
    {
        $this->tearDownBackupDisks();
        parent::tearDown();
    }

    private function attachment(?User $uploader = null): CustomerAttachment
    {
        $path = "documents/{$this->tenant->id}/customer_attachments/contract.pdf";
        $attachment = new CustomerAttachment([
            'customer_id' => $this->customer->id,
            'uploaded_by_user_id' => (string) ($uploader ?? $this->owner)->id,
            'file_path' => $path,
            'original_filename' => 'contract.pdf',
            'mime_type' => 'application/pdf',
            'file_size' => 15,
        ]);
        $attachment->tenant_id = $this->tenant->id;
        $attachment->save();
        $this->primary()->put($path, 'signed contract');

        return $attachment;
    }

    private function dropNewTables(): void
    {
        foreach (['deleted_attachments', 'backup_runs', 'scheduled_task_runs'] as $table) {
            Schema::drop($table);
        }
    }

    private function platformAdmin(): User
    {
        $admin = User::factory()->create();
        $admin->assignRole('deendoon_platform_administrator');

        return $admin;
    }

    // --- attachment deletion before the recycle-bin table exists ---

    public function test_deleting_an_attachment_works_exactly_as_before_when_the_recycle_bin_table_is_missing(): void
    {
        $attachment = $this->attachment();
        $this->dropNewTables();
        Sanctum::actingAs($this->owner, ['*']);

        $this->deleteJson("/api/v1/customers/{$this->customer->id}/attachments/{$attachment->id}")
            ->assertOk()
            ->assertJsonPath('message', 'Attachment deleted successfully');

        $this->assertDatabaseMissing('customer_attachments', ['id' => $attachment->id]);
        $this->assertFalse($this->primary()->exists($attachment->file_path), 'the file is removed as it always was');
        $this->assertSame([], $this->primary()->allFiles('trash'), 'there is simply no recycle bin yet');
        $this->assertTrue(
            DB::table('audit_log')->where('entity_id', $attachment->id)->exists(),
            'the audit trail entry is still written, in the same transaction',
        );
    }

    public function test_the_deletion_rules_are_unchanged_before_the_migration_only_the_uploader_may_delete(): void
    {
        $someoneElse = User::factory()->create();
        $someoneElse->tenant()->associate($this->tenant);
        $someoneElse->save();
        $someoneElse->assignRole('admin');
        $attachment = $this->attachment(uploader: $someoneElse);
        $this->dropNewTables();
        Sanctum::actingAs($this->owner, ['*']);

        $this->deleteJson("/api/v1/customers/{$this->customer->id}/attachments/{$attachment->id}")->assertForbidden();

        $this->assertDatabaseHas('customer_attachments', ['id' => $attachment->id]);
        $this->assertTrue($this->primary()->exists($attachment->file_path));
    }

    public function test_another_business_still_cannot_delete_the_attachment_before_the_migration(): void
    {
        $attachment = $this->attachment();
        $this->dropNewTables();

        $stranger = User::factory()->create();
        $stranger->tenant()->associate(Tenant::factory()->create());
        $stranger->save();
        $stranger->assignRole('admin');
        Sanctum::actingAs($stranger, ['*']);

        $this->deleteJson("/api/v1/customers/{$this->customer->id}/attachments/{$attachment->id}")->assertNotFound();

        $this->assertDatabaseHas('customer_attachments', ['id' => $attachment->id]);
    }

    public function test_once_the_migration_has_run_the_same_endpoint_uses_the_recycle_bin(): void
    {
        $attachment = $this->attachment();
        Sanctum::actingAs($this->owner, ['*']);

        $this->deleteJson("/api/v1/customers/{$this->customer->id}/attachments/{$attachment->id}")->assertOk();

        $this->assertDatabaseMissing('customer_attachments', ['id' => $attachment->id]);
        $this->assertDatabaseHas('deleted_attachments', ['original_id' => $attachment->id, 'tenant_id' => $this->tenant->id]);
        $this->assertCount(1, $this->primary()->allFiles('trash'));
    }

    // --- scheduled jobs and commands before the migration ---

    public function test_the_nightly_recycle_bin_purge_does_not_fail_before_the_migration(): void
    {
        $this->dropNewTables();

        $this->artisan('attachments:purge-trash')->expectsOutputToContain('not installed yet')->assertExitCode(0);
        $this->assertInstanceOf(AttachmentsPurgeTrash::class, Artisan::all()['attachments:purge-trash']);
    }

    public function test_the_backup_commands_explain_that_the_migration_is_missing_instead_of_pretending(): void
    {
        $this->dropNewTables();

        $this->artisan('backup:status')->expectsOutputToContain('migrate --force')->assertExitCode(1);
        $this->artisan('scheduler:status')->expectsOutputToContain('migrate --force')->assertExitCode(1);
        $this->artisan('backup:preflight', ['--skip-write' => true])->expectsOutputToContain('missing: ')->assertExitCode(1);
    }

    public function test_recording_scheduler_runs_never_breaks_a_job_when_the_history_table_is_missing(): void
    {
        $this->dropNewTables();
        Artisan::call('schedule:list');
        $event = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains((string) $e->command, 'reminders:fire-due'));

        event(new ScheduledTaskStarting($event));
        event(new ScheduledTaskFinished($event, 0.1));
        event(new ScheduledTaskFailed($event, new \RuntimeException('x')));

        $this->addToAssertionCount(1); // no exception reached the scheduler
    }

    public function test_the_existing_scheduled_jobs_do_not_depend_on_the_new_tables(): void
    {
        $this->dropNewTables();

        // The business jobs run as they always did.
        $this->artisan('reminders:fire-due')->assertExitCode(0);
        $this->seed(SubscriptionPlanSeeder::class);
        $this->artisan('subscriptions:expire-trials')->assertExitCode(0);
        $this->artisan('subscriptions:expire')->assertExitCode(0);
        $this->artisan('notifications:prune-read')->assertExitCode(0);
    }

    // --- the admin scheduler page ---

    public function test_the_scheduler_page_opens_and_explains_when_the_history_tables_are_missing(): void
    {
        $this->dropNewTables();

        $this->actingAs($this->platformAdmin())->get('/admin/system/scheduler')
            ->assertOk()
            ->assertSee('history tables are not installed yet')
            ->assertSee('php artisan migrate --force')
            ->assertSee('reminders:fire-due');
    }

    public function test_the_scheduler_page_shows_backup_runs_and_their_warnings(): void
    {
        Cache::put('scheduler:heartbeat', now()->toIso8601String());
        BackupRun::begin('files')->succeed(['warnings' => ['DELETION GUARD: the source listing is missing 6 of the 6 files']]);
        BackupRun::begin('database')->fail('pg_dump failed (exit status 1)');

        $this->actingAs($this->platformAdmin())->get('/admin/system/scheduler')
            ->assertOk()
            ->assertSee('Backups')
            ->assertSee('Warning')
            ->assertSee('DELETION GUARD')
            ->assertSee('pg_dump failed');
    }

    public function test_the_scheduler_page_warns_when_the_cache_is_not_shared_between_services(): void
    {
        config(['cache.default' => 'array']);

        $this->actingAs($this->platformAdmin())->get('/admin/system/scheduler')
            ->assertOk()
            ->assertSee('is not shared between services');

        config(['cache.default' => 'database']);

        $this->actingAs($this->platformAdmin())->get('/admin/system/scheduler')
            ->assertOk()
            ->assertDontSee('is not shared between services');
    }
}
