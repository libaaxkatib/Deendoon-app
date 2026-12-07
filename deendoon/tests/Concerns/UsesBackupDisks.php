<?php

namespace Tests\Concerns;

use App\Services\Backup\BackupEncryption;
use App\Services\Backup\BackupReadKeys;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

/**
 * Three isolated local directories standing in for the primary files bucket,
 * the backup bucket and a restore-test location, plus freshly generated
 * throw-away keys (two recovery recipients and a signing pair). Nothing here
 * ever touches a real bucket, a real key or the application's real storage.
 */
trait UsesBackupDisks
{
    private string $backupTestRoot;

    /** @var array{public: string, secret: string} */
    protected array $primaryKeys;

    /** @var array{public: string, secret: string} */
    protected array $secondaryKeys;

    /** @var array{public: string, secret: string} */
    protected array $signingKeys;

    protected function setUpBackupDisks(): void
    {
        $this->backupTestRoot = storage_path('framework/testing/backup-suite/'.uniqid('', true));

        foreach (['primary', 'backup', 'restore'] as $name) {
            File::ensureDirectoryExists("{$this->backupTestRoot}/{$name}");
            config(["filesystems.disks.t_{$name}" => [
                'driver' => 'local',
                'root' => "{$this->backupTestRoot}/{$name}",
                'throw' => true,
            ]]);
            Storage::forgetDisk("t_{$name}");
        }

        $this->primaryKeys = BackupEncryption::generateKeyPair();
        $this->secondaryKeys = BackupEncryption::generateKeyPair();
        $this->signingKeys = BackupEncryption::generateSigningKeyPair();

        config([
            'filesystems.app_files_disk' => 't_primary',
            'backup.disk' => 't_backup',
            'backup.source_disk' => null,
            'backup.restore_test_disk' => 't_restore',
            'backup.retention_days' => 30,
            'backup.keep_min_database_backups' => 3,
            'backup.temp_dir' => "{$this->backupTestRoot}/tmp",
            'backup.encryption_public_key' => $this->primaryKeys['public'],
            'backup.encryption_public_key_secondary' => $this->secondaryKeys['public'],
            'backup.allow_single_recipient' => false,
            'backup.signing_secret_key' => $this->signingKeys['secret'],
            'backup.signing_public_key' => null,
            'backup.scheduler_role' => 'all',
        ]);
    }

    protected function tearDownBackupDisks(): void
    {
        File::deleteDirectory($this->backupTestRoot);
    }

    protected function primary(): FilesystemAdapter
    {
        return Storage::disk('t_primary');
    }

    protected function backupDisk(): FilesystemAdapter
    {
        return Storage::disk('t_backup');
    }

    protected function restoreDisk(): FilesystemAdapter
    {
        return Storage::disk('t_restore');
    }

    /** The offline recovery key an operator would supply (the primary one by default). */
    protected function readKeys(string $which = 'primary'): BackupReadKeys
    {
        $pair = $which === 'secondary' ? $this->secondaryKeys : $this->primaryKeys;

        return BackupReadKeys::from($pair['secret'], [$this->signingKeys['public']]);
    }

    /** Decrypts an object of the backup bucket the way an operator would, to check what it really holds. */
    protected function decryptedBackup(string $path, string $context, string $which = 'primary'): string
    {
        $keys = $this->readKeys($which);
        $in = fopen('php://temp', 'w+b');
        $out = fopen('php://temp', 'w+b');
        fwrite($in, (string) $this->backupDisk()->get($path));
        rewind($in);

        BackupEncryption::decryptStream($in, $out, $keys->secretKeyPair, $context, $keys->signingPublicKeys);
        rewind($out);

        return (string) stream_get_contents($out);
    }

    /** Writes a "customer file" to the primary disk, optionally fixing its modified time. */
    protected function putPrimary(string $key, string $contents, ?int $mtime = null): void
    {
        $this->primary()->put($key, $contents);

        if ($mtime !== null) {
            touch($this->primary()->path($key), $mtime);
            clearstatcache();
        }
    }
}
