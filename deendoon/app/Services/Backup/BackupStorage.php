<?php

namespace App\Services\Backup;

use App\Services\AppFiles;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;

/**
 * Resolves the disks the backup system works with and enforces the rule the
 * whole design rests on: the backup copy lives in a DIFFERENT bucket, reached
 * with DIFFERENT credentials, from the primary files. If that is not true the
 * backup commands refuse to run — a "backup" that shares a bucket or a token
 * with the thing it protects protects nothing.
 *
 * Note this guard can only compare configuration; it cannot prove what a
 * Cloudflare token is allowed to do. That is why docs/Backup_and_Restore.md
 * also requires the backup token to be created scoped to the backup bucket
 * only and to be set only on the scheduler service, never the web service.
 */
final class BackupStorage
{
    public static function backupDiskName(): string
    {
        return (string) config('backup.disk');
    }

    public static function sourceDiskName(): string
    {
        return (string) (config('backup.source_disk') ?: AppFiles::diskName());
    }

    public static function backup(): FilesystemAdapter
    {
        self::assertIsolated();

        return Storage::disk(self::backupDiskName());
    }

    public static function source(): FilesystemAdapter
    {
        $name = self::sourceDiskName();
        self::requireDisk($name, 'source');

        return Storage::disk($name);
    }

    public static function restoreTest(): FilesystemAdapter
    {
        $name = (string) config('backup.restore_test_disk');
        self::requireDisk($name, 'restore-test');

        return Storage::disk($name);
    }

    /**
     * Throws unless the backup disk is configured and is genuinely separate
     * (bucket/location AND credentials) from the primary files disk and from
     * the disk the backup reads from.
     */
    public static function assertIsolated(): void
    {
        $backup = self::backupDiskName();
        self::requireDisk($backup, 'backup');
        self::assertCredentialsConfigured($backup);

        // A dedicated backup scheduler must not carry the primary bucket's WRITE
        // credentials: it reads the primary bucket through its own read-only token.
        if (config('backup.scheduler_role') === 'backup' && self::sourceDiskName() === AppFiles::diskName()) {
            throw new BackupException('SCHEDULER_ROLE=backup must read the primary bucket through a dedicated read-only token: set BACKUP_SOURCE_DISK=backup_source_r2 with BACKUP_SOURCE_R2_ACCESS_KEY_ID / _SECRET_ACCESS_KEY (Object Read only), so this service never holds write access to customer files.');
        }

        $others = array_unique([AppFiles::diskName(), self::sourceDiskName()]);
        foreach ($others as $other) {
            if (self::identity($backup) === self::identity($other)) {
                throw new BackupException("The backup disk [{$backup}] points at the same bucket/location as the files disk [{$other}]. A backup must live in a separate bucket.");
            }

            $backupKey = self::accessKey($backup);
            if ($backupKey !== null && $backupKey === self::accessKey($other)) {
                throw new BackupException("The backup disk [{$backup}] uses the same access key as [{$other}]. Backups must use their own credentials.");
            }
        }
    }

    /**
     * A restore must never write over live data by accident: the target disk
     * may not be the backup location, and may only be the primary files
     * location when the operator explicitly asked for a production restore.
     */
    public static function assertSafeRestoreTarget(string $diskName, bool $allowProduction = false): void
    {
        self::requireDisk($diskName, 'restore target');

        if (self::identity($diskName) === self::identity(self::backupDiskName())) {
            throw new BackupException("[{$diskName}] is the backup location itself; restoring into it is not allowed.");
        }

        if (! $allowProduction && self::identity($diskName) === self::identity(AppFiles::diskName())) {
            throw new BackupException("[{$diskName}] is the PRODUCTION files location. Restore into an isolated disk (e.g. 'restore_test'), or pass --production --yes to restore into production deliberately.");
        }
    }

    public static function isPrimary(string $diskName): bool
    {
        return self::identity($diskName) === self::identity(AppFiles::diskName());
    }

    private static function requireDisk(string $name, string $purpose): void
    {
        if ($name === '' || ! is_array(config("filesystems.disks.{$name}"))) {
            throw new BackupException("The {$purpose} disk [{$name}] is not defined in config/filesystems.php.");
        }
    }

    private static function assertCredentialsConfigured(string $disk): void
    {
        $config = config("filesystems.disks.{$disk}");

        if (($config['driver'] ?? null) !== 's3') {
            return;
        }

        foreach (['key' => 'BACKUP_R2_ACCESS_KEY_ID', 'secret' => 'BACKUP_R2_SECRET_ACCESS_KEY', 'bucket' => 'BACKUP_R2_BUCKET', 'endpoint' => 'BACKUP_R2_ENDPOINT'] as $field => $env) {
            if (empty($config[$field])) {
                throw new BackupException("The backup disk [{$disk}] is not configured: set {$env}.");
            }
        }
    }

    /** What a disk physically points at, so two disks can be compared. */
    private static function identity(string $disk): string
    {
        $config = config("filesystems.disks.{$disk}", []);

        if (($config['driver'] ?? null) === 's3') {
            return 's3:'.rtrim((string) ($config['endpoint'] ?? ''), '/').'|'.($config['bucket'] ?? '');
        }

        $root = (string) ($config['root'] ?? $disk);

        return 'local:'.(realpath($root) ?: $root);
    }

    private static function accessKey(string $disk): ?string
    {
        $key = config("filesystems.disks.{$disk}.key");

        return is_string($key) && $key !== '' ? $key : null;
    }
}
