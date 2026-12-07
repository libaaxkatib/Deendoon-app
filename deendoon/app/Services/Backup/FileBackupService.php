<?php

namespace App\Services\Backup;

use App\Models\BackupRun;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Daily backup of every customer file, and the retention that goes with it.
 *
 * Layout of the BACKUP disk (everything is APPEND-ONLY: an object is written
 * once and never overwritten; the only deletions are retention removals of
 * objects older than the retention period, so the design keeps working if a
 * Cloudflare bucket lock with the same retention is later switched on):
 *
 *   files/{original key}/{version}          the ENCRYPTED + signed bytes (see
 *                                           BackupEncryption) under the ORIGINAL key.
 *                                           version = {source mtime UTC}-{plain size}-
 *                                           {recipient set id}-{sha256[0..16] of the
 *                                           ENCRYPTED object}. No plaintext hash is
 *                                           ever exposed.
 *   tombstones/{original key}/{when}        "this key vanished from the source"
 *   tombstones/{original key}/{when}.alive  "...and it is back" (reverses a tombstone)
 *   manifests/files/{Y}/{m}/{d}/{run}.json.enc
 *                                           what each run copied/tombstoned, with
 *                                           checksums and which database row (table,
 *                                           id, filename, mime) used it: ENCRYPTED and
 *                                           signed, because filenames are customer data
 *   db/{Y}/{m}/{d}/...                      encrypted database dumps
 *                                           (see EncryptedDatabaseBackupService)
 *
 * What is visible without the offline key: the original storage keys (they
 * contain only business and record ULIDs and a generated file name, never a
 * customer-chosen name), sizes and times. File contents, original filenames,
 * MIME types and every manifest are encrypted.
 *
 * Retention (config backup.retention_days, default 30):
 *  - a file that still exists is mirrored for as long as it exists (its
 *    newest version is never removed);
 *  - an OLD version (the file was replaced, e.g. a logo) is removed 30 days
 *    after it was replaced;
 *  - a file DELETED from the source is removed 30 days after the deletion
 *    was detected: that is the recovery window;
 *  - manifests and database dumps older than the period are removed, but the
 *    newest few database dumps are always kept.
 *
 * Key rotation needs no access to old backups: the recipient set is part of
 * every version name, so after the configured keys change the next run writes
 * a fresh copy of every LIVE file sealed to the new keys (read from the
 * primary bucket), and the superseded copies age out like any replaced version.
 *
 * Why not R2 versioning / Object Lock: R2 does not implement S3 object
 * versioning, replication or Object Lock. Its bucket locks are configured by
 * an administrator in Cloudflare, not through the S3 credentials used here, so
 * the retention logic is implemented in the application and a bucket lock is
 * an optional extra layer, not something this depends on.
 */
class FileBackupService
{
    private const VERSION_PATTERN = '/^(\d{8}T\d{6}Z)-(\d+)-([0-9a-f]{8})-([0-9a-f]{16})$/';

    private const TIMESTAMP_FORMAT = 'Ymd\THis\Z';

    /**
     * A single run that would mark at least this many files (and more than
     * half of everything backed up) as deleted is treated as a broken source
     * (wrong bucket, wrong credentials, a listing that failed), not as real
     * deletions. The guard stops only the TOMBSTONING: every new and changed
     * file is still copied, the existing copies are untouched, and a warning
     * is recorded until someone investigates and accepts it
     * (`backup:files --accept-deletions`).
     */
    private const MASS_DELETION_MIN = 5;

    public function __construct(private readonly FileReferenceInventory $references) {}

    /**
     * What a run would do, without writing anything.
     *
     * @return array{source_files: int, backed_up_keys: int, to_copy: list<string>, to_tombstone: list<string>, deletion_guard_would_trip: bool}
     */
    public function plan(): array
    {
        $keys = BackupKeys::fromConfig();
        BackupStorage::assertIsolated();

        $inventory = $this->inventory(BackupStorage::source());
        $versions = $this->versions(BackupStorage::backup());
        $events = $this->events(BackupStorage::backup());
        $toTombstone = $this->toTombstone($inventory, $versions, $events);

        return [
            'source_files' => count($inventory),
            'backed_up_keys' => count($versions),
            'to_copy' => array_keys($this->toCopy($inventory, $versions, $keys->recipientSetId())),
            'to_tombstone' => $toTombstone,
            'deletion_guard_would_trip' => $this->guardTrips(count($toTombstone), count($versions)),
        ];
    }

    /**
     * What the backup holds, per original key: its versions (oldest first)
     * and whether it is currently considered deleted from the source (and
     * when that was detected). Optionally limited to keys under $keyPrefix
     * (e.g. `documents/{tenant}`). Read-only; used by the restore tools.
     *
     * @return array<string, array{versions: list<array{version: string, path: string, signature: string, source_time: CarbonImmutable, written_at: CarbonImmutable, size: int, stored_size: int, recipient_set: string, ciphertext_id: string}>, deleted: bool, deleted_at: CarbonImmutable|null}>
     */
    public function catalogue(string $keyPrefix = ''): array
    {
        $backup = BackupStorage::backup();
        $versions = $this->versions($backup, $keyPrefix);
        $events = $this->events($backup, $keyPrefix);
        $catalogue = [];

        foreach ($versions as $key => $list) {
            $keyEvents = $events[$key] ?? [];
            $deleted = $this->isDeleted($list, $keyEvents);

            $catalogue[$key] = [
                'versions' => $list,
                'deleted' => $deleted,
                'deleted_at' => $deleted ? end($keyEvents)['at'] : null,
            ];
        }

        return $catalogue;
    }

    /**
     * One backup run. Never throws for a per-file problem: each failure is
     * recorded and the remaining files are still backed up; the run is
     * marked failed if anything went wrong so it is visible.
     *
     * @param  bool  $acceptDeletions  accept a mass deletion the guard would otherwise hold back
     */
    public function run(bool $acceptDeletions = false): BackupRun
    {
        $run = BackupRun::begin(BackupRun::TYPE_FILES);
        $failures = [];
        $copied = [];
        $tombstoned = [];
        $revived = [];

        try {
            // Nothing is read or written unless the keys to encrypt AND sign are valid.
            $keys = BackupKeys::fromConfig();
            BackupStorage::assertIsolated();
            $source = BackupStorage::source();
            $backup = BackupStorage::backup();

            $inventory = $this->inventory($source);
            $versions = $this->versions($backup);
            $events = $this->events($backup);
            $toTombstone = $this->toTombstone($inventory, $versions, $events);

            $warnings = [];
            $pendingDeletions = [];
            $acceptedDeletions = 0;

            if ($this->guardTrips(count($toTombstone), count($versions))) {
                if ($acceptDeletions) {
                    $acceptedDeletions = count($toTombstone);
                } else {
                    // Hold back ONLY the deletion decisions. Their copies stay
                    // untouched; everything else is still backed up below.
                    $pendingDeletions = $toTombstone;
                    $toTombstone = [];
                    $warnings[] = sprintf(
                        'DELETION GUARD: the source listing is missing %d of the %d files already backed up. They were NOT marked deleted (their backup copies are untouched) and every other file was still backed up. Check for a wrong source bucket or credentials; if the deletion is real, accept it with `php artisan backup:files --accept-deletions`.',
                        count($pendingDeletions),
                        count($versions),
                    );
                    Log::warning('Backup deletion guard tripped.', ['missing' => count($pendingDeletions), 'backed_up' => count($versions)]);
                }
            }

            $references = $this->references->all();
            $now = CarbonImmutable::now('UTC');
            $needed = $this->toCopy($inventory, $versions, $keys->recipientSetId());

            foreach ($needed as $key => $info) {
                try {
                    $copied[] = $this->copyOne($source, $backup, $keys, $key, $info['size'], $info['mtime'], $references[$key] ?? null);
                    if (isset($versions[$key]) && $this->isDeleted($versions[$key], $events[$key] ?? [])) {
                        $this->writeEvent($backup, $key, $now, 'alive', $versions[$key]);
                        $revived[] = $key;
                    }
                } catch (Throwable $e) {
                    $failures[] = ['key' => $key, 'error' => $this->describe($e)];
                }
            }

            // A file that came back unchanged after a (possibly mistaken) tombstone.
            foreach ($inventory as $key => $info) {
                if (isset($needed[$key]) || ! isset($versions[$key])) {
                    continue;
                }
                if ($this->isDeleted($versions[$key], $events[$key] ?? [])) {
                    try {
                        $this->writeEvent($backup, $key, $now, 'alive', $versions[$key]);
                        $revived[] = $key;
                    } catch (Throwable $e) {
                        $failures[] = ['key' => $key, 'error' => $this->describe($e)];
                    }
                }
            }

            foreach ($toTombstone as $key) {
                try {
                    $this->writeEvent($backup, $key, $now, 'deleted', $versions[$key]);
                    $tombstoned[] = $key;
                } catch (Throwable $e) {
                    $failures[] = ['key' => $key, 'error' => $this->describe($e)];
                }
            }

            $summary = [
                'source_files' => count($inventory),
                'copied' => count($copied),
                'unchanged' => count($inventory) - count($needed),
                'tombstoned' => count($tombstoned),
                'revived' => count($revived),
                'failed' => count($failures),
                'warnings' => $warnings,
                'deletion_guard_tripped' => $pendingDeletions !== [],
                'pending_deletions' => count($pendingDeletions),
                'pending_deletion_examples' => array_slice($pendingDeletions, 0, 10),
                'deletions_accepted' => $acceptedDeletions,
            ];

            try {
                $this->writeManifest($backup, $keys, $run, $now, $copied, $tombstoned, $revived, $failures, $summary);
            } catch (Throwable $e) {
                $failures[] = ['key' => '(manifest)', 'error' => $this->describe($e)];
                $summary['failed'] = count($failures);
            }

            return $failures === []
                ? $run->succeed($summary)
                : $run->fail(count($failures).' file(s) could not be backed up; first: '.$failures[0]['key'].' - '.$failures[0]['error'], $summary + ['failures' => array_slice($failures, 0, 20)]);
        } catch (Throwable $e) {
            $run->fail($this->describe($e), ['copied' => count($copied), 'failed' => count($failures)]);

            return $run;
        }
    }

    /**
     * Retention: removes copies past the retention period (and database dumps
     * and manifests likewise). Never removes the newest version of a file that
     * still exists, nor the newest few database dumps.
     */
    public function prune(?CarbonInterface $now = null): BackupRun
    {
        $run = BackupRun::begin(BackupRun::TYPE_PRUNE);

        try {
            $backup = BackupStorage::backup();
            $now = CarbonImmutable::instance($now ?? now());
            $cutoff = $now->subDays((int) config('backup.retention_days'));

            $removed = ['versions' => 0, 'tombstones' => 0, 'manifests' => 0, 'database_backups' => 0];
            $versions = $this->versions($backup);
            $events = $this->events($backup);

            foreach ($versions as $key => $list) {
                $keyEvents = $events[$key] ?? [];

                if ($this->isDeleted($list, $keyEvents)) {
                    // Deleted from the source: keep everything for the recovery window, then drop it all.
                    if (end($keyEvents)['at']->lessThanOrEqualTo($cutoff)) {
                        foreach ($list as $version) {
                            $backup->delete($version['path']);
                            $removed['versions']++;
                        }
                        foreach ($keyEvents as $event) {
                            $backup->delete($event['path']);
                            $removed['tombstones']++;
                        }
                    }

                    continue;
                }

                // Still exists: an older version goes 30 days after it was replaced.
                for ($i = 0; $i < count($list) - 1; $i++) {
                    if ($list[$i + 1]['written_at']->lessThanOrEqualTo($cutoff)) {
                        $backup->delete($list[$i]['path']);
                        $removed['versions']++;
                    }
                }

                // Old tombstone/alive markers of a file that is live again.
                foreach ($keyEvents as $event) {
                    if ($event['at']->lessThanOrEqualTo($cutoff)) {
                        $backup->delete($event['path']);
                        $removed['tombstones']++;
                    }
                }
            }

            // Markers whose file versions are all gone.
            foreach ($events as $key => $keyEvents) {
                if (isset($versions[$key])) {
                    continue;
                }
                foreach ($keyEvents as $event) {
                    if ($event['at']->lessThanOrEqualTo($cutoff)) {
                        $backup->delete($event['path']);
                        $removed['tombstones']++;
                    }
                }
            }

            $removed['manifests'] = $this->pruneManifests($backup, $cutoff);
            $removed['database_backups'] = $this->pruneDatabaseBackups($backup, $cutoff);

            return $run->succeed($removed + ['cutoff' => $cutoff->toIso8601String()]);
        } catch (Throwable $e) {
            return $run->fail($this->describe($e));
        }
    }

    private function guardTrips(int $toTombstone, int $backedUp): bool
    {
        return $toTombstone >= self::MASS_DELETION_MIN && $toTombstone > $backedUp / 2;
    }

    /**
     * @param  array<string, array{size: int, mtime: CarbonImmutable}>  $inventory
     * @param  array<string, list<array<string, mixed>>>  $versions
     * @return array<string, array{size: int, mtime: CarbonImmutable}>
     */
    private function toCopy(array $inventory, array $versions, string $recipientSet): array
    {
        $needed = [];

        foreach ($inventory as $key => $info) {
            $signature = $info['mtime']->format(self::TIMESTAMP_FORMAT).'-'.$info['size'].'-'.$recipientSet;
            $already = isset($versions[$key]) && in_array($signature, array_column($versions[$key], 'signature'), true);

            if (! $already) {
                $needed[$key] = $info;
            }
        }

        return $needed;
    }

    /**
     * Keys backed up but gone from the source and not already marked deleted.
     *
     * @param  array<string, mixed>  $inventory
     * @param  array<string, list<array<string, mixed>>>  $versions
     * @param  array<string, list<array<string, mixed>>>  $events
     * @return list<string>
     */
    private function toTombstone(array $inventory, array $versions, array $events): array
    {
        $missing = [];

        foreach ($versions as $key => $list) {
            if (! isset($inventory[$key]) && ! $this->isDeleted($list, $events[$key] ?? [])) {
                $missing[] = $key;
            }
        }

        return $missing;
    }

    /**
     * Currently considered deleted from the source: the latest marker is a
     * "deleted" one and no newer version of the file has been backed up since.
     *
     * @param  list<array<string, mixed>>  $versions
     * @param  list<array<string, mixed>>  $events
     */
    private function isDeleted(array $versions, array $events): bool
    {
        if ($events === [] || $versions === []) {
            return false;
        }

        $latestEvent = end($events);
        $latestVersion = end($versions);

        return $latestEvent['type'] === 'deleted' && $latestEvent['at']->greaterThan($latestVersion['source_time']);
    }

    /**
     * @param  list<array<string, mixed>>  $versions
     */
    private function writeEvent(FilesystemAdapter $backup, string $key, CarbonImmutable $now, string $type, array $versions): void
    {
        $latest = end($versions);
        $suffix = $type === 'alive' ? '.alive' : '';

        $backup->put("tombstones/{$key}/".$now->format(self::TIMESTAMP_FORMAT).$suffix, json_encode([
            'key' => $key,
            'event' => $type,
            'last_version' => $latest['version'],
            'detected_at' => $now->toIso8601String(),
            'reason' => $type === 'deleted' ? 'missing_from_source' : 'present_in_source_again',
        ], JSON_UNESCAPED_SLASHES));
    }

    /**
     * Reads one source file, encrypts and signs it, and stores it under its
     * original key. The plaintext never touches the backup bucket.
     *
     * @param  array<string, mixed>|null  $reference
     * @return array<string, mixed>
     */
    private function copyOne(FilesystemAdapter $source, FilesystemAdapter $backup, BackupKeys $keys, string $key, int $size, CarbonImmutable $mtime, ?array $reference): array
    {
        $read = $source->readStream($key);
        if (! is_resource($read)) {
            throw new BackupException("Could not read [{$key}] from the source.");
        }

        $plain = fopen('php://temp/maxmemory:8388608', 'w+b');
        $hash = hash_init('sha256');
        $bytes = 0;

        try {
            while (! feof($read)) {
                $chunk = fread($read, 1_048_576);
                if ($chunk === false) {
                    throw new BackupException("Reading [{$key}] from the source failed part-way.");
                }
                hash_update($hash, $chunk);
                fwrite($plain, $chunk);
                $bytes += strlen($chunk);
            }
        } catch (Throwable $e) {
            fclose($plain);
            throw $e;
        } finally {
            fclose($read);
        }

        if ($bytes !== $size) {
            fclose($plain);
            throw new BackupException("[{$key}] read {$bytes} bytes but the listing said {$size}; not backed up.");
        }

        $plainSha256 = hash_final($hash);

        $encrypted = fopen('php://temp/maxmemory:8388608', 'w+b');
        try {
            rewind($plain);
            $result = BackupEncryption::encryptStream($plain, $encrypted, $keys->recipients, $keys->signingSecret, $key);
        } catch (Throwable $e) {
            fclose($encrypted);
            throw $e;
        } finally {
            fclose($plain);
        }

        $version = $mtime->format(self::TIMESTAMP_FORMAT).'-'.$size.'-'.$keys->recipientSetId().'-'.substr($result['sha256'], 0, 16);
        $path = "files/{$key}/{$version}";

        rewind($encrypted);
        try {
            $backup->writeStream($path, $encrypted);
        } finally {
            fclose($encrypted);
        }

        if ($backup->size($path) !== $result['stored_bytes']) {
            $backup->delete($path);
            throw new BackupException("[{$key}] was written to the backup with a different size; removed and not counted.");
        }

        return [
            'key' => $key,
            'version' => $version,
            'size' => $size,
            'stored_size' => $result['stored_bytes'],
            'sha256' => $plainSha256,
            'stored_sha256' => $result['sha256'],
            'recipients' => $keys->recipientIds(),
            'tenant_id' => FileReferenceInventory::tenantOf($key),
            'source_modified_at' => $mtime->toIso8601String(),
            'reference' => $reference === null ? null : [
                'table' => $reference['table'],
                'id' => $reference['id'],
                'original_filename' => $reference['original_filename'],
                'mime_type' => $reference['mime_type'],
                'reference' => $reference['reference'],
            ],
        ];
    }

    /**
     * The manifest names customers' files, so it is encrypted and signed like
     * everything else in the bucket.
     *
     * @param  list<array<string, mixed>>  $copied
     * @param  list<string>  $tombstoned
     * @param  list<string>  $revived
     * @param  list<array{key: string, error: string}>  $failures
     * @param  array<string, mixed>  $summary
     */
    private function writeManifest(FilesystemAdapter $backup, BackupKeys $keys, BackupRun $run, CarbonImmutable $now, array $copied, array $tombstoned, array $revived, array $failures, array $summary): void
    {
        $json = json_encode([
            'run_id' => $run->id,
            'created_at' => $now->toIso8601String(),
            'prefixes' => config('backup.prefixes'),
            'summary' => $summary,
            'copied' => $copied,
            'tombstoned' => $tombstoned,
            'revived' => $revived,
            'failures' => $failures,
        ], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);

        $plain = fopen('php://temp', 'w+b');
        $encrypted = fopen('php://temp/maxmemory:8388608', 'w+b');

        try {
            fwrite($plain, (string) $json);
            rewind($plain);
            BackupEncryption::encryptStream($plain, $encrypted, $keys->recipients, $keys->signingSecret, 'file-manifest');
            rewind($encrypted);
            $backup->writeStream(sprintf('manifests/files/%s/%s.json.enc', $now->format('Y/m/d'), $run->id), $encrypted);
        } finally {
            fclose($plain);
            fclose($encrypted);
        }
    }

    private function pruneManifests(FilesystemAdapter $backup, CarbonImmutable $cutoff): int
    {
        $removed = 0;

        foreach ($this->files($backup, 'manifests') as $file) {
            if (preg_match('#^manifests/files/(\d{4})/(\d{2})/(\d{2})/#', $file['path'], $m) === 1) {
                $day = CarbonImmutable::create((int) $m[1], (int) $m[2], (int) $m[3], 0, 0, 0, 'UTC');
                if ($day->addDay()->lessThanOrEqualTo($cutoff)) {
                    $backup->delete($file['path']);
                    $removed++;
                }
            }
        }

        return $removed;
    }

    /**
     * Database dumps are `db/{Y}/{m}/{d}/{name}.dump.enc` with a sibling
     * `{name}.manifest.enc`. Older than the cutoff goes, except the newest N.
     */
    private function pruneDatabaseBackups(FilesystemAdapter $backup, CarbonImmutable $cutoff): int
    {
        $bases = [];

        foreach ($this->files($backup, 'db') as $file) {
            if (preg_match('#^(db/(\d{4})/(\d{2})/(\d{2})/[^/]+?)\.(dump\.enc|manifest\.enc)$#', $file['path'], $m) === 1) {
                $bases[$m[1]] = CarbonImmutable::create((int) $m[2], (int) $m[3], (int) $m[4], 0, 0, 0, 'UTC');
            }
        }

        arsort($bases);
        $keep = array_slice(array_keys($bases), 0, max(0, (int) config('backup.keep_min_database_backups')));
        $removed = 0;

        foreach ($bases as $base => $day) {
            if (in_array($base, $keep, true) || $day->addDay()->greaterThan($cutoff)) {
                continue;
            }
            $backup->delete($base.'.dump.enc');
            $backup->delete($base.'.manifest.enc');
            $removed++;
        }

        return $removed;
    }

    /**
     * @return array<string, array{size: int, mtime: CarbonImmutable}>
     */
    private function inventory(FilesystemAdapter $disk): array
    {
        $inventory = [];

        foreach ((array) config('backup.prefixes') as $prefix) {
            foreach ($this->files($disk, $prefix) as $file) {
                $inventory[$file['path']] = ['size' => $file['size'], 'mtime' => $file['modified']];
            }
        }

        return $inventory;
    }

    /**
     * @return array<string, list<array{version: string, path: string, signature: string, source_time: CarbonImmutable, written_at: CarbonImmutable, size: int, stored_size: int, recipient_set: string, ciphertext_id: string}>>
     */
    private function versions(FilesystemAdapter $backup, string $keyPrefix = ''): array
    {
        $versions = [];

        foreach ($this->files($backup, $keyPrefix === '' ? 'files' : 'files/'.trim($keyPrefix, '/')) as $file) {
            $version = basename($file['path']);
            if (preg_match(self::VERSION_PATTERN, $version, $m) !== 1) {
                continue;
            }

            $key = substr(dirname($file['path']), strlen('files/'));
            $versions[$key][] = [
                'version' => $version,
                'path' => $file['path'],
                'signature' => $m[1].'-'.$m[2].'-'.$m[3],
                'source_time' => CarbonImmutable::createFromFormat(self::TIMESTAMP_FORMAT, $m[1], 'UTC'),
                'written_at' => $file['modified'],
                // The PLAINTEXT size (from the name): what the database row records.
                'size' => (int) $m[2],
                'stored_size' => $file['size'],
                'recipient_set' => $m[3],
                'ciphertext_id' => $m[4],
            ];
        }

        foreach ($versions as &$list) {
            usort($list, fn (array $a, array $b) => [$a['source_time']->getTimestamp(), $a['written_at']->getTimestamp(), $a['version']] <=> [$b['source_time']->getTimestamp(), $b['written_at']->getTimestamp(), $b['version']]);
        }

        return $versions;
    }

    /**
     * Deleted/alive markers per key, oldest first.
     *
     * @return array<string, list<array{path: string, at: CarbonImmutable, type: string}>>
     */
    private function events(FilesystemAdapter $backup, string $keyPrefix = ''): array
    {
        $events = [];

        foreach ($this->files($backup, $keyPrefix === '' ? 'tombstones' : 'tombstones/'.trim($keyPrefix, '/')) as $file) {
            $name = basename($file['path']);
            $type = str_ends_with($name, '.alive') ? 'alive' : 'deleted';

            try {
                $at = CarbonImmutable::createFromFormat(self::TIMESTAMP_FORMAT, str_replace('.alive', '', $name), 'UTC');
            } catch (Throwable) {
                $at = false;
            }
            if ($at === false) {
                continue; // a stray object must never break a run
            }

            $key = substr(dirname($file['path']), strlen('tombstones/'));
            $events[$key][] = ['path' => $file['path'], 'at' => $at, 'type' => $type];
        }

        foreach ($events as &$list) {
            // Same-second ties: a "deleted" marker sorts before the "alive" that reverses it.
            usort($list, fn (array $a, array $b) => [$a['at']->getTimestamp(), $a['type'] === 'alive' ? 1 : 0] <=> [$b['at']->getTimestamp(), $b['type'] === 'alive' ? 1 : 0]);
        }

        return $events;
    }

    /**
     * @return list<array{path: string, size: int, modified: CarbonImmutable}>
     */
    private function files(FilesystemAdapter $disk, string $prefix): array
    {
        $files = [];

        foreach ($disk->getDriver()->listContents($prefix, true) as $item) {
            if (! $item->isFile() || str_starts_with(basename($item->path()), '.deendoon')) {
                continue;
            }

            $files[] = [
                'path' => $item->path(),
                'size' => (int) $item->fileSize(),
                'modified' => CarbonImmutable::createFromTimestampUTC((int) ($item->lastModified() ?? 0)),
            ];
        }

        return $files;
    }

    private function describe(Throwable $e): string
    {
        return class_basename($e).': '.mb_substr($e->getMessage(), 0, 300);
    }
}
