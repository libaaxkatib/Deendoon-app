<?php

namespace Tests\Feature\Backup;

use App\Models\Customer;
use App\Models\CustomerAttachment;
use App\Models\Tenant;
use App\Services\Backup\BackupEncryption;
use App\Services\Backup\BackupException;
use App\Services\Backup\BackupKeys;
use App\Services\Backup\BackupReadKeys;
use App\Services\Backup\FileBackupService;
use App\Services\Backup\FileRestoreService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\UsesBackupDisks;
use Tests\TestCase;

/**
 * Restoring one file, restoring a whole business from the ENCRYPTED backup with
 * an offline key, safety of the target, ownership/database checks, and the
 * check that database references and restored objects agree.
 */
class FileRestoreTest extends TestCase
{
    use RefreshDatabase, UsesBackupDisks;

    private const STRANGER_TENANT = '01ARZ3NDEKTSV4RRFFQ69G5FAV';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpBackupDisks();
    }

    protected function tearDown(): void
    {
        $this->tearDownBackupDisks();
        parent::tearDown();
    }

    private function backup(): void
    {
        app(FileBackupService::class)->run();
    }

    private function restore(): FileRestoreService
    {
        return app(FileRestoreService::class);
    }

    private function attachment(Tenant $tenant, string $name, string $contents): CustomerAttachment
    {
        $customer = Customer::factory()->for($tenant, 'tenant')->create();
        $path = "documents/{$tenant->id}/customer_attachments/{$name}";

        $attachment = new CustomerAttachment([
            'customer_id' => $customer->id,
            'file_path' => $path,
            'original_filename' => $name,
            'mime_type' => 'text/plain',
            'file_size' => strlen($contents),
        ]);
        $attachment->tenant_id = $tenant->id;
        $attachment->save();

        $this->putPrimary($path, $contents, 1_700_000_000);

        return $attachment;
    }

    // --- Individual file restore ---

    public function test_a_single_file_is_restored_under_its_original_key_with_identical_content(): void
    {
        $tenant = Tenant::factory()->create();
        $attachment = $this->attachment($tenant, 'contract.txt', 'the signed contract');
        $this->backup();

        $this->primary()->delete($attachment->file_path); // accidental loss
        $result = $this->restore()->restoreFile($attachment->file_path, 't_restore', $this->readKeys());

        $this->assertSame('restored', $result['status']);
        $this->assertSame('the signed contract', $this->restoreDisk()->get($attachment->file_path));
    }

    public function test_the_secondary_recovery_key_restores_just_as_well(): void
    {
        $tenant = Tenant::factory()->create();
        $attachment = $this->attachment($tenant, 'contract.txt', 'the signed contract');
        $this->backup();

        $result = $this->restore()->restoreFile($attachment->file_path, 't_restore', $this->readKeys('secondary'));

        $this->assertSame('restored', $result['status']);
        $this->assertSame('the signed contract', $this->restoreDisk()->get($attachment->file_path));
    }

    public function test_a_key_that_is_not_a_recipient_restores_nothing(): void
    {
        $tenant = Tenant::factory()->create();
        $attachment = $this->attachment($tenant, 'contract.txt', 'the signed contract');
        $this->backup();

        $stranger = BackupReadKeys::from(BackupEncryption::generateKeyPair()['secret'], [$this->signingKeys['public']]);
        $result = $this->restore()->restoreFile($attachment->file_path, 't_restore', $stranger);

        $this->assertSame('failed', $result['status']);
        $this->assertStringContainsString('not a recipient', $result['message']);
        $this->assertFalse($this->restoreDisk()->exists($attachment->file_path));
    }

    public function test_an_existing_file_is_never_overwritten_unless_asked(): void
    {
        $tenant = Tenant::factory()->create();
        $attachment = $this->attachment($tenant, 'contract.txt', 'original');
        $this->backup();
        $this->restoreDisk()->put($attachment->file_path, 'already here');

        $skipped = $this->restore()->restoreFile($attachment->file_path, 't_restore', $this->readKeys());
        $this->assertSame('skipped_exists', $skipped['status']);
        $this->assertSame('already here', $this->restoreDisk()->get($attachment->file_path));

        $forced = $this->restore()->restoreFile($attachment->file_path, 't_restore', $this->readKeys(), overwrite: true);
        $this->assertSame('restored', $forced['status']);
        $this->assertSame('original', $this->restoreDisk()->get($attachment->file_path));
    }

    public function test_restoring_a_key_that_was_never_backed_up_says_so(): void
    {
        $key = 'documents/'.self::STRANGER_TENANT.'/receipts/RCT-000001.pdf';

        $result = $this->restore()->restoreFile($key, 't_restore', $this->readKeys());

        $this->assertSame('not_found', $result['status']);
        $this->assertFalse($this->restoreDisk()->exists($key));
    }

    public function test_a_file_deleted_from_the_source_can_still_be_restored_within_the_window(): void
    {
        $tenant = Tenant::factory()->create();
        $attachment = $this->attachment($tenant, 'deleted.txt', 'oops I deleted this');
        $this->backup();
        $this->primary()->delete($attachment->file_path);
        $this->backup(); // the deletion is detected and tombstoned

        $result = $this->restore()->restoreFile($attachment->file_path, 't_restore', $this->readKeys());

        $this->assertSame('restored', $result['status']);
        $this->assertTrue($result['deleted_in_source']);
        $this->assertSame('oops I deleted this', $this->restoreDisk()->get($attachment->file_path));
    }

    public function test_an_older_version_can_be_restored_as_of_a_date(): void
    {
        $key = 'branding/'.self::STRANGER_TENANT.'/logo.png';
        $this->putPrimary($key, 'logo v1', 1_700_000_000);
        $this->backup();
        $this->putPrimary($key, 'logo version two', 1_700_500_000);
        $this->backup();

        $latest = $this->restore()->restoreFile($key, 't_restore', $this->readKeys());
        $this->assertSame('logo version two', $this->restoreDisk()->get($key));
        $this->assertSame('restored', $latest['status']);

        $older = $this->restore()->restoreFile($key, 't_restore', $this->readKeys(), overwrite: true, asOf: now()->setTimestamp(1_700_100_000));
        $this->assertSame('restored', $older['status']);
        $this->assertSame('logo v1', $this->restoreDisk()->get($key));

        $tooEarly = $this->restore()->restoreFile($key, 't_restore', $this->readKeys(), overwrite: true, asOf: now()->setTimestamp(1_600_000_000));
        $this->assertSame('not_found', $tooEarly['status']);
    }

    public function test_a_corrupted_backup_copy_is_detected_and_never_restored(): void
    {
        $tenant = Tenant::factory()->create();
        $attachment = $this->attachment($tenant, 'contract.txt', 'the signed contract');
        $this->backup();

        // Silent corruption: flip a byte in the middle of the encrypted object.
        $copy = $this->backupDisk()->allFiles("files/{$attachment->file_path}")[0];
        $bytes = (string) $this->backupDisk()->get($copy);
        $bytes[40] = $bytes[40] === 'A' ? 'B' : 'A';
        $this->backupDisk()->put($copy, $bytes);

        $result = $this->restore()->restoreFile($attachment->file_path, 't_restore', $this->readKeys());

        $this->assertSame('failed', $result['status']);
        $this->assertStringContainsString('failed its checksum', $result['message']);
        $this->assertFalse($this->restoreDisk()->exists($attachment->file_path), 'nothing was written');
    }

    public function test_a_truncated_backup_copy_is_never_restored(): void
    {
        $tenant = Tenant::factory()->create();
        $attachment = $this->attachment($tenant, 'contract.txt', 'the signed contract');
        $this->backup();

        $copy = $this->backupDisk()->allFiles("files/{$attachment->file_path}")[0];
        $this->backupDisk()->put($copy, substr((string) $this->backupDisk()->get($copy), 0, 80));

        $result = $this->restore()->restoreFile($attachment->file_path, 't_restore', $this->readKeys());

        $this->assertSame('failed', $result['status']);
        $this->assertFalse($this->restoreDisk()->exists($attachment->file_path));
    }

    public function test_an_object_forged_with_the_public_keys_but_not_the_signing_key_is_rejected(): void
    {
        $tenant = Tenant::factory()->create();
        $attachment = $this->attachment($tenant, 'contract.txt', 'the signed contract');
        $this->backup();

        // Someone holding only the backup bucket token and the (public) recovery keys writes a
        // perfectly encrypted but unsigned-by-us "newer version" of the file.
        $attacker = BackupEncryption::generateSigningKeyPair();
        $plain = fopen('php://temp', 'w+b');
        fwrite($plain, 'FORGED CONTRACT!!!!!');
        rewind($plain);
        $forged = fopen('php://temp', 'w+b');
        $keys = BackupKeys::fromConfig();
        $result = BackupEncryption::encryptStream($plain, $forged, $keys->recipients, $attacker['secret'], $attachment->file_path);
        rewind($forged);

        $version = gmdate('Ymd\THis\Z', 1_800_000_000).'-20-'.$keys->recipientSetId().'-'.substr($result['sha256'], 0, 16);
        $this->backupDisk()->put("files/{$attachment->file_path}/{$version}", (string) stream_get_contents($forged));

        $restored = $this->restore()->restoreFile($attachment->file_path, 't_restore', $this->readKeys());

        $this->assertSame('failed', $restored['status']);
        $this->assertStringContainsString('signature', $restored['message']);
        $this->assertFalse($this->restoreDisk()->exists($attachment->file_path), 'the forged content never reaches the target');
    }

    public function test_an_object_copied_under_another_key_is_rejected(): void
    {
        $tenant = Tenant::factory()->create();
        $a = $this->attachment($tenant, 'a.txt', 'contents of A');
        $b = $this->attachment($tenant, 'b.txt', 'contents of B');
        $this->backup();

        // Swap: B's backup object is replaced by A's (same name, A's bytes) - the checksum in B's
        // name then fails, and even a re-labelled one fails the signature/context binding.
        $aCopy = $this->backupDisk()->allFiles("files/{$a->file_path}")[0];
        $bCopy = $this->backupDisk()->allFiles("files/{$b->file_path}")[0];
        $this->backupDisk()->put($bCopy, (string) $this->backupDisk()->get($aCopy));

        $result = $this->restore()->restoreFile($b->file_path, 't_restore', $this->readKeys());

        $this->assertSame('failed', $result['status']);
        $this->assertFalse($this->restoreDisk()->exists($b->file_path));
    }

    // --- Target safety ---

    public function test_restoring_into_the_production_files_location_is_refused_by_default(): void
    {
        $tenant = Tenant::factory()->create();
        $attachment = $this->attachment($tenant, 'contract.txt', 'x');
        $this->backup();

        $this->expectException(BackupException::class);
        $this->expectExceptionMessage('PRODUCTION files location');

        $this->restore()->restoreFile($attachment->file_path, 't_primary', $this->readKeys());
    }

    public function test_a_production_restore_works_only_when_explicitly_allowed_and_still_will_not_overwrite(): void
    {
        $tenant = Tenant::factory()->create();
        $attachment = $this->attachment($tenant, 'contract.txt', 'the signed contract');
        $this->backup();

        $skipped = $this->restore()->restoreFile($attachment->file_path, 't_primary', $this->readKeys(), allowProduction: true);
        $this->assertSame('skipped_exists', $skipped['status'], 'production data is not overwritten even when allowed');

        $this->primary()->delete($attachment->file_path);
        $restored = $this->restore()->restoreFile($attachment->file_path, 't_primary', $this->readKeys(), allowProduction: true);
        $this->assertSame('restored', $restored['status']);
        $this->assertTrue($restored['referenced']);
        $this->assertSame('the signed contract', $this->primary()->get($attachment->file_path));
    }

    public function test_the_backup_location_can_never_be_a_restore_target(): void
    {
        $this->expectException(BackupException::class);
        $this->expectExceptionMessage('backup location itself');

        $this->restore()->restoreFile('documents/'.self::STRANGER_TENANT.'/receipts/a.pdf', 't_backup', $this->readKeys(), allowProduction: true);
    }

    public function test_overwriting_a_live_production_file_needs_the_exact_key_as_confirmation(): void
    {
        $tenant = Tenant::factory()->create();
        $attachment = $this->attachment($tenant, 'contract.txt', 'the signed contract');
        $this->backup();
        $this->primary()->put($attachment->file_path, 'damaged live copy!!');

        foreach ([null, '', 'yes', $attachment->file_path.'x', 'documents/other'] as $wrong) {
            try {
                $this->restore()->restoreFile($attachment->file_path, 't_primary', $this->readKeys(), overwrite: true, allowProduction: true, overwriteConfirmation: $wrong);
                $this->fail('A production overwrite must not proceed with confirmation '.var_export($wrong, true));
            } catch (BackupException $e) {
                $this->assertStringContainsString('explicit confirmation', $e->getMessage());
            }
        }
        $this->assertSame('damaged live copy!!', $this->primary()->get($attachment->file_path), 'nothing was overwritten');

        $done = $this->restore()->restoreFile($attachment->file_path, 't_primary', $this->readKeys(), overwrite: true, allowProduction: true, overwriteConfirmation: $attachment->file_path);

        $this->assertSame('restored', $done['status']);
        $this->assertSame('the signed contract', $this->primary()->get($attachment->file_path));

        // The live object that was replaced was first set aside, so the overwrite is reversible.
        $aside = collect($this->restoreDisk()->allFiles('overwritten-by-restore'))->first(fn ($p) => str_ends_with($p, $attachment->file_path));
        $this->assertNotNull($aside);
        $this->assertSame('damaged live copy!!', $this->restoreDisk()->get($aside));
    }

    public function test_overwriting_an_isolated_test_location_needs_no_confirmation(): void
    {
        $tenant = Tenant::factory()->create();
        $attachment = $this->attachment($tenant, 'contract.txt', 'original');
        $this->backup();
        $this->restoreDisk()->put($attachment->file_path, 'older');

        $result = $this->restore()->restoreFile($attachment->file_path, 't_restore', $this->readKeys(), overwrite: true);

        $this->assertSame('restored', $result['status']);
    }

    // --- Ownership and database references ---

    public function test_a_production_restore_refuses_a_file_no_database_row_references(): void
    {
        $tenant = Tenant::factory()->create();
        $key = "documents/{$tenant->id}/customer_attachments/orphan.txt";
        $this->putPrimary($key, 'no row for me', 1_700_000_000);
        $this->backup();
        $this->primary()->delete($key);

        $refused = $this->restore()->restoreFile($key, 't_primary', $this->readKeys(), allowProduction: true);

        $this->assertSame('refused', $refused['status']);
        $this->assertFalse($refused['referenced']);
        $this->assertFalse($this->primary()->exists($key));

        $allowed = $this->restore()->restoreFile($key, 't_primary', $this->readKeys(), allowProduction: true, allowUnreferenced: true);
        $this->assertSame('restored', $allowed['status']);
    }

    public function test_an_unreferenced_file_can_still_be_restored_into_an_isolated_location_for_inspection(): void
    {
        $tenant = Tenant::factory()->create();
        $key = "documents/{$tenant->id}/customer_attachments/orphan.txt";
        $this->putPrimary($key, 'no row for me', 1_700_000_000);
        $this->backup();

        $result = $this->restore()->restoreFile($key, 't_restore', $this->readKeys());

        $this->assertSame('restored', $result['status']);
        $this->assertFalse($result['referenced']);
    }

    public function test_a_production_restore_refuses_a_file_whose_database_row_belongs_to_another_business(): void
    {
        $acme = Tenant::factory()->create();
        $other = Tenant::factory()->create();
        // A row of ACME points at a file stored under OTHER's prefix.
        $customer = Customer::factory()->for($acme, 'tenant')->create();
        $path = "documents/{$other->id}/customer_attachments/crossed.txt";
        $row = new CustomerAttachment(['customer_id' => $customer->id, 'file_path' => $path, 'original_filename' => 'crossed.txt', 'mime_type' => 'text/plain', 'file_size' => 7]);
        $row->tenant_id = $acme->id;
        $row->save();
        $this->putPrimary($path, 'crossed', 1_700_000_000);
        $this->backup();
        $this->primary()->delete($path);

        $result = $this->restore()->restoreFile($path, 't_primary', $this->readKeys(), allowProduction: true);

        $this->assertSame('refused', $result['status']);
        $this->assertStringContainsString('different business', $result['message']);
        $this->assertFalse($this->primary()->exists($path));
    }

    public function test_a_production_restore_for_a_business_that_does_not_exist_is_refused(): void
    {
        $key = 'documents/'.self::STRANGER_TENANT.'/receipts/RCT-000001.pdf';
        $this->putPrimary($key, 'ghost', 1_700_000_000);
        $this->backup();
        $this->primary()->delete($key);

        $this->expectException(BackupException::class);
        $this->expectExceptionMessage('No business');

        $this->restore()->restoreFile($key, 't_primary', $this->readKeys(), allowProduction: true);
    }

    public function test_a_key_that_is_not_a_customer_file_key_is_refused(): void
    {
        $this->expectException(BackupException::class);
        $this->expectExceptionMessage('not a customer file key');

        $this->restore()->restoreFile('trash/'.self::STRANGER_TENANT.'/x/y.png', 't_restore', $this->readKeys());
    }

    // --- Business-level restore ---

    public function test_all_files_of_one_business_are_restored_and_no_other_business_is_touched(): void
    {
        $acme = Tenant::factory()->create();
        $other = Tenant::factory()->create();
        $this->attachment($acme, 'a.txt', 'acme a');
        $this->attachment($acme, 'b.txt', 'acme b');
        $this->putPrimary("branding/{$acme->id}/logo.png", 'acme logo', 1_700_000_000);
        $this->attachment($other, 'c.txt', 'other c');
        $this->backup();

        $result = $this->restore()->restoreBusiness($acme->id, 't_restore', $this->readKeys());

        $this->assertSame(3, $result['restored']);
        $this->assertSame(0, $result['failed']);
        $this->assertSame('acme a', $this->restoreDisk()->get("documents/{$acme->id}/customer_attachments/a.txt"));
        $this->assertSame('acme logo', $this->restoreDisk()->get("branding/{$acme->id}/logo.png"));
        $this->assertFalse($this->restoreDisk()->exists("documents/{$other->id}/customer_attachments/c.txt"));
    }

    public function test_business_restore_skips_deleted_files_unless_they_are_requested(): void
    {
        $acme = Tenant::factory()->create();
        $kept = $this->attachment($acme, 'kept.txt', 'kept');
        $gone = $this->attachment($acme, 'gone.txt', 'gone');
        $this->backup();
        $this->primary()->delete($gone->file_path);
        $this->backup();

        $default = $this->restore()->restoreBusiness($acme->id, 't_restore', $this->readKeys());
        $this->assertSame(1, $default['restored']);
        $this->assertFalse($this->restoreDisk()->exists($gone->file_path));

        $withDeleted = $this->restore()->restoreBusiness($acme->id, 't_restore', $this->readKeys(), includeDeleted: true);
        $this->assertSame(1, $withDeleted['restored']);
        $this->assertSame(1, $withDeleted['skipped_exists']);
        $this->assertTrue($this->restoreDisk()->exists($gone->file_path));
        $this->assertTrue($this->restoreDisk()->exists($kept->file_path));
    }

    public function test_business_restore_rejects_invalid_business_ids_before_touching_anything(): void
    {
        $acme = Tenant::factory()->create();
        $this->attachment($acme, 'a.txt', 'acme a');
        $this->backup();

        foreach (['', ' ', '*', '../', 'documents', 'tenant-1', substr($acme->id, 0, 10), $acme->id.'/extra', $acme->id.'0'] as $invalid) {
            try {
                $this->restore()->restoreBusiness($invalid, 't_restore', $this->readKeys());
                $this->fail('The id '.var_export($invalid, true).' must be rejected');
            } catch (BackupException $e) {
                $this->assertStringContainsString('not a valid business id', $e->getMessage());
            }
        }

        $this->assertSame([], $this->restoreDisk()->allFiles(), 'nothing was restored');
    }

    public function test_a_business_that_no_longer_exists_can_be_restored_into_an_isolated_location_with_a_warning(): void
    {
        // Files of a business whose database rows are gone (deleted, or the database was lost).
        $this->putPrimary('documents/'.self::STRANGER_TENANT.'/customer_attachments/a.txt', 'acme a', 1_700_000_000);
        $this->backup();

        $result = $this->restore()->restoreBusiness(self::STRANGER_TENANT, 't_restore', $this->readKeys());

        $this->assertFalse($result['tenant_exists']);
        $this->assertSame(1, $result['restored']);
        $this->assertNotEmpty($result['warnings']);
    }

    public function test_a_production_business_restore_for_a_missing_business_is_refused(): void
    {
        $this->expectException(BackupException::class);
        $this->expectExceptionMessage('No business');

        $this->restore()->restoreBusiness(self::STRANGER_TENANT, 't_primary', $this->readKeys(), allowProduction: true);
    }

    public function test_a_production_business_restore_overwrite_needs_the_business_id_as_confirmation(): void
    {
        $acme = Tenant::factory()->create();
        $a = $this->attachment($acme, 'a.txt', 'acme a');
        $this->backup();
        $this->primary()->put($a->file_path, 'damaged');

        try {
            $this->restore()->restoreBusiness($acme->id, 't_primary', $this->readKeys(), overwrite: true, allowProduction: true);
            $this->fail('A production overwrite must need a confirmation');
        } catch (BackupException $e) {
            $this->assertStringContainsString($acme->id, $e->getMessage());
        }
        $this->assertSame('damaged', $this->primary()->get($a->file_path));

        $result = $this->restore()->restoreBusiness($acme->id, 't_primary', $this->readKeys(), overwrite: true, allowProduction: true, overwriteConfirmation: $acme->id);

        $this->assertSame(1, $result['restored']);
        $this->assertSame('acme a', $this->primary()->get($a->file_path));
    }

    // --- Database references vs objects ---

    public function test_after_a_disaster_restore_every_database_reference_has_its_object(): void
    {
        $acme = Tenant::factory()->create();
        $this->attachment($acme, 'a.txt', 'acme a');
        $this->attachment($acme, 'b.txt', 'acme b');
        $this->backup();

        // Disaster: the primary bucket loses everything for this business.
        $this->primary()->deleteDirectory("documents/{$acme->id}");
        $before = $this->restore()->verifyDisk('t_primary', $acme->id);
        $this->assertCount(2, $before['missing']);

        // Restore into an isolated disk and verify THERE (production untouched).
        $this->restore()->restoreBusiness($acme->id, 't_restore', $this->readKeys());
        $after = $this->restore()->verifyDisk('t_restore', $acme->id);

        $this->assertSame(2, $after['checked']);
        $this->assertSame(2, $after['ok']);
        $this->assertSame([], $after['missing']);
        $this->assertSame([], $after['size_mismatch']);
        $this->assertSame([], $after['unreferenced']);
        $this->assertFalse($this->primary()->exists("documents/{$acme->id}/customer_attachments/a.txt"), 'production was not written to');
    }

    public function test_verification_reports_missing_wrong_size_and_unreferenced_objects(): void
    {
        $acme = Tenant::factory()->create();
        $missing = $this->attachment($acme, 'missing.txt', 'will vanish');
        $wrong = $this->attachment($acme, 'wrong.txt', 'right size');
        $this->attachment($acme, 'fine.txt', 'fine');
        $this->primary()->delete($missing->file_path);
        $this->primary()->put($wrong->file_path, 'much longer than the recorded size');
        $this->primary()->put("documents/{$acme->id}/customer_attachments/stray.txt", 'no database row');

        $report = $this->restore()->verifyDisk('t_primary', $acme->id);

        $this->assertSame(3, $report['checked']);
        $this->assertSame(1, $report['ok']);
        $this->assertSame([$missing->file_path], $report['missing']);
        $this->assertSame([$wrong->file_path], $report['size_mismatch']);
        $this->assertSame(["documents/{$acme->id}/customer_attachments/stray.txt"], $report['unreferenced']);
    }

    public function test_backup_coverage_reports_database_references_that_are_not_backed_up_without_any_key(): void
    {
        $acme = Tenant::factory()->create();
        $this->attachment($acme, 'one.txt', 'one');
        $this->backup();
        $two = $this->attachment($acme, 'two.txt', 'two'); // added after the last backup

        $report = $this->restore()->verifyBackup($acme->id);

        $this->assertSame(2, $report['checked']);
        $this->assertSame(1, $report['ok'], 'sizes are compared using the plaintext size recorded in the object name');
        $this->assertSame([$two->file_path], $report['missing']);
    }
}
