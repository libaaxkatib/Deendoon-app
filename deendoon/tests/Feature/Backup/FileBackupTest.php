<?php

namespace Tests\Feature\Backup;

use App\Models\BackupRun;
use App\Services\Backup\BackupEncryption;
use App\Services\Backup\BackupException;
use App\Services\Backup\FileBackupService;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\Concerns\UsesBackupDisks;
use Tests\TestCase;

/**
 * Daily file backup: what gets copied (encrypted, under the original key), what
 * a second run does, deletions/overwrites, the mass-deletion guard, failure
 * handling and the 30-day retention. All against isolated local disks.
 */
class FileBackupTest extends TestCase
{
    use RefreshDatabase, UsesBackupDisks;

    private const TENANT = '01TENANTAAAAAAAAAAAAAAAAAA';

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

    private function service(): FileBackupService
    {
        return app(FileBackupService::class);
    }

    /** @return list<string> backup object paths under files/ */
    private function backedUp(): array
    {
        return array_values(array_filter(
            $this->backupDisk()->allFiles('files'),
            fn ($p) => str_starts_with($p, 'files/'),
        ));
    }

    /** The original key a backup object path belongs to (what its signature and chunks are bound to). */
    private function keyOf(string $path): string
    {
        return substr(dirname($path), strlen('files/'));
    }

    private function plain(string $path): string
    {
        return $this->decryptedBackup($path, $this->keyOf($path));
    }

    public function test_a_daily_backup_copies_every_customer_file_under_its_original_key_encrypted(): void
    {
        $this->putPrimary('documents/'.self::TENANT.'/receipts/RCT-000001.pdf', 'receipt bytes', 1_700_000_000);
        $this->putPrimary('documents/'.self::TENANT.'/debt_attachments/01ABC.png', 'attachment bytes', 1_700_000_100);
        $this->putPrimary('branding/'.self::TENANT.'/logo.png', 'logo bytes', 1_700_000_200);

        $run = $this->service()->run();

        $this->assertSame(BackupRun::STATUS_SUCCESS, $run->status);
        $this->assertSame(3, $run->summary['copied']);
        $this->assertSame(0, $run->summary['failed']);

        $backedUp = $this->backedUp();
        $this->assertCount(3, $backedUp);
        foreach (['documents/'.self::TENANT.'/receipts/RCT-000001.pdf', 'documents/'.self::TENANT.'/debt_attachments/01ABC.png', 'branding/'.self::TENANT.'/logo.png'] as $key) {
            $copies = array_filter($backedUp, fn ($p) => str_starts_with($p, "files/{$key}/"));
            $this->assertCount(1, $copies, "original key preserved for {$key}");
        }

        // Only the owner of an offline key can read it: the stored bytes are not the file...
        $copy = array_values(array_filter($backedUp, fn ($p) => str_contains($p, 'RCT-000001')))[0];
        $this->assertStringNotContainsString('receipt bytes', (string) $this->backupDisk()->get($copy));
        // ...and decrypt to exactly the original.
        $this->assertSame('receipt bytes', $this->plain($copy));
    }

    public function test_no_plaintext_and_no_plaintext_hash_appears_anywhere_in_the_backup_bucket(): void
    {
        $this->putPrimary('documents/'.self::TENANT.'/receipts/RCT-000001.pdf', 'very secret receipt', 1_700_000_000);
        $this->service()->run();

        $plainHash = hash('sha256', 'very secret receipt');
        foreach ($this->backupDisk()->allFiles() as $path) {
            $this->assertStringNotContainsString($plainHash, $path, 'no plaintext hash in an object name');
            $this->assertStringNotContainsString('very secret receipt', (string) $this->backupDisk()->get($path), "{$path} holds no plaintext");
            $this->assertStringNotContainsString($plainHash, (string) $this->backupDisk()->get($path), "{$path} holds no plaintext hash");
        }

        // The version name carries the plain size, the recipient-set id and a CIPHERTEXT id.
        $copy = $this->backedUp()[0];
        $this->assertMatchesRegularExpression('#/\d{8}T\d{6}Z-19-[0-9a-f]{8}-[0-9a-f]{16}$#', $copy);
    }

    public function test_either_offline_recipient_can_decrypt_but_a_stranger_cannot(): void
    {
        $this->putPrimary('documents/'.self::TENANT.'/receipts/RCT-000001.pdf', 'receipt bytes', 1_700_000_000);
        $this->service()->run();
        $copy = $this->backedUp()[0];

        $this->assertSame('receipt bytes', $this->decryptedBackup($copy, $this->keyOf($copy), 'primary'));
        $this->assertSame('receipt bytes', $this->decryptedBackup($copy, $this->keyOf($copy), 'secondary'));

        $stranger = BackupEncryption::generateKeyPair();
        $in = fopen('php://temp', 'w+b');
        fwrite($in, (string) $this->backupDisk()->get($copy));
        rewind($in);

        $this->expectExceptionMessage('is not a recipient');
        BackupEncryption::decryptStream($in, fopen('php://temp', 'w+b'), $stranger['secret'], $this->keyOf($copy), [$this->signingKeys['public']]);
    }

    public function test_an_object_moved_under_another_key_does_not_verify_or_decrypt(): void
    {
        $this->putPrimary('documents/'.self::TENANT.'/receipts/RCT-000001.pdf', 'receipt bytes', 1_700_000_000);
        $this->service()->run();
        $copy = $this->backedUp()[0];

        $this->expectExceptionMessage('signature');
        $this->decryptedBackup($copy, 'documents/'.self::TENANT.'/receipts/RCT-000002.pdf');
    }

    public function test_the_manifest_is_encrypted_and_signed_and_records_what_was_copied(): void
    {
        $key = 'documents/'.self::TENANT.'/receipts/RCT-000001.pdf';
        $this->putPrimary($key, 'receipt bytes', 1_700_000_000);

        $run = $this->service()->run();

        $manifestPath = collect($this->backupDisk()->allFiles('manifests'))->first(fn ($p) => str_ends_with($p, $run->id.'.json.enc'));
        $this->assertNotNull($manifestPath);
        $raw = (string) $this->backupDisk()->get($manifestPath);
        $this->assertStringNotContainsString('RCT-000001', $raw, 'filenames/keys are not readable in the manifest');
        $this->assertStringNotContainsString('tenant_id', $raw);

        $manifest = json_decode($this->decryptedBackup($manifestPath, 'file-manifest'), true);

        $entry = $manifest['copied'][0];
        $this->assertSame($key, $entry['key']);
        $this->assertSame(hash('sha256', 'receipt bytes'), $entry['sha256'], 'the plaintext hash is only inside the encrypted manifest');
        $this->assertSame(13, $entry['size']);
        $this->assertSame(self::TENANT, $entry['tenant_id']);
        $this->assertSame($run->id, $manifest['run_id']);
        $this->assertCount(2, $entry['recipients']);
    }

    public function test_a_tampered_manifest_is_detected(): void
    {
        $this->putPrimary('documents/'.self::TENANT.'/receipts/RCT-000001.pdf', 'x', 1_700_000_000);
        $run = $this->service()->run();
        $path = collect($this->backupDisk()->allFiles('manifests'))->first(fn ($p) => str_ends_with($p, $run->id.'.json.enc'));

        $bytes = (string) $this->backupDisk()->get($path);
        $bytes[60] = $bytes[60] === 'A' ? 'B' : 'A';
        $this->backupDisk()->put($path, $bytes);

        $this->expectExceptionMessage('tampered');
        $this->decryptedBackup($path, 'file-manifest');
    }

    public function test_an_unchanged_file_is_not_copied_again_on_the_next_run(): void
    {
        $this->putPrimary('documents/'.self::TENANT.'/receipts/RCT-000001.pdf', 'receipt bytes', 1_700_000_000);

        $this->service()->run();
        $second = $this->service()->run();

        $this->assertSame(0, $second->summary['copied']);
        $this->assertSame(1, $second->summary['unchanged']);
        $this->assertCount(1, $this->backedUp());
    }

    public function test_a_new_file_is_picked_up_by_the_next_run(): void
    {
        $this->putPrimary('documents/'.self::TENANT.'/receipts/RCT-000001.pdf', 'one', 1_700_000_000);
        $this->service()->run();

        $this->putPrimary('documents/'.self::TENANT.'/receipts/RCT-000002.pdf', 'two', 1_700_000_500);
        $second = $this->service()->run();

        $this->assertSame(1, $second->summary['copied']);
        $this->assertCount(2, $this->backedUp());
    }

    public function test_a_replaced_file_keeps_its_earlier_version_instead_of_overwriting_it(): void
    {
        $key = 'branding/'.self::TENANT.'/logo.png';
        $this->putPrimary($key, 'old logo', 1_700_000_000);
        $this->service()->run();

        $this->putPrimary($key, 'new logo!', 1_700_100_000);
        $this->service()->run();

        $versions = array_values(array_filter($this->backedUp(), fn ($p) => str_starts_with($p, "files/{$key}/")));
        $this->assertCount(2, $versions);
        $contents = array_map(fn ($p) => $this->plain($p), $versions);
        sort($contents);
        $this->assertSame(['new logo!', 'old logo'], $contents);
    }

    public function test_a_file_deleted_from_the_source_stays_in_the_backup_and_is_tombstoned(): void
    {
        $key = 'documents/'.self::TENANT.'/debt_attachments/01ABC.png';
        $this->putPrimary($key, 'precious', 1_700_000_000);
        $this->service()->run();

        $this->primary()->delete($key);
        $second = $this->service()->run();

        $this->assertSame(1, $second->summary['tombstoned']);
        $this->assertCount(1, $this->backedUp(), 'the backup copy is still there');
        $this->assertNotEmpty($this->backupDisk()->allFiles("tombstones/{$key}"));

        // Running again does not pile up more tombstones.
        $this->service()->run();
        $this->assertCount(1, $this->backupDisk()->allFiles("tombstones/{$key}"));
    }

    // --- the mass-deletion guard (B1) ---

    private function backUpSixFiles(): void
    {
        for ($i = 1; $i <= 6; $i++) {
            $this->putPrimary('documents/'.self::TENANT."/receipts/RCT-00000{$i}.pdf", "file {$i}", 1_700_000_000 + $i);
        }
        $this->service()->run();
    }

    public function test_a_source_that_suddenly_looks_empty_is_never_marked_deleted_but_new_files_are_still_backed_up(): void
    {
        $this->backUpSixFiles();

        // e.g. wrong credentials / wrong bucket / a failed listing: the old files vanish...
        $this->primary()->deleteDirectory('documents');
        // ...but a customer uploads a NEW file in the meantime.
        $this->putPrimary('documents/'.self::TENANT.'/receipts/RCT-NEW.pdf', 'brand new file', 1_700_500_000);

        $run = $this->service()->run();

        $this->assertSame(BackupRun::STATUS_SUCCESS, $run->status, 'the backup itself worked');
        $this->assertSame(1, $run->summary['copied'], 'the new file WAS backed up despite the guard');
        $this->assertSame(0, $run->summary['tombstoned']);
        $this->assertTrue($run->summary['deletion_guard_tripped']);
        $this->assertSame(6, $run->summary['pending_deletions']);
        $this->assertCount(1, $run->summary['warnings']);
        $this->assertStringContainsString('DELETION GUARD', $run->summary['warnings'][0]);
        $this->assertStringContainsString('--accept-deletions', $run->summary['warnings'][0]);

        $this->assertSame([], $this->backupDisk()->allFiles('tombstones'), 'no deletion was recorded');
        $this->assertCount(7, $this->backedUp(), 'every existing copy is untouched and the new one was added');
    }

    public function test_existing_files_that_changed_are_still_backed_up_when_the_guard_trips(): void
    {
        $this->backUpSixFiles();
        // Five of the six vanish (the guard trips) while the sixth is edited.
        foreach ([1, 2, 3, 4, 5] as $i) {
            $this->primary()->delete('documents/'.self::TENANT."/receipts/RCT-00000{$i}.pdf");
        }
        $this->putPrimary('documents/'.self::TENANT.'/receipts/RCT-000006.pdf', 'file 6 edited', 1_700_900_000);

        $run = $this->service()->run();

        $this->assertTrue($run->summary['deletion_guard_tripped']);
        $this->assertSame(5, $run->summary['pending_deletions']);
        $this->assertSame(1, $run->summary['copied'], 'the edited survivor got a new version');
        $this->assertCount(7, $this->backedUp());
    }

    public function test_the_warning_persists_until_the_deletions_are_accepted_then_they_are_recorded(): void
    {
        $this->backUpSixFiles();
        $this->primary()->deleteDirectory('documents');

        $first = $this->service()->run();
        $again = $this->service()->run();
        $this->assertTrue($first->summary['deletion_guard_tripped']);
        $this->assertTrue($again->summary['deletion_guard_tripped'], 'still held back, still warned about');
        $this->assertSame([], $this->backupDisk()->allFiles('tombstones'));

        $accepted = $this->service()->run(acceptDeletions: true);

        $this->assertFalse($accepted->summary['deletion_guard_tripped']);
        $this->assertSame([], $accepted->summary['warnings']);
        $this->assertSame(6, $accepted->summary['tombstoned']);
        $this->assertSame(6, $accepted->summary['deletions_accepted']);
        $this->assertCount(6, $this->backedUp(), 'the copies are kept for the 30-day recovery window');

        $next = $this->service()->run();
        $this->assertFalse($next->summary['deletion_guard_tripped'], 'nothing is pending any more');
    }

    public function test_a_small_ordinary_deletion_does_not_trip_the_guard(): void
    {
        $this->backUpSixFiles();
        $this->primary()->delete('documents/'.self::TENANT.'/receipts/RCT-000001.pdf');

        $run = $this->service()->run();

        $this->assertFalse($run->summary['deletion_guard_tripped']);
        $this->assertSame(1, $run->summary['tombstoned']);
        $this->assertSame([], $run->summary['warnings']);
    }

    public function test_the_plan_reports_when_the_guard_would_trip(): void
    {
        $this->backUpSixFiles();
        $this->primary()->deleteDirectory('documents');

        $plan = $this->service()->plan();

        $this->assertTrue($plan['deletion_guard_would_trip']);
        $this->assertCount(6, $plan['to_tombstone']);
    }

    public function test_a_file_that_was_wrongly_marked_deleted_and_comes_back_is_never_pruned(): void
    {
        $key = 'documents/'.self::TENANT.'/receipts/RCT-000001.pdf';
        $this->putPrimary($key, 'important', 1_700_000_000);
        $this->service()->run();

        // The source briefly lost it (e.g. a bad listing), so it was tombstoned...
        $content = $this->primary()->get($key);
        $this->primary()->delete($key);
        $this->service()->run();
        $this->assertNotEmpty($this->backupDisk()->allFiles("tombstones/{$key}"));

        // ...then it is back, unchanged.
        $this->putPrimary($key, $content, 1_700_000_000);
        $back = $this->service()->run();

        $this->assertSame(1, $back->summary['revived']);
        $this->assertSame(0, $back->summary['copied']);

        // A long time later it is still live, so its backup must still be there.
        $this->service()->prune(now()->addDays(400));
        $this->assertCount(1, $this->backedUp());
    }

    public function test_a_stray_object_among_the_tombstones_never_breaks_a_run(): void
    {
        $this->putPrimary('documents/'.self::TENANT.'/receipts/RCT-000001.pdf', 'x', 1_700_000_000);
        $this->service()->run();
        $this->backupDisk()->put('tombstones/documents/'.self::TENANT.'/receipts/RCT-000001.pdf/not-a-timestamp', 'junk');

        $run = $this->service()->run();

        $this->assertSame(BackupRun::STATUS_SUCCESS, $run->status);
    }

    public function test_one_unreadable_file_does_not_stop_the_rest_and_the_run_is_marked_failed(): void
    {
        $this->putPrimary('documents/'.self::TENANT.'/receipts/RCT-000001.pdf', 'good', 1_700_000_000);
        $this->putPrimary('documents/'.self::TENANT.'/receipts/RCT-000002.pdf', 'bad', 1_700_000_100);

        $local = Storage::createLocalDriver(['root' => $this->primary()->path('')]);
        Storage::set('t_flaky', new class($local->getDriver(), $local->getAdapter(), ['root' => $this->primary()->path('')]) extends FilesystemAdapter
        {
            public function readStream($path, $options = [])
            {
                if (str_contains($path, 'RCT-000002')) {
                    throw new RuntimeException('simulated read failure');
                }

                return parent::readStream($path, $options);
            }
        });
        config([
            'filesystems.disks.t_flaky' => ['driver' => 'local', 'root' => $this->primary()->path('')],
            'backup.source_disk' => 't_flaky',
        ]);

        $run = $this->service()->run();

        $this->assertSame(BackupRun::STATUS_FAILED, $run->status);
        $this->assertSame(1, $run->summary['copied']);
        $this->assertSame(1, $run->summary['failed']);
        $this->assertStringContainsString('RCT-000002', $run->error);
        $this->assertCount(1, $this->backedUp(), 'the good file was still backed up');
    }

    public function test_the_backup_refuses_to_run_without_a_separate_backup_disk(): void
    {
        config(['backup.disk' => 't_primary']);
        $this->putPrimary('documents/'.self::TENANT.'/receipts/RCT-000001.pdf', 'x', 1_700_000_000);

        $run = $this->service()->run();

        $this->assertSame(BackupRun::STATUS_FAILED, $run->status);
        $this->assertStringContainsString('same bucket/location', $run->error);
    }

    public function test_the_plan_reports_what_would_happen_without_writing_anything(): void
    {
        $this->putPrimary('documents/'.self::TENANT.'/receipts/RCT-000001.pdf', 'x', 1_700_000_000);

        $plan = $this->service()->plan();

        $this->assertSame(['documents/'.self::TENANT.'/receipts/RCT-000001.pdf'], $plan['to_copy']);
        $this->assertSame([], $this->backupDisk()->allFiles());
    }

    public function test_the_trash_prefix_is_not_part_of_the_file_backup(): void
    {
        $this->putPrimary('trash/'.self::TENANT.'/01XYZ/old.png', 'recycled', 1_700_000_000);
        $this->putPrimary('documents/'.self::TENANT.'/receipts/RCT-000001.pdf', 'x', 1_700_000_000);

        $run = $this->service()->run();

        $this->assertSame(1, $run->summary['copied']);
        $this->assertEmpty(array_filter($this->backedUp(), fn ($p) => str_contains($p, 'trash')));
    }

    // --- keys: nothing is written without valid encryption and signing keys ---

    public function test_the_backup_refuses_to_run_without_any_encryption_key_and_writes_nothing(): void
    {
        config(['backup.encryption_public_key' => null, 'backup.encryption_public_key_secondary' => null]);
        $this->putPrimary('documents/'.self::TENANT.'/receipts/RCT-000001.pdf', 'x', 1_700_000_000);

        $run = $this->service()->run();

        $this->assertSame(BackupRun::STATUS_FAILED, $run->status);
        $this->assertStringContainsString('No backup encryption key', $run->error);
        $this->assertSame([], $this->backupDisk()->allFiles());
    }

    public function test_a_single_recovery_key_is_refused_unless_explicitly_allowed(): void
    {
        config(['backup.encryption_public_key_secondary' => null]);
        $this->putPrimary('documents/'.self::TENANT.'/receipts/RCT-000001.pdf', 'x', 1_700_000_000);

        $refused = $this->service()->run();
        $this->assertSame(BackupRun::STATUS_FAILED, $refused->status);
        $this->assertStringContainsString('Only one backup recovery key', $refused->error);
        $this->assertSame([], $this->backupDisk()->allFiles());

        config(['backup.allow_single_recipient' => true]);
        $allowed = $this->service()->run();
        $this->assertSame(BackupRun::STATUS_SUCCESS, $allowed->status);
    }

    public function test_the_same_key_twice_is_refused(): void
    {
        config(['backup.encryption_public_key_secondary' => $this->primaryKeys['public']]);

        $run = $this->service()->run();

        $this->assertSame(BackupRun::STATUS_FAILED, $run->status);
        $this->assertStringContainsString('same key', $run->error);
    }

    public function test_the_backup_refuses_to_run_without_a_signing_key(): void
    {
        config(['backup.signing_secret_key' => null]);
        $this->putPrimary('documents/'.self::TENANT.'/receipts/RCT-000001.pdf', 'x', 1_700_000_000);

        $run = $this->service()->run();

        $this->assertSame(BackupRun::STATUS_FAILED, $run->status);
        $this->assertStringContainsString('BACKUP_SIGNING_SECRET_KEY', $run->error);
        $this->assertSame([], $this->backupDisk()->allFiles());
    }

    public function test_what_the_server_holds_cannot_decrypt_a_backup(): void
    {
        // The server's configuration is two PUBLIC recovery keys plus the signing secret.
        $this->putPrimary('documents/'.self::TENANT.'/receipts/RCT-000001.pdf', 'receipt bytes', 1_700_000_000);
        $this->service()->run();
        $copy = $this->backedUp()[0];

        foreach ([$this->signingKeys['secret'], $this->primaryKeys['public'], $this->secondaryKeys['public']] as $whatTheServerHolds) {
            $in = fopen('php://temp', 'w+b');
            fwrite($in, (string) $this->backupDisk()->get($copy));
            rewind($in);

            try {
                BackupEncryption::decryptStream($in, fopen('php://temp', 'w+b'), $whatTheServerHolds, $this->keyOf($copy), null);
                $this->fail('Nothing the server holds may decrypt a backup');
            } catch (BackupException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    // --- key rotation ---

    public function test_changing_the_recipient_keys_re_encrypts_every_live_file_to_the_new_keys_without_old_backups(): void
    {
        $key = 'documents/'.self::TENANT.'/receipts/RCT-000001.pdf';
        $this->putPrimary($key, 'receipt bytes', 1_700_000_000);
        $this->service()->run();
        $this->assertCount(1, $this->backedUp());

        $newPrimary = BackupEncryption::generateKeyPair();
        config(['backup.encryption_public_key' => $newPrimary['public']]);

        $run = $this->service()->run();

        $this->assertSame(1, $run->summary['copied'], 'the live file is re-encrypted from the source for the new recipient set');
        $versions = $this->backedUp();
        $this->assertCount(2, $versions);

        // The new copy is sealed to the NEW key (and the unchanged secondary one); the old copy is not.
        $newId = BackupEncryption::fingerprint($newPrimary['public']);
        $sealedToNew = array_values(array_filter($versions, function (string $path) use ($newId) {
            $in = fopen('php://temp', 'w+b');
            fwrite($in, (string) $this->backupDisk()->get($path));

            return in_array($newId, BackupEncryption::recipientKeyIds($in), true);
        }));
        $this->assertCount(1, $sealedToNew);

        $out = fopen('php://temp', 'w+b');
        $in = fopen('php://temp', 'w+b');
        fwrite($in, (string) $this->backupDisk()->get($sealedToNew[0]));
        rewind($in);
        BackupEncryption::decryptStream($in, $out, $newPrimary['secret'], $key, [$this->signingKeys['public']]);
        rewind($out);
        $this->assertSame('receipt bytes', stream_get_contents($out));
        // Next run does not re-copy again.
        $this->assertSame(0, $this->service()->run()->summary['copied']);

        // The superseded copies age out like any replaced version, after 30 days.
        $this->service()->prune(now()->addDays(31));
        $this->assertCount(1, $this->backedUp());
    }

    // --- 30-day retention ---

    public function test_a_file_deleted_from_the_source_is_kept_for_30_days_then_removed(): void
    {
        $key = 'documents/'.self::TENANT.'/debt_attachments/01ABC.png';
        $this->putPrimary($key, 'precious', 1_700_000_000);
        $this->service()->run();
        $this->primary()->delete($key);
        $this->service()->run();

        $this->service()->prune(now()->addDays(29));
        $this->assertCount(1, $this->backedUp(), 'still recoverable inside the window');

        $prune = $this->service()->prune(now()->addDays(31));

        $this->assertSame(BackupRun::STATUS_SUCCESS, $prune->status);
        $this->assertCount(0, $this->backedUp(), 'gone after retention');
        $this->assertSame([], $this->backupDisk()->allFiles('tombstones'));
    }

    public function test_a_live_file_is_never_pruned_however_old_its_backup(): void
    {
        $this->putPrimary('documents/'.self::TENANT.'/receipts/RCT-000001.pdf', 'still here', 1_700_000_000);
        $this->service()->run();

        $this->service()->prune(now()->addDays(400));

        $this->assertCount(1, $this->backedUp());
    }

    public function test_a_replaced_version_is_removed_30_days_after_it_was_replaced_but_the_newest_stays(): void
    {
        $key = 'branding/'.self::TENANT.'/logo.png';
        $this->putPrimary($key, 'old logo', 1_700_000_000);
        $this->service()->run();
        $this->putPrimary($key, 'new logo!', 1_700_100_000);
        $this->service()->run();

        $this->service()->prune(now()->addDays(20));
        $this->assertCount(2, $this->backedUp());

        $this->service()->prune(now()->addDays(31));

        $remaining = $this->backedUp();
        $this->assertCount(1, $remaining);
        $this->assertSame('new logo!', $this->plain($remaining[0]));
    }

    public function test_old_manifests_are_pruned_after_the_retention_period(): void
    {
        $this->putPrimary('documents/'.self::TENANT.'/receipts/RCT-000001.pdf', 'x', 1_700_000_000);
        $this->service()->run();
        $this->assertNotEmpty($this->backupDisk()->allFiles('manifests'));

        $this->service()->prune(now()->addDays(10));
        $this->assertNotEmpty($this->backupDisk()->allFiles('manifests'));

        $this->service()->prune(now()->addDays(40));
        $this->assertEmpty($this->backupDisk()->allFiles('manifests'));
    }

    public function test_pruning_runs_are_recorded(): void
    {
        $this->service()->prune();

        $this->assertDatabaseHas('backup_runs', ['type' => 'prune', 'status' => 'success']);
    }
}
