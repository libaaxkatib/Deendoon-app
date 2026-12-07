<?php

namespace Tests\Feature\Backup;

use App\Console\ApplicationSchedule;
use App\Models\BackupRun;
use App\Models\Customer;
use App\Models\CustomerAttachment;
use App\Models\DeletedAttachment;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Backup\FileBackupService;
use Database\Seeders\RoleSeeder;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\UsesBackupDisks;
use Tests\TestCase;

/**
 * The BACKUP-ONLY rollout: the backup system runs on its own scheduler service
 * while the customer-facing jobs (reminders, trial/subscription expiry,
 * notification cleanup, recycle-bin purge) stay switched off. Two locks: the
 * service's SCHEDULER_ROLE=backup, and CORE_SCHEDULER_ENABLED=false, which
 * removes those jobs from every process even if a role is mis-set.
 */
class BackupOnlyRolloutTest extends TestCase
{
    use RefreshDatabase, UsesBackupDisks;

    private const CORE = ['reminders:fire-due', 'subscriptions:expire-trials', 'subscriptions:expire', 'notifications:prune-read', 'attachments:purge-trash'];

    private const TENANT = '01HZZZZZZZZZZZZZZZZZZZZZZZ';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpBackupDisks();
        $this->seed(RoleSeeder::class);
        config(['backup.enabled' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        $this->tearDownBackupDisks();
        parent::tearDown();
    }

    /** @return list<Event> */
    private function build(string $role, bool $coreEnabled): array
    {
        config(['backup.scheduler_role' => $role, 'backup.core_scheduler_enabled' => $coreEnabled]);
        $schedule = new Schedule;
        ApplicationSchedule::register($schedule);

        return $schedule->events();
    }

    /** @param list<Event> $events @return list<string> */
    private function names(array $events): array
    {
        return array_map(fn (Event $e) => $e->command !== null
            ? trim((string) preg_replace('/^.*artisan[\'"]?\s+/', '', $e->command), "'\" ")
            : (string) $e->description, $events);
    }

    /** @return list<string> the commands that would be started at the given UTC moment */
    private function dueAt(string $role, bool $coreEnabled, string $moment): array
    {
        Carbon::setTestNow(Carbon::parse($moment, 'UTC'));
        $this->build($role, $coreEnabled);
        $schedule = new Schedule;
        ApplicationSchedule::register($schedule);

        return $this->names($schedule->dueEvents($this->app)->filter(fn (Event $e) => $e->filtersPass($this->app))->all());
    }

    /** The backup role must read the primary bucket through its own (read-only) disk; here a second local disk over the same files. */
    private function useDedicatedSource(): void
    {
        config(['filesystems.disks.t_source' => config('filesystems.disks.t_primary'), 'backup.source_disk' => 't_source']);
    }

    private function platformAdmin(): User
    {
        $admin = User::factory()->create();
        $admin->assignRole('deendoon_platform_administrator');

        return $admin;
    }

    // --- 1. scheduler isolation ---

    public function test_the_backup_role_runs_only_backup_jobs_and_none_of_the_customer_facing_ones(): void
    {
        foreach ([true, false] as $coreEnabled) {
            $names = $this->names($this->build('backup', $coreEnabled));

            $this->assertEqualsCanonicalizing([
                'backup:files', 'backup:database', 'backup:prune',
                'backup:files --if-overdue', 'backup:database --if-overdue',
                'scheduler-heartbeat-backup',
            ], $names);

            foreach (self::CORE as $job) {
                $this->assertNotContains($job, $names, "{$job} must not run on the backup service");
            }
        }
    }

    public function test_with_the_core_lock_off_no_role_can_schedule_a_customer_facing_job(): void
    {
        foreach (['all', 'core', 'backup', 'typo'] as $role) {
            $names = $this->names($this->build($role, false));

            foreach (self::CORE as $job) {
                $this->assertNotContains($job, $names, "{$job} must not be scheduled with role [{$role}] while CORE_SCHEDULER_ENABLED=false");
            }
        }
    }

    public function test_the_core_lock_leaves_the_backup_jobs_untouched_and_the_default_behaviour_unchanged(): void
    {
        $locked = $this->names($this->build('all', false));
        foreach (['backup:files', 'backup:database', 'backup:prune', 'backup:files --if-overdue', 'backup:database --if-overdue'] as $job) {
            $this->assertContains($job, $locked);
        }

        // Switch off = today's behaviour: everything is scheduled on an `all` service.
        $default = $this->names($this->build('all', true));
        foreach (self::CORE as $job) {
            $this->assertContains($job, $default);
        }
        $this->assertTrue(config('backup.core_scheduler_enabled'), 'the configured default is "enabled"');
    }

    public function test_the_core_role_is_not_needed_for_backup_operations(): void
    {
        $backup = $this->names($this->build('backup', false));
        $core = $this->names($this->build('core', true));

        $this->assertSame([], array_values(array_intersect(array_diff($backup, ['scheduler-heartbeat-backup']), $core)), 'the two roles share no job');
        $this->assertContains('backup:files', $backup);
        $this->assertNotContains('backup:files', $core);
    }

    public function test_on_the_clock_nothing_customer_facing_is_due_in_backup_only_mode(): void
    {
        // Control: with the default (core enabled, `all`) the reminder job IS due at 01:00 and 01:05.
        $this->assertContains('reminders:fire-due', $this->dueAt('all', true, '2026-12-08 01:00:00'));
        $this->assertContains('subscriptions:expire-trials', $this->dueAt('all', true, '2026-12-08 01:00:00'));
        $this->assertContains('subscriptions:expire', $this->dueAt('all', true, '2026-12-08 01:05:00'));

        // Backup-only: at every one of those moments none of them is due on either role.
        foreach (['01:00', '01:05', '01:15', '02:00', '04:30'] as $time) {
            foreach (['all', 'backup'] as $role) {
                $due = $this->dueAt($role, false, "2026-12-08 {$time}:00");
                foreach (self::CORE as $job) {
                    $this->assertNotContains($job, $due, "{$job} due at {$time} with role {$role}");
                }
            }
        }
    }

    public function test_the_schedule_the_application_actually_boots_with_has_no_customer_facing_job_in_backup_only_mode(): void
    {
        // Real console boot (the same path `schedule:work` takes), not a hand-built Schedule.
        config(['backup.core_scheduler_enabled' => false, 'backup.scheduler_role' => 'all']);
        Artisan::call('schedule:list');
        $output = Artisan::output();

        $this->assertStringContainsString('backup:files', $output);
        foreach (self::CORE as $job) {
            $this->assertStringNotContainsString($job, $output);
        }
    }

    // --- backup jobs are due when they should be, in backup-only mode ---

    public function test_the_backup_jobs_run_at_their_times_in_backup_only_mode_including_the_hourly_catch_up(): void
    {
        $this->assertContains('backup:files', $this->dueAt('backup', false, '2026-12-08 03:00:00'));
        $this->assertContains('backup:database', $this->dueAt('backup', false, '2026-12-08 03:30:00'));
        $this->assertContains('backup:prune', $this->dueAt('backup', false, '2026-12-08 04:00:00'));
        $this->assertContains('backup:files --if-overdue', $this->dueAt('backup', false, '2026-12-08 11:30:00'));
        $this->assertContains('backup:database --if-overdue', $this->dueAt('backup', false, '2026-12-08 11:40:00'));
    }

    public function test_every_backup_job_stays_off_while_backup_enabled_is_false(): void
    {
        config(['backup.enabled' => false]);

        foreach (['2026-12-08 03:00:00', '2026-12-08 03:30:00', '2026-12-08 04:00:00', '2026-12-08 11:30:00', '2026-12-08 11:40:00'] as $moment) {
            $due = $this->dueAt('backup', false, $moment);
            $this->assertSame([], array_values(array_filter($due, fn (string $n) => str_starts_with($n, 'backup:'))), "nothing backup-related is due at {$moment}");
        }
    }

    public function test_retention_works_in_backup_only_mode_the_scheduled_prune_command_removes_expired_versions(): void
    {
        $key = 'documents/'.self::TENANT.'/debt_attachments/01ABC.png';
        $this->primary()->put($key, 'precious');
        touch($this->primary()->path($key), 1_700_000_000); // an old file, deleted long after it was written
        $this->assertSame(BackupRun::STATUS_SUCCESS, app(FileBackupService::class)->run()->status);
        $this->primary()->delete($key);
        app(FileBackupService::class)->run();

        // The very command the backup scheduler runs at 04:00, thirty-one days later.
        $this->travelTo(now()->addDays(31));
        $this->artisan('backup:prune')->assertExitCode(0);

        $this->assertSame([], $this->backupDisk()->allFiles('files'), 'versions past retention are removed');
        $this->assertSame([], $this->backupDisk()->allFiles('tombstones'));
    }

    // --- attachment recycle bin without the core scheduler ---

    private function deletedAttachment(): DeletedAttachment
    {
        $tenant = Tenant::factory()->create();
        $owner = User::factory()->create();
        $owner->tenant()->associate($tenant);
        $owner->save();
        $owner->assignRole('admin');
        $customer = Customer::factory()->for($tenant, 'tenant')->create();

        $path = "documents/{$tenant->id}/customer_attachments/contract.pdf";
        $attachment = new CustomerAttachment([
            'customer_id' => $customer->id, 'uploaded_by_user_id' => (string) $owner->id, 'file_path' => $path,
            'original_filename' => 'contract.pdf', 'mime_type' => 'application/pdf', 'file_size' => 6, 'description' => null,
        ]);
        $attachment->tenant_id = $tenant->id;
        $attachment->save();
        $this->primary()->put($path, 'signed');

        Sanctum::actingAs($owner, ['*']);
        $this->deleteJson("/api/v1/customers/{$customer->id}/attachments/{$attachment->id}")->assertOk();

        return DeletedAttachment::firstOrFail();
    }

    public function test_recovering_a_deleted_attachment_needs_no_scheduler_at_all(): void
    {
        config(['backup.core_scheduler_enabled' => false, 'backup.scheduler_role' => 'backup']);
        $item = $this->deletedAttachment();

        $this->artisan('attachments:list-deleted')->assertExitCode(0);
        $this->artisan('attachments:restore-deleted', ['id' => $item->id])->assertExitCode(0);

        $this->assertNotNull($item->fresh()->restored_at);
        $this->assertSame('signed', $this->primary()->get($item->original_path));
    }

    public function test_the_recycle_bin_purge_is_not_scheduled_in_backup_only_mode_but_the_manual_command_still_works(): void
    {
        config(['backup.core_scheduler_enabled' => false]);
        $this->assertNotContains('attachments:purge-trash', $this->names($this->build('all', false)));

        $item = $this->deletedAttachment();
        $this->assertTrue($this->primary()->exists($item->trash_path));

        // Nothing purges it on its own: it is still there well after 30 days...
        $this->travelTo(now()->addDays(45));
        $this->assertTrue($this->primary()->exists($item->trash_path));

        // ...until the operator runs the command by hand (the documented interim step).
        $this->artisan('attachments:purge-trash')->assertExitCode(0);
        $this->assertFalse($this->primary()->exists($item->trash_path));
        $this->assertNull(DeletedAttachment::find($item->id));
    }

    // --- status tooling understands backup-only mode ---

    public function test_a_heartbeat_is_stamped_under_the_backup_key_whenever_core_is_locked_off_whatever_the_role(): void
    {
        foreach (['all', 'backup'] as $role) {
            Cache::forget(ApplicationSchedule::HEARTBEAT_MAIN);
            Cache::forget(ApplicationSchedule::HEARTBEAT_BACKUP);

            $beat = collect($this->build($role, false))->first(fn (Event $e) => str_starts_with((string) $e->description, 'scheduler-heartbeat'));
            $beat->run($this->app);

            $this->assertNotNull(Cache::get(ApplicationSchedule::HEARTBEAT_BACKUP), "role {$role}");
            $this->assertNull(Cache::get(ApplicationSchedule::HEARTBEAT_MAIN), "role {$role} must not pretend the core scheduler is alive");
        }
    }

    public function test_scheduler_status_is_healthy_in_backup_only_mode_when_only_the_backup_heartbeat_exists(): void
    {
        config(['backup.core_scheduler_enabled' => false]);
        Cache::forget(ApplicationSchedule::HEARTBEAT_MAIN);
        Cache::put(ApplicationSchedule::HEARTBEAT_BACKUP, now()->toIso8601String());

        $this->artisan('scheduler:status')
            ->expectsOutputToContain('Backup scheduler heartbeat OK')
            ->expectsOutputToContain('DISABLED by CORE_SCHEDULER_ENABLED=false')
            ->assertExitCode(0);
    }

    public function test_scheduler_status_fails_in_backup_only_mode_when_the_backup_scheduler_is_silent_even_if_a_core_heartbeat_exists(): void
    {
        config(['backup.core_scheduler_enabled' => false]);
        Cache::forget(ApplicationSchedule::HEARTBEAT_BACKUP);
        Cache::put(ApplicationSchedule::HEARTBEAT_MAIN, now()->toIso8601String());

        $this->artisan('scheduler:status')->expectsOutputToContain('on the backup service')->assertExitCode(1);
    }

    public function test_the_default_status_is_unchanged_it_still_expects_the_main_heartbeat(): void
    {
        config(['backup.core_scheduler_enabled' => true]);
        Cache::forget(ApplicationSchedule::HEARTBEAT_MAIN);
        Cache::put(ApplicationSchedule::HEARTBEAT_BACKUP, now()->toIso8601String());

        $this->artisan('scheduler:status')->expectsOutputToContain('nothing is running')->assertExitCode(1);
    }

    public function test_the_scheduler_page_explains_backup_only_mode_and_shows_no_customer_facing_job(): void
    {
        config(['backup.core_scheduler_enabled' => false, 'backup.scheduler_role' => 'all']);
        Cache::put(ApplicationSchedule::HEARTBEAT_BACKUP, now()->toIso8601String());

        $response = $this->actingAs($this->platformAdmin())->get('/admin/system/scheduler');

        $response->assertOk();
        $response->assertSee('Backup-only mode');
        $response->assertSee('Backup scheduler is running');
        $response->assertSee('backup:files');
        $response->assertDontSee('reminders:fire-due');
        $response->assertDontSee('subscriptions:expire-trials');
        $response->assertDontSee('notifications:prune-read');
    }

    public function test_the_scheduler_page_is_unchanged_by_default(): void
    {
        Cache::put(ApplicationSchedule::HEARTBEAT_MAIN, now()->toIso8601String());

        $response = $this->actingAs($this->platformAdmin())->get('/admin/system/scheduler');

        $response->assertOk();
        $response->assertDontSee('Backup-only mode');
        $response->assertSee('reminders:fire-due');
    }

    // --- preflight ---

    public function test_preflight_confirms_the_core_jobs_are_off_and_warns_when_they_could_run_on_this_service(): void
    {
        config(['database.connections.backup_scratch' => [
            'driver' => 'pgsql', 'host' => 'scratch.internal', 'port' => '5432',
            'database' => 'deendoon_scratch_test', 'username' => 'scratch', 'password' => '',
        ]]);

        config(['backup.core_scheduler_enabled' => false, 'backup.scheduler_role' => 'backup']);
        $this->useDedicatedSource();
        $this->artisan('backup:preflight')->expectsOutputToContain('backup-only mode')->assertExitCode(0);

        // A service that would ALSO run reminders and expiry is called out (a warning, not a pass).
        config(['backup.core_scheduler_enabled' => true, 'backup.scheduler_role' => 'all']);
        $this->artisan('backup:preflight')->expectsOutputToContain('would also run reminders')->assertExitCode(0);
    }

    public function test_preflight_fails_in_production_when_the_backup_scheduler_is_not_running(): void
    {
        config(['database.connections.backup_scratch' => [
            'driver' => 'pgsql', 'host' => 'scratch.internal', 'port' => '5432',
            'database' => 'deendoon_scratch_test', 'username' => 'scratch', 'password' => '',
        ], 'backup.core_scheduler_enabled' => false, 'backup.scheduler_role' => 'backup', 'cache.default' => 'database']);
        $this->useDedicatedSource();
        Cache::forget(ApplicationSchedule::HEARTBEAT_BACKUP);
        $this->app['env'] = 'production';

        $this->artisan('backup:preflight')->expectsOutputToContain('scheduler-backup service is not running')->assertExitCode(1);

        Cache::put(ApplicationSchedule::HEARTBEAT_BACKUP, now()->toIso8601String());
        $this->artisan('backup:preflight')->expectsOutputToContain('heartbeat 0 min ago')->assertExitCode(0);
    }
}
