<?php

namespace Tests\Feature\Backup;

use App\Models\BackupRun;
use App\Models\Customer;
use App\Models\CustomerAttachment;
use App\Models\DeletedAttachment;
use App\Models\Tenant;
use App\Models\User;
use App\Services\AttachmentTrashService;
use App\Services\Backup\BackupException;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Tests\Concerns\UsesBackupDisks;
use Tests\TestCase;

/**
 * The 30-day recycle bin for deleted attachments: deleting through the real
 * API endpoint, restoring with full ownership/metadata, expiry, and that a
 * failure never loses the file.
 */
class AttachmentTrashTest extends TestCase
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

    private function attachment(string $name = 'contract.pdf', string $contents = 'signed contract'): CustomerAttachment
    {
        $path = "documents/{$this->tenant->id}/customer_attachments/{$name}";
        $attachment = new CustomerAttachment([
            'customer_id' => $this->customer->id,
            'uploaded_by_user_id' => (string) $this->owner->id,
            'file_path' => $path,
            'original_filename' => $name,
            'mime_type' => 'application/pdf',
            'file_size' => strlen($contents),
            'description' => 'ID card',
        ]);
        $attachment->tenant_id = $this->tenant->id;
        $attachment->save();
        $this->primary()->put($path, $contents);

        return $attachment;
    }

    private function trash(): AttachmentTrashService
    {
        return app(AttachmentTrashService::class);
    }

    public function test_deleting_through_the_api_moves_the_file_and_row_to_the_recycle_bin_instead_of_destroying_them(): void
    {
        $attachment = $this->attachment();
        Sanctum::actingAs($this->owner, ['*']);

        $this->deleteJson("/api/v1/customers/{$this->customer->id}/attachments/{$attachment->id}")->assertOk();

        // Gone from the app, as before...
        $this->assertDatabaseMissing('customer_attachments', ['id' => $attachment->id]);
        $this->assertFalse($this->primary()->exists($attachment->file_path));

        // ...but recoverable: full row saved, file kept in the bin.
        $item = DeletedAttachment::firstOrFail();
        $this->assertSame($attachment->id, $item->original_id);
        $this->assertSame($this->tenant->id, $item->tenant_id);
        $this->assertSame('customer_attachment', $item->attachment_type);
        $this->assertTrue($this->primary()->exists($item->trash_path));
        $this->assertSame('signed contract', $this->primary()->get($item->trash_path));
        $this->assertStringStartsWith("trash/{$this->tenant->id}/", $item->trash_path);
        $this->assertEqualsWithDelta(30, now()->diffInDays($item->purge_after), 1);
    }

    public function test_a_deleted_attachment_no_longer_counts_toward_the_storage_quota(): void
    {
        $attachment = $this->attachment();
        Sanctum::actingAs($this->owner, ['*']);

        $this->deleteJson("/api/v1/customers/{$this->customer->id}/attachments/{$attachment->id}")->assertOk();

        $this->assertSame(0, (int) CustomerAttachment::withoutGlobalScopes()->where('tenant_id', $this->tenant->id)->sum('file_size'));
    }

    public function test_restoring_puts_back_the_exact_record_and_file_for_the_same_business(): void
    {
        $attachment = $this->attachment();
        $original = CustomerAttachment::withoutGlobalScopes()->find($attachment->id)->getAttributes();
        Sanctum::actingAs($this->owner, ['*']);
        $this->deleteJson("/api/v1/customers/{$this->customer->id}/attachments/{$attachment->id}")->assertOk();
        $item = DeletedAttachment::firstOrFail();

        $restored = $this->trash()->restore($item);

        $this->assertNotNull($restored->restored_at);
        $row = CustomerAttachment::withoutGlobalScopes()->find($attachment->id);
        $this->assertNotNull($row, 'the original row is back under its original id');
        foreach (['tenant_id', 'customer_id', 'uploaded_by_user_id', 'file_path', 'original_filename', 'mime_type', 'file_size', 'description'] as $column) {
            $this->assertEquals($original[$column], $row->getAttribute($column), $column);
        }
        $this->assertSame($this->tenant->id, $row->tenant_id, 'ownership is preserved');
        $this->assertSame('signed contract', $this->primary()->get($attachment->file_path));
        $this->assertFalse($this->primary()->exists($item->trash_path), 'the bin copy is cleaned up');
    }

    public function test_a_restored_attachment_is_visible_through_the_api_again(): void
    {
        $attachment = $this->attachment();
        Sanctum::actingAs($this->owner, ['*']);
        $this->deleteJson("/api/v1/customers/{$this->customer->id}/attachments/{$attachment->id}")->assertOk();
        $this->getJson("/api/v1/customers/{$this->customer->id}/attachments")->assertOk()->assertJsonCount(0, 'data');

        $this->trash()->restore(DeletedAttachment::firstOrFail());

        $this->getJson("/api/v1/customers/{$this->customer->id}/attachments")->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_restoring_never_overwrites_a_file_that_now_exists_at_the_original_location(): void
    {
        $attachment = $this->attachment();
        Sanctum::actingAs($this->owner, ['*']);
        $this->deleteJson("/api/v1/customers/{$this->customer->id}/attachments/{$attachment->id}")->assertOk();
        $this->primary()->put($attachment->file_path, 'someone else put this here');
        $item = DeletedAttachment::firstOrFail();

        try {
            $this->trash()->restore($item);
            $this->fail('Restore should have refused.');
        } catch (BackupException $e) {
            $this->assertStringContainsString('not overwritten', $e->getMessage());
        }
        $this->assertSame('someone else put this here', $this->primary()->get($attachment->file_path));
        $this->assertDatabaseMissing('customer_attachments', ['id' => $attachment->id]);

        $this->trash()->restore($item, replaceExistingFile: true);
        $this->assertSame('signed contract', $this->primary()->get($attachment->file_path));
    }

    public function test_an_attachment_cannot_be_restored_twice(): void
    {
        $attachment = $this->attachment();
        Sanctum::actingAs($this->owner, ['*']);
        $this->deleteJson("/api/v1/customers/{$this->customer->id}/attachments/{$attachment->id}")->assertOk();
        $item = DeletedAttachment::firstOrFail();

        $this->trash()->restore($item);

        $this->expectException(BackupException::class);
        $this->trash()->restore($item->refresh());
    }

    // --- 30-day expiry ---

    public function test_nothing_is_purged_inside_the_30_day_window_and_everything_after_it(): void
    {
        $attachment = $this->attachment();
        Sanctum::actingAs($this->owner, ['*']);
        $this->deleteJson("/api/v1/customers/{$this->customer->id}/attachments/{$attachment->id}")->assertOk();
        $trashPath = DeletedAttachment::firstOrFail()->trash_path;

        $early = $this->trash()->purgeExpired(now()->addDays(29));
        $this->assertSame(0, $early->summary['purged']);
        $this->assertTrue($this->primary()->exists($trashPath));
        $this->assertSame(1, DeletedAttachment::count());

        $late = $this->trash()->purgeExpired(now()->addDays(31));
        $this->assertSame(BackupRun::STATUS_SUCCESS, $late->status);
        $this->assertSame(1, $late->summary['purged']);
        $this->assertFalse($this->primary()->exists($trashPath), 'the expired recovery copy is removed');
        $this->assertSame(0, DeletedAttachment::count());
    }

    public function test_purging_never_touches_live_attachments_or_other_businesses_files(): void
    {
        $deleted = $this->attachment('deleted.pdf', 'bye');
        $live = $this->attachment('live.pdf', 'still in use');
        Sanctum::actingAs($this->owner, ['*']);
        $this->deleteJson("/api/v1/customers/{$this->customer->id}/attachments/{$deleted->id}")->assertOk();

        $this->trash()->purgeExpired(now()->addDays(400));

        $this->assertTrue($this->primary()->exists($live->file_path));
        $this->assertDatabaseHas('customer_attachments', ['id' => $live->id]);
    }

    public function test_a_restored_attachments_bookkeeping_row_is_cleaned_up_after_the_retention_period(): void
    {
        $attachment = $this->attachment();
        Sanctum::actingAs($this->owner, ['*']);
        $this->deleteJson("/api/v1/customers/{$this->customer->id}/attachments/{$attachment->id}")->assertOk();
        $this->trash()->restore(DeletedAttachment::firstOrFail());

        $run = $this->trash()->purgeExpired(now()->addDays(31));

        $this->assertSame(1, $run->summary['restored_rows_removed']);
        $this->assertSame(0, DeletedAttachment::count());
        $this->assertDatabaseHas('customer_attachments', ['id' => $attachment->id]);
    }

    // --- Failure safety ---

    public function test_if_the_deletion_fails_the_file_and_record_are_left_exactly_as_they_were(): void
    {
        $attachment = $this->attachment();

        try {
            $this->trash()->trash(
                CustomerAttachment::withoutGlobalScopes()->find($attachment->id),
                'customer_attachment',
                $this->owner,
                function () {
                    throw new RuntimeException('audit log unavailable');
                },
            );
            $this->fail('The failure should propagate.');
        } catch (RuntimeException $e) {
            $this->assertSame('audit log unavailable', $e->getMessage());
        }

        $this->assertDatabaseHas('customer_attachments', ['id' => $attachment->id]);
        $this->assertSame('signed contract', $this->primary()->get($attachment->file_path));
        $this->assertSame(0, DeletedAttachment::count());
        $this->assertSame([], $this->primary()->allFiles('trash'), 'no stray copy left in the bin');
    }

    public function test_an_attachment_whose_file_was_already_lost_can_still_be_deleted_and_its_record_restored(): void
    {
        $attachment = $this->attachment();
        $this->primary()->delete($attachment->file_path); // the historical "file is gone" case
        Sanctum::actingAs($this->owner, ['*']);

        $this->deleteJson("/api/v1/customers/{$this->customer->id}/attachments/{$attachment->id}")->assertOk();
        $item = DeletedAttachment::firstOrFail();
        $this->assertNull($item->trash_path);

        $this->trash()->restore($item);
        $this->assertDatabaseHas('customer_attachments', ['id' => $attachment->id]);
    }

    public function test_the_recycle_bin_is_not_part_of_the_file_inventory_the_app_serves(): void
    {
        $attachment = $this->attachment();
        Sanctum::actingAs($this->owner, ['*']);
        $this->deleteJson("/api/v1/customers/{$this->customer->id}/attachments/{$attachment->id}")->assertOk();

        // A recycled file is not downloadable through the app: its row is gone.
        $this->getJson("/api/v1/customers/{$this->customer->id}/attachments/{$attachment->id}/download")->assertStatus(404);
    }
}
