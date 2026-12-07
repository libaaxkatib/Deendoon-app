<?php

namespace App\Services\Backup;

use App\Models\BackupRun;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Daily, encrypted PostgreSQL backups, kept apart from the primary database
 * and from the primary files bucket.
 *
 * A run: `pg_dump` (custom format, so single tables can be restored) from a
 * consistent snapshot → encrypt to the two OFFLINE recovery keys and sign
 * (the server can never decrypt it) → upload to the backup bucket as
 * `db/{Y}/{m}/{d}/deendoon-{timestamp}.dump.enc` plus an ENCRYPTED, signed
 * `.manifest.enc` (sizes, SHA-256 of the encrypted file, per-table row counts
 * taken in the same snapshot as the dump, key ids) → read the uploaded copy
 * back and confirm its checksum. There is no unencrypted fallback: without
 * valid keys the run fails before anything is dumped.
 *
 * Restoring (offline, with a private recovery key) goes through
 * {@see restoreToScratch()} into an ISOLATED scratch database, never the
 * primary one, and compares what came back against the manifest.
 *
 * The existing on-demand "Database Backup" download in the Web Panel
 * (DatabaseBackupService) is separate; it shares the connection resolver.
 */
class EncryptedDatabaseBackupService
{
    private const DUMP_CONTEXT = 'database';

    private const MANIFEST_CONTEXT = 'database-manifest';

    public function run(): BackupRun
    {
        $run = BackupRun::begin(BackupRun::TYPE_DATABASE);
        $workDir = rtrim((string) config('backup.temp_dir'), '/\\').DIRECTORY_SEPARATOR.$run->id;

        try {
            // Validates the keys (and fails the run) before anything is dumped.
            $keys = BackupKeys::fromConfig();
            $backup = BackupStorage::backup();

            File::ensureDirectoryExists($workDir);
            $dumpPath = $workDir.DIRECTORY_SEPARATOR.'deendoon.dump';
            $encryptedPath = $workDir.DIRECTORY_SEPARATOR.'deendoon.dump.enc';

            [$rowCounts, $consistent, $clientVersion] = $this->dumpWithRowCounts($dumpPath);

            $result = BackupEncryption::encryptFile($dumpPath, $encryptedPath, $keys->recipients, $keys->signingSecret, self::DUMP_CONTEXT);
            @unlink($dumpPath); // the readable dump never outlives encryption

            $now = CarbonImmutable::now('UTC');
            $base = sprintf('db/%s/deendoon-%s', $now->format('Y/m/d'), $now->format('Ymd\THis\Z'));

            // The read-back check covers the WHOLE stored file; the manifest records the digest the signature covers.
            $this->upload($backup, $encryptedPath, "{$base}.dump.enc", $result['stored_bytes'], (string) hash_file('sha256', $encryptedPath));

            $this->putEncryptedJson($backup, "{$base}.manifest.enc", $keys, self::MANIFEST_CONTEXT, [
                'format' => 'DDBK2',
                'created_at' => $now->toIso8601String(),
                'database_server' => $this->serverVersion(),
                'pg_dump' => $clientVersion,
                'dump_format' => 'pg_dump custom (-Fc)',
                'plain_size' => $result['plain_bytes'],
                'encrypted_size' => $result['stored_bytes'],
                'encrypted_sha256' => $result['sha256'],
                'recipients' => $keys->recipientIds(),
                'row_counts_from_dump_snapshot' => $consistent,
                'tables' => count($rowCounts),
                'row_counts' => $rowCounts,
            ]);

            return $run->succeed([
                'path' => "{$base}.dump.enc",
                'encrypted_size' => $result['stored_bytes'],
                'tables' => count($rowCounts),
                'rows' => array_sum($rowCounts),
                'consistent_snapshot' => $consistent,
            ]);
        } catch (Throwable $e) {
            return $run->fail(class_basename($e).': '.mb_substr($e->getMessage(), 0, 400));
        } finally {
            File::deleteDirectory($workDir);
        }
    }

    /**
     * The backups on the backup disk, newest first.
     *
     * @return list<array{base: string, created: CarbonImmutable, encrypted_size: int}>
     */
    public function list(): array
    {
        $disk = BackupStorage::backup();
        $backups = [];

        foreach ($disk->getDriver()->listContents('db', true) as $item) {
            if ($item->isFile() && preg_match('#^(db/(\d{4})/(\d{2})/(\d{2})/deendoon-(\d{8}T\d{6}Z))\.dump\.enc$#', $item->path(), $m) === 1) {
                $backups[] = [
                    'base' => $m[1],
                    'created' => CarbonImmutable::createFromFormat('Ymd\THis\Z', $m[5], 'UTC'),
                    'encrypted_size' => (int) $item->fileSize(),
                ];
            }
        }

        usort($backups, fn (array $a, array $b) => $b['created']->getTimestamp() <=> $a['created']->getTimestamp());

        return $backups;
    }

    /**
     * Integrity check of a stored backup WITHOUT any private key: the object's
     * SHA-256 must match its footer and the footer's signature must verify
     * against the signing public key. With a recovery key pair it additionally
     * decrypts the whole file (every chunk is authenticated) and checks it is a
     * PostgreSQL dump.
     *
     * @return array{base: string, checksum_ok: bool, signature_ok: bool|null, decrypts: bool|null, is_pg_dump: bool|null}
     */
    public function verify(string $base, ?BackupReadKeys $keys = null): array
    {
        $disk = BackupStorage::backup();
        if (! $disk->exists("{$base}.dump.enc")) {
            throw new BackupException("Backup [{$base}] was not found on the backup disk.");
        }

        $verifyKeys = $keys !== null ? $keys->signingPublicKeys : BackupKeys::configuredVerifyKeys();
        $workDir = rtrim((string) config('backup.temp_dir'), '/\\').DIRECTORY_SEPARATOR.'verify-'.bin2hex(random_bytes(4));

        try {
            File::ensureDirectoryExists($workDir);
            $local = $this->download($disk, "{$base}.dump.enc", $workDir.DIRECTORY_SEPARATOR.'backup.enc');

            $in = fopen($local, 'rb');
            try {
                $check = BackupEncryption::verifyStream($in, $verifyKeys, self::DUMP_CONTEXT);
            } finally {
                fclose($in);
            }

            $result = [
                'base' => $base,
                'checksum_ok' => $check['intact'],
                'signature_ok' => $check['signature_ok'],
                'decrypts' => null,
                'is_pg_dump' => null,
            ];

            if ($keys !== null) {
                $plain = $workDir.DIRECTORY_SEPARATOR.'backup.dump';
                try {
                    BackupEncryption::decryptFile($local, $plain, $keys->secretKeyPair, self::DUMP_CONTEXT, $keys->signingPublicKeys);
                    $result['decrypts'] = true;
                    $result['is_pg_dump'] = str_starts_with((string) file_get_contents($plain, false, null, 0, 5), 'PGDMP');
                } catch (BackupException) {
                    $result['decrypts'] = false;
                    $result['is_pg_dump'] = false;
                }
            }

            return $result;
        } finally {
            File::deleteDirectory($workDir);
        }
    }

    /**
     * Restores a backup into the SCRATCH database (never the primary one) and
     * compares what came back with the manifest's per-table row counts.
     *
     * @return array{base: string, tables_expected: int, tables_restored: int, matching: int, mismatched: array<string, array{expected: int, actual: int|null}>, ok: bool}
     */
    public function restoreToScratch(?string $base, BackupReadKeys $keys): array
    {
        $scratch = $this->assertScratchIsSafe();

        $base ??= $this->list()[0]['base'] ?? throw new BackupException('There is no database backup to restore.');
        $disk = BackupStorage::backup();
        $manifest = $this->manifest($disk, $base, $keys);
        $workDir = rtrim((string) config('backup.temp_dir'), '/\\').DIRECTORY_SEPARATOR.'restore-'.bin2hex(random_bytes(4));

        try {
            File::ensureDirectoryExists($workDir);
            $encrypted = $this->download($disk, "{$base}.dump.enc", $workDir.DIRECTORY_SEPARATOR.'backup.enc');

            $in = fopen($encrypted, 'rb');
            try {
                $check = BackupEncryption::verifyStream($in, $keys->signingPublicKeys, self::DUMP_CONTEXT);
            } finally {
                fclose($in);
            }
            if (! $check['intact'] || ! hash_equals((string) ($manifest['encrypted_sha256'] ?? ''), (string) $check['sha256'])) {
                throw new BackupException('The stored backup does not match its recorded checksum; it was NOT restored.');
            }

            $plain = $workDir.DIRECTORY_SEPARATOR.'backup.dump';
            BackupEncryption::decryptFile($encrypted, $plain, $keys->secretKeyPair, self::DUMP_CONTEXT, $keys->signingPublicKeys);

            $result = $this->process()
                ->env(DatabaseConnectionSettings::processEnvironment($scratch))
                ->run([
                    (string) config('backup.pg_restore_binary'),
                    '--host='.$scratch['host'],
                    '--port='.$scratch['port'],
                    '--username='.$scratch['username'],
                    '--dbname='.$scratch['database'],
                    '--no-password',
                    '--no-owner',
                    '--no-privileges',
                    '--clean',
                    '--if-exists',
                    $plain,
                ]);

            if ($result->failed()) {
                throw new BackupException("pg_restore into the scratch database failed (exit status {$result->exitCode()})".$this->errorDetail($result, $scratch));
            }

            return ['base' => $base] + $this->compareRowCounts((string) config('backup.scratch_connection'), $manifest['row_counts']);
        } finally {
            File::deleteDirectory($workDir);
        }
    }

    /**
     * Compares per-table row counts on a connection with the expected ones.
     *
     * @param  array<string, int>  $expected
     * @return array{tables_expected: int, tables_restored: int, matching: int, mismatched: array<string, array{expected: int, actual: int|null}>, ok: bool}
     */
    public function compareRowCounts(string $connection, array $expected): array
    {
        $actual = $this->rowCounts($connection);
        $matching = 0;
        $mismatched = [];

        foreach ($expected as $table => $count) {
            if (($actual[$table] ?? null) === $count) {
                $matching++;
            } else {
                $mismatched[$table] = ['expected' => $count, 'actual' => $actual[$table] ?? null];
            }
        }

        return [
            'tables_expected' => count($expected),
            'tables_restored' => count($actual),
            'matching' => $matching,
            'mismatched' => $mismatched,
            'ok' => $mismatched === [],
        ];
    }

    /**
     * The scratch connection must be an obviously separate, throw-away
     * PostgreSQL database: not the primary one, and named as scratch/test.
     * pg_restore runs with --clean, which DROPS objects, so this is the guard
     * that makes that safe.
     *
     * @return array<string, mixed>
     */
    public function assertScratchIsSafe(): array
    {
        $name = (string) config('backup.scratch_connection');
        $scratch = config("database.connections.{$name}");

        try {
            $primary = $this->primaryConnection();
        } catch (BackupException) {
            $primary = null; // the primary is not PostgreSQL, so it cannot be the scratch target
        }

        if (! is_array($scratch) || ($scratch['driver'] ?? null) !== 'pgsql' || empty($scratch['database']) || empty($scratch['username'])) {
            throw new BackupException('The scratch database is not configured: set BACKUP_SCRATCH_DB_DATABASE and BACKUP_SCRATCH_DB_USERNAME (a PostgreSQL database dedicated to restore tests).');
        }

        if (is_array($primary)
            && ($scratch['database'] ?? null) === ($primary['database'] ?? null)
            && ($scratch['host'] ?? null) === ($primary['host'] ?? null)
            && (string) ($scratch['port'] ?? '') === (string) ($primary['port'] ?? '')) {
            throw new BackupException('The scratch database is the PRIMARY database. A restore test must never run against it.');
        }

        if (preg_match('/scratch|restore|test/i', (string) $scratch['database']) !== 1) {
            throw new BackupException("The scratch database name [{$scratch['database']}] does not look like a throw-away database (it must contain 'scratch', 'restore' or 'test'). Refusing to restore into it.");
        }

        return $scratch;
    }

    /**
     * The primary database's EFFECTIVE PostgreSQL connection settings,
     * including anything supplied through DB_URL / DATABASE_URL (a seam so the
     * dump command can be tested without a real PostgreSQL server).
     *
     * @return array<string, mixed>
     */
    protected function primaryConnection(): array
    {
        return DatabaseConnectionSettings::resolve();
    }

    /**
     * The database server's major version (null when it is not PostgreSQL).
     */
    protected function serverMajorVersion(): ?int
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return null;
        }

        $row = DB::selectOne('show server_version_num');

        return $row === null ? null : intdiv((int) $row->server_version_num, 10000);
    }

    /**
     * pg_dump refuses a server newer than itself, but the message is easy to
     * miss in a nightly log, so the versions are compared up front and named.
     *
     * @return string the pg_dump version line (empty when the check was skipped)
     */
    public function assertClientCompatible(): string
    {
        $server = $this->serverMajorVersion();
        if ($server === null) {
            return '';
        }

        $binary = (string) config('backup.pg_dump_binary');
        $result = Process::timeout(30)->run([$binary, '--version']);
        $line = trim($result->output());

        if ($result->failed() || preg_match('/(\d+)(?:\.\d+)*/', (string) preg_replace('/^.*PostgreSQL\)\s*/', '', $line), $m) !== 1) {
            throw new BackupException("Could not run [{$binary}] to read its version. Is the PostgreSQL client installed? (set PG_DUMP_BINARY)");
        }

        $client = (int) $m[1];
        if ($client < $server) {
            throw new BackupException("pg_dump is version {$client} but the database server is version {$server}; a dump needs a client at least as new as the server. Install a matching client or set PG_DUMP_BINARY.");
        }

        return mb_substr($line, 0, 80);
    }

    /**
     * Dumps the database from ONE consistent snapshot and counts every table's
     * rows in that same snapshot, so the counts in the manifest describe the
     * dump exactly even while the application keeps writing.
     *
     * @return array{0: array<string, int>, 1: bool, 2: string} row counts, whether they are from the dump's snapshot, pg_dump version
     */
    protected function dumpWithRowCounts(string $dumpPath): array
    {
        $connection = DB::connection();
        $default = (string) config('database.default');

        if ($connection->getDriverName() !== 'pgsql' || $connection->transactionLevel() > 0) {
            $version = $this->dump($dumpPath, null);

            return [$this->rowCounts($default), false, $version];
        }

        $connection->beginTransaction();
        try {
            $connection->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $snapshot = (string) $connection->selectOne('select pg_export_snapshot() as snapshot')->snapshot;

            $version = $this->dump($dumpPath, $snapshot);

            return [$this->rowCounts($default), true, $version];
        } finally {
            $connection->rollBack();
        }
    }

    /**
     * @return string the pg_dump version line
     */
    private function dump(string $dumpPath, ?string $snapshot): string
    {
        $connection = $this->primaryConnection();
        $version = $this->assertClientCompatible();

        $arguments = [
            (string) config('backup.pg_dump_binary'),
            '--host='.$connection['host'],
            '--port='.(string) $connection['port'],
            '--username='.$connection['username'],
            '--format=custom',
            '--no-password',
            '--file='.$dumpPath,
        ];
        if ($snapshot !== null) {
            $arguments[] = '--snapshot='.$snapshot;
        }
        $arguments[] = $connection['database'];

        $result = $this->process()
            ->env(DatabaseConnectionSettings::processEnvironment($connection))
            ->run($arguments);

        if ($result->failed()) {
            throw new BackupException("pg_dump failed (exit status {$result->exitCode()})".$this->errorDetail($result, $connection));
        }

        if (! is_file($dumpPath) || filesize($dumpPath) === 0) {
            throw new BackupException('pg_dump reported success but produced no output.');
        }

        return $version;
    }

    /**
     * Captures the tool's own error text (the reason a dump failed) with the
     * password and any URL credentials removed. On Windows development
     * machines output is not captured (Symfony's pipe handling there needs a
     * writable system temp directory that `artisan serve` does not have).
     */
    private function process(): PendingProcess
    {
        $process = Process::timeout((int) config('backup.dump_timeout_seconds'));

        return PHP_OS_FAMILY === 'Windows' ? $process->quietly() : $process;
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    private function errorDetail(ProcessResult $result, array $settings): string
    {
        try {
            $stderr = $result->errorOutput();
        } catch (Throwable) {
            $stderr = ''; // output was disabled for this process (Windows development machines)
        }

        $clean = DatabaseConnectionSettings::redact($stderr, $settings);

        return $clean === '' ? '.' : ': '.$clean;
    }

    private function upload(FilesystemAdapter $disk, string $localPath, string $key, int $size, string $sha256): void
    {
        $stream = fopen($localPath, 'rb');
        try {
            $disk->writeStream($key, $stream);
        } finally {
            fclose($stream);
        }

        if ($disk->size($key) !== $size) {
            $disk->delete($key);
            throw new BackupException('The uploaded backup has a different size than the local file; removed.');
        }

        $read = $disk->readStream($key);
        $hash = hash_init('sha256');
        hash_update_stream($hash, $read);
        fclose($read);

        if (! hash_equals($sha256, hash_final($hash))) {
            $disk->delete($key);
            throw new BackupException('The uploaded backup failed its read-back checksum; removed.');
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function putEncryptedJson(FilesystemAdapter $disk, string $path, BackupKeys $keys, string $context, array $data): void
    {
        $plain = fopen('php://temp', 'w+b');
        $encrypted = fopen('php://temp/maxmemory:8388608', 'w+b');

        try {
            fwrite($plain, (string) json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            rewind($plain);
            BackupEncryption::encryptStream($plain, $encrypted, $keys->recipients, $keys->signingSecret, $context);
            rewind($encrypted);
            $disk->writeStream($path, $encrypted);
        } finally {
            fclose($plain);
            fclose($encrypted);
        }
    }

    private function download(FilesystemAdapter $disk, string $key, string $localPath): string
    {
        $read = $disk->readStream($key);
        if (! is_resource($read)) {
            throw new BackupException("Could not read [{$key}] from the backup disk.");
        }

        $out = fopen($localPath, 'wb');
        stream_copy_to_stream($read, $out);
        fclose($read);
        fclose($out);

        return $localPath;
    }

    /**
     * The (encrypted) manifest, decrypted with the recovery key.
     *
     * @return array{encrypted_size: int, encrypted_sha256: string, row_counts: array<string, int>}
     */
    private function manifest(FilesystemAdapter $disk, string $base, BackupReadKeys $keys): array
    {
        if (! $disk->exists("{$base}.manifest.enc") || ! $disk->exists("{$base}.dump.enc")) {
            throw new BackupException("Backup [{$base}] was not found on the backup disk.");
        }

        $encrypted = fopen('php://temp/maxmemory:8388608', 'w+b');
        $plain = fopen('php://temp', 'w+b');

        try {
            $read = $disk->readStream("{$base}.manifest.enc");
            stream_copy_to_stream($read, $encrypted);
            fclose($read);

            rewind($encrypted);
            BackupEncryption::decryptStream($encrypted, $plain, $keys->secretKeyPair, self::MANIFEST_CONTEXT, $keys->signingPublicKeys);
            rewind($plain);
            $manifest = json_decode((string) stream_get_contents($plain), true);
        } finally {
            fclose($encrypted);
            fclose($plain);
        }

        if (! is_array($manifest) || ! isset($manifest['encrypted_sha256'], $manifest['encrypted_size'])) {
            throw new BackupException("The manifest of backup [{$base}] is unreadable.");
        }

        $manifest['row_counts'] ??= [];

        return $manifest;
    }

    /**
     * Exact row count per table on a connection.
     *
     * @return array<string, int>
     */
    protected function rowCounts(?string $connection): array
    {
        $schema = Schema::connection($connection);
        $counts = [];

        foreach ($schema->getTables() as $table) {
            $name = $table['name'];
            if (str_starts_with($name, 'sqlite_') || (isset($table['schema']) && $table['schema'] !== null && ! in_array($table['schema'], ['public', 'main'], true))) {
                continue;
            }

            $counts[$name] = (int) DB::connection($connection)->table($name)->count();
        }

        ksort($counts);

        return $counts;
    }

    private function serverVersion(): ?string
    {
        try {
            $version = DB::selectOne('select version() as v');

            return isset($version->v) ? mb_substr((string) $version->v, 0, 120) : null;
        } catch (Throwable) {
            return null;
        }
    }
}
