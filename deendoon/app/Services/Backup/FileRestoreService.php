<?php

namespace App\Services\Backup;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Brings files back from the backup, and checks that files and database
 * references agree.
 *
 * The backup is encrypted, so every restore needs an OFFLINE recovery key
 * pair ({@see BackupReadKeys}) supplied by the operator at restore time: it is
 * never read from configuration and the production server never has it.
 *
 * Rules that make a restore safe:
 *  - the target is explicit and, by default, an ISOLATED disk. A target that
 *    is the production files location is refused unless the operator asks for
 *    a production restore deliberately; the backup location is never a target;
 *  - an existing object is never overwritten unless `$overwrite` is true, and
 *    overwriting a LIVE production object additionally needs the exact key
 *    (or business id) typed back as a confirmation, and the live object is
 *    first set aside in the isolated restore location;
 *  - the business id is validated, and a production restore only touches
 *    files that belong to an existing business and are referenced by a
 *    database row of THAT business (unless explicitly allowed);
 *  - every object is checked before it is trusted: its checksum matches the id
 *    in its name, its signature verifies, it decrypts (the original key is
 *    authenticated data, so an object moved under another key fails) and the
 *    result has the size recorded when it was backed up;
 *  - the object is written under its ORIGINAL key, which is exactly the
 *    `file_path` the database row already holds, so the existing record
 *    points at it again with no database change.
 */
class FileRestoreService
{
    public const RESTORED = 'restored';

    public const SKIPPED_EXISTS = 'skipped_exists';

    public const NOT_FOUND = 'not_found';

    public const FAILED = 'failed';

    public const REFUSED = 'refused';

    /** Business ids are ULIDs. */
    private const TENANT_ID_PATTERN = '/^[0-9A-HJKMNP-TV-Z]{26}$/i';

    public function __construct(
        private readonly FileBackupService $backups,
        private readonly FileReferenceInventory $references,
    ) {}

    /**
     * Restore one file.
     *
     * @param  string|null  $overwriteConfirmation  must equal $key to overwrite a LIVE production object
     * @return array{status: string, key: string, version?: string, deleted_in_source?: bool, referenced?: bool, message?: string}
     */
    public function restoreFile(
        string $key,
        string $targetDisk,
        BackupReadKeys $keys,
        bool $overwrite = false,
        ?CarbonInterface $asOf = null,
        bool $allowProduction = false,
        ?string $overwriteConfirmation = null,
        bool $allowUnreferenced = false,
    ): array {
        BackupStorage::assertSafeRestoreTarget($targetDisk, $allowProduction);
        $this->assertOverwriteConfirmed($overwrite, $targetDisk, $key, $overwriteConfirmation);

        $tenantId = FileReferenceInventory::tenantOf($key);
        if ($tenantId === null) {
            throw new BackupException("[{$key}] is not a customer file key (expected documents/{business}/... or branding/{business}/...).");
        }
        $this->assertValidTenantId($tenantId);
        $production = BackupStorage::isPrimary($targetDisk);
        if ($production) {
            $this->assertTenantExists($tenantId);
        }

        $entry = $this->backups->catalogue($key)[$key] ?? null;
        if ($entry === null) {
            return ['status' => self::NOT_FOUND, 'key' => $key, 'message' => 'No backup of this key exists (never backed up, or past retention).'];
        }

        return $this->restoreEntry($key, $entry, $targetDisk, $keys, $overwrite, $asOf, $this->references->forTenant($tenantId), $production, $allowUnreferenced);
    }

    /**
     * Restore every file belonging to one business (documents and logo).
     *
     * @param  string|null  $overwriteConfirmation  must equal $tenantId to overwrite LIVE production objects
     * @return array{restored: int, skipped_exists: int, not_found: int, failed: int, refused: int, tenant_exists: bool, warnings: list<string>, items: list<array<string, mixed>>}
     */
    public function restoreBusiness(
        string $tenantId,
        string $targetDisk,
        BackupReadKeys $keys,
        bool $overwrite = false,
        ?CarbonInterface $asOf = null,
        bool $includeDeleted = false,
        bool $allowProduction = false,
        ?string $overwriteConfirmation = null,
        bool $allowUnreferenced = false,
    ): array {
        $this->assertValidTenantId($tenantId);
        BackupStorage::assertSafeRestoreTarget($targetDisk, $allowProduction);
        $this->assertOverwriteConfirmed($overwrite, $targetDisk, $tenantId, $overwriteConfirmation);

        $production = BackupStorage::isPrimary($targetDisk);
        $exists = $this->tenantExists($tenantId);
        $warnings = [];

        if (! $exists) {
            if ($production) {
                $this->assertTenantExists($tenantId);
            }
            $warnings[] = "No business [{$tenantId}] exists in the database (it may have been deleted); restoring from the backup into an isolated location only.";
        }

        $catalogue = [];
        foreach ((array) config('backup.prefixes') as $prefix) {
            $catalogue += $this->backups->catalogue("{$prefix}/{$tenantId}");
        }

        $references = $this->references->forTenant($tenantId);
        $result = ['restored' => 0, 'skipped_exists' => 0, 'not_found' => 0, 'failed' => 0, 'refused' => 0, 'tenant_exists' => $exists, 'warnings' => $warnings, 'items' => []];

        foreach ($catalogue as $key => $entry) {
            if ($entry['deleted'] && ! $includeDeleted) {
                continue;
            }

            $item = $this->restoreEntry($key, $entry, $targetDisk, $keys, $overwrite, $asOf, $references, $production, $allowUnreferenced);
            $result[$item['status']]++;
            $result['items'][] = $item;
        }

        return $result;
    }

    /**
     * Is this a well-formed business id? Throws BackupException if not, so
     * an empty or malformed id can never widen a restore to other businesses.
     */
    public function assertValidTenantId(string $tenantId): void
    {
        if (preg_match(self::TENANT_ID_PATTERN, $tenantId) !== 1) {
            throw new BackupException("[{$tenantId}] is not a valid business id (a 26-character ULID).");
        }
    }

    /**
     * Do the database's file references match what is on a disk? Works for
     * the primary disk, a restore-test disk, or any other disk name.
     *
     * @return array{checked: int, ok: int, missing: list<string>, size_mismatch: list<string>, unreferenced: list<string>}
     */
    public function verifyDisk(string $diskName, ?string $tenantId = null): array
    {
        $disk = Storage::disk($diskName);
        $references = $tenantId === null ? $this->references->all() : $this->references->forTenant($tenantId);

        $present = [];
        foreach ((array) config('backup.prefixes') as $prefix) {
            foreach ($disk->getDriver()->listContents($tenantId === null ? $prefix : "{$prefix}/{$tenantId}", true) as $item) {
                if ($item->isFile() && ! str_starts_with(basename($item->path()), '.deendoon')) {
                    $present[$item->path()] = (int) $item->fileSize();
                }
            }
        }

        $missing = [];
        $mismatch = [];
        $ok = 0;

        foreach ($references as $path => $reference) {
            if (! array_key_exists($path, $present)) {
                $missing[] = $path;
            } elseif ($reference['size'] !== null && $reference['size'] !== $present[$path]) {
                $mismatch[] = $path;
            } else {
                $ok++;
            }
        }

        return [
            'checked' => count($references),
            'ok' => $ok,
            'missing' => $missing,
            'size_mismatch' => $mismatch,
            'unreferenced' => array_values(array_diff(array_keys($present), array_keys($references))),
        ];
    }

    /**
     * Is every file the database references actually in the backup? Needs no
     * key: it compares names and (plaintext) sizes recorded in the version
     * names, never contents.
     *
     * @return array{checked: int, ok: int, missing: list<string>, size_mismatch: list<string>, unreferenced: list<string>}
     */
    public function verifyBackup(?string $tenantId = null): array
    {
        $references = $tenantId === null ? $this->references->all() : $this->references->forTenant($tenantId);

        $catalogue = [];
        foreach ((array) config('backup.prefixes') as $prefix) {
            $catalogue += $this->backups->catalogue($tenantId === null ? $prefix : "{$prefix}/{$tenantId}");
        }

        $missing = [];
        $mismatch = [];
        $ok = 0;

        foreach ($references as $path => $reference) {
            $entry = $catalogue[$path] ?? null;
            if ($entry === null || $entry['deleted']) {
                $missing[] = $path;

                continue;
            }

            $latest = end($entry['versions']);
            if ($reference['size'] !== null && $reference['size'] !== $latest['size']) {
                $mismatch[] = $path;
            } else {
                $ok++;
            }
        }

        $live = array_keys(array_filter($catalogue, fn (array $entry) => ! $entry['deleted']));

        return [
            'checked' => count($references),
            'ok' => $ok,
            'missing' => $missing,
            'size_mismatch' => $mismatch,
            'unreferenced' => array_values(array_diff($live, array_keys($references))),
        ];
    }

    /**
     * @param  array{versions: list<array<string, mixed>>, deleted: bool, deleted_at: CarbonImmutable|null}  $entry
     * @param  array<string, array<string, mixed>>  $references  the database file references of this business
     * @return array{status: string, key: string, version?: string, deleted_in_source?: bool, referenced?: bool, message?: string}
     */
    private function restoreEntry(string $key, array $entry, string $targetDisk, BackupReadKeys $keys, bool $overwrite, ?CarbonInterface $asOf, array $references, bool $production, bool $allowUnreferenced): array
    {
        $candidates = $entry['versions'];
        if ($asOf !== null) {
            $candidates = array_values(array_filter($candidates, fn (array $v) => $v['source_time']->lessThanOrEqualTo($asOf)));
        }

        if ($candidates === []) {
            return ['status' => self::NOT_FOUND, 'key' => $key, 'message' => 'No version of this file existed at the requested time.'];
        }

        $version = end($candidates);
        $tenantId = FileReferenceInventory::tenantOf($key);
        $reference = $references[$key] ?? null;

        // Database cross-check: is this file referenced, and by a row of the SAME business?
        $ownerMismatch = $reference !== null && $reference['tenant_id'] !== null && $reference['tenant_id'] !== $tenantId;
        $report = ['key' => $key, 'version' => $version['version'], 'referenced' => $reference !== null];

        if ($production) {
            if ($ownerMismatch) {
                return $report + ['status' => self::REFUSED, 'message' => "The database row that references this file belongs to a different business ({$reference['tenant_id']}); not restored."];
            }
            if ($reference === null && ! $allowUnreferenced) {
                return $report + ['status' => self::REFUSED, 'message' => 'No database row references this file (it may have been deleted; recycle-bin attachments come back with attachments:restore-deleted). Not restored into production; pass --allow-unreferenced if the row is being restored separately.'];
            }
        }

        $target = Storage::disk($targetDisk);

        try {
            $exists = $target->exists($key);
            if (! $overwrite && $exists) {
                return $report + ['status' => self::SKIPPED_EXISTS, 'message' => 'Already exists at the target; not overwritten.'];
            }

            if ($overwrite && $exists && $production) {
                $this->setAsideLiveObject($target, $key);
            }

            $this->copyVerified(BackupStorage::backup(), $version, $target, $key, $keys);

            $result = $report + ['status' => self::RESTORED, 'deleted_in_source' => $entry['deleted']];
            if ($ownerMismatch) {
                $result['message'] = "Note: the database row referencing this file belongs to a different business ({$reference['tenant_id']}).";
            }

            return $result;
        } catch (Throwable $e) {
            return $report + ['status' => self::FAILED, 'message' => class_basename($e).': '.mb_substr($e->getMessage(), 0, 300)];
        }
    }

    /**
     * Before a live production object is replaced it is copied to the isolated
     * restore location, so an overwrite is always reversible.
     */
    private function setAsideLiveObject(FilesystemAdapter $live, string $key): void
    {
        $read = $live->readStream($key);
        if (! is_resource($read)) {
            throw new BackupException("Could not set the live [{$key}] aside before overwriting it; nothing was overwritten.");
        }

        try {
            BackupStorage::restoreTest()->writeStream('overwritten-by-restore/'.CarbonImmutable::now('UTC')->format('Ymd\THis\Z')."/{$key}", $read);
        } finally {
            fclose($read);
        }
    }

    private function assertOverwriteConfirmed(bool $overwrite, string $targetDisk, string $expected, ?string $given): void
    {
        if ($overwrite && BackupStorage::isPrimary($targetDisk) && $given !== $expected) {
            throw new BackupException("Overwriting LIVE production files needs an explicit confirmation: pass --confirm-overwrite={$expected} (typed exactly). Each overwritten object is first set aside in the restore-test location.");
        }
    }

    private function tenantExists(string $tenantId): bool
    {
        return Schema::hasTable('tenants') && DB::table('tenants')->where('id', $tenantId)->exists();
    }

    private function assertTenantExists(string $tenantId): void
    {
        if (! $this->tenantExists($tenantId)) {
            throw new BackupException("No business [{$tenantId}] exists in the database; refusing to restore files into production for it.");
        }
    }

    /**
     * Reads the backup copy and only writes it to the target if it is exactly
     * what was backed up: checksum, signature, decryption (which authenticates
     * the original key) and plaintext size must all check out.
     *
     * @param  array<string, mixed>  $version
     */
    private function copyVerified(FilesystemAdapter $backup, array $version, FilesystemAdapter $target, string $key, BackupReadKeys $keys): void
    {
        $read = $backup->readStream($version['path']);
        if (! is_resource($read)) {
            throw new BackupException("Could not read the backup copy of [{$key}].");
        }

        $encrypted = fopen('php://temp/maxmemory:8388608', 'w+b');
        $plain = fopen('php://temp/maxmemory:8388608', 'w+b');

        try {
            stream_copy_to_stream($read, $encrypted);
            fclose($read);

            rewind($encrypted);
            $check = BackupEncryption::verifyStream($encrypted, $keys->signingPublicKeys, $key);
            if (! $check['intact'] || substr((string) $check['sha256'], 0, 16) !== $version['ciphertext_id']) {
                throw new BackupException("The backup copy of [{$key}] failed its checksum; it was NOT restored.");
            }

            rewind($encrypted);
            $bytes = BackupEncryption::decryptStream($encrypted, $plain, $keys->secretKeyPair, $key, $keys->signingPublicKeys);
            if ($bytes !== $version['size']) {
                throw new BackupException("The decrypted backup copy of [{$key}] has {$bytes} bytes but {$version['size']} were backed up; it was NOT restored.");
            }

            rewind($plain);
            $target->writeStream($key, $plain);
        } finally {
            if (is_resource($encrypted)) {
                fclose($encrypted);
            }
            if (is_resource($plain)) {
                fclose($plain);
            }
        }

        if ($target->size($key) !== $version['size']) {
            $target->delete($key);
            throw new BackupException("[{$key}] was written with a different size; removed.");
        }
    }
}
