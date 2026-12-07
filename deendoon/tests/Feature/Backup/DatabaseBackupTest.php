<?php

namespace Tests\Feature\Backup;

use App\Models\BackupRun;
use App\Models\Tenant;
use App\Services\Backup\BackupEncryption;
use App\Services\Backup\BackupException;
use App\Services\Backup\BackupReadKeys;
use App\Services\Backup\EncryptedDatabaseBackupService;
use App\Services\Backup\FileBackupService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Tests\Concerns\UsesBackupDisks;
use Tests\TestCase;

/**
 * Encrypted PostgreSQL backups: the dump pipeline, encryption to two offline
 * keys plus a signature (the server can not decrypt), integrity checks,
 * failure handling without leaking secrets, client/server version safety,
 * retention, and the scratch-database restore guard rails. pg_dump/pg_restore
 * are faked here; a real PostgreSQL round trip is covered by
 * PostgresRoundTripTest.
 */
class DatabaseBackupTest extends TestCase
{
    use RefreshDatabase, UsesBackupDisks;

    private const FAKE_DUMP = 'PGDMP-fake-custom-format-dump-';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpBackupDisks();
        config(['backup.scratch_connection' => 'backup_scratch']);
    }

    protected function tearDown(): void
    {
        $this->tearDownBackupDisks();
        parent::tearDown();
    }

    /** A service whose "primary database" is a fake PostgreSQL connection, so the real pg_dump command is exercised. */
    private function service(?int $serverMajor = null): EncryptedDatabaseBackupService
    {
        return new class($serverMajor) extends EncryptedDatabaseBackupService
        {
            public function __construct(private readonly ?int $fakeServerMajor) {}

            protected function primaryConnection(): array
            {
                return ['driver' => 'pgsql', 'host' => 'db.internal', 'port' => '5432', 'database' => 'deendoon', 'username' => 'app', 'password' => 'secret-pw', 'sslmode' => 'require'];
            }

            protected function serverMajorVersion(): ?int
            {
                return $this->fakeServerMajor;
            }

            /** Counts come from the real (test) database, whatever connection name is asked for. */
            protected function rowCounts(?string $connection): array
            {
                return parent::rowCounts(null);
            }
        };
    }

    private function fakePgDump(int $exitCode = 0, string $content = self::FAKE_DUMP, string $errorOutput = '', string $version = 'pg_dump (PostgreSQL) 18.7'): void
    {
        Process::fake(function (PendingProcess $process) use ($exitCode, $content, $errorOutput, $version) {
            $command = (array) $process->command;

            if (in_array('--version', $command, true)) {
                return Process::result(output: $version."\n");
            }

            foreach ($command as $argument) {
                if (str_starts_with((string) $argument, '--file=') && $exitCode === 0) {
                    file_put_contents(substr($argument, 7), $content);
                }
            }

            return Process::result(output: '', errorOutput: $exitCode === 0 ? '' : ($errorOutput ?: 'pg_dump: error'), exitCode: $exitCode);
        });
    }

    /** @return list<string> */
    private function storedBackups(): array
    {
        return array_values(array_filter($this->backupDisk()->allFiles('db'), fn ($p) => str_ends_with($p, '.dump.enc')));
    }

    private function baseOf(string $stored): string
    {
        return str_replace('.dump.enc', '', $stored);
    }

    // --- Daily encrypted backup ---

    public function test_a_daily_backup_stores_an_encrypted_dump_and_an_encrypted_signed_manifest(): void
    {
        Tenant::factory()->count(2)->create();
        $this->fakePgDump();

        $run = $this->service()->run();

        $this->assertSame(BackupRun::STATUS_SUCCESS, $run->status, (string) $run->error);
        $stored = $this->storedBackups();
        $this->assertCount(1, $stored);
        $this->assertMatchesRegularExpression('#^db/\d{4}/\d{2}/\d{2}/deendoon-\d{8}T\d{6}Z\.dump\.enc$#', $stored[0]);

        $manifestPath = $this->baseOf($stored[0]).'.manifest.enc';
        $this->assertTrue($this->backupDisk()->exists($manifestPath));
        $this->assertSame([], array_filter($this->backupDisk()->allFiles('db'), fn ($p) => str_ends_with($p, '.json')), 'no readable manifest');
        $this->assertStringNotContainsString('row_counts', (string) $this->backupDisk()->get($manifestPath));

        $manifest = json_decode($this->decryptedBackup($manifestPath, 'database-manifest'), true);
        $this->assertSame(hash('sha256', substr((string) $this->backupDisk()->get($stored[0]), 0, -100)), $manifest['encrypted_sha256']);
        $this->assertSame($this->backupDisk()->size($stored[0]), $manifest['encrypted_size']);
        $this->assertSame(2, $manifest['row_counts']['tenants']);
        $this->assertSame([BackupEncryption::fingerprint($this->primaryKeys['public']), BackupEncryption::fingerprint($this->secondaryKeys['public'])], $manifest['recipients']);
        $this->assertFalse($manifest['row_counts_from_dump_snapshot'], 'the in-memory SQLite test database has no exported snapshot');
    }

    public function test_the_stored_dump_is_encrypted_and_no_plaintext_copy_is_left_anywhere(): void
    {
        $this->fakePgDump();

        $this->service()->run();

        $stored = $this->storedBackups()[0];
        $this->assertStringNotContainsString('PGDMP', (string) $this->backupDisk()->get($stored));
        $this->assertStringNotContainsString(self::FAKE_DUMP, (string) $this->backupDisk()->get($stored));
        $this->assertSame([], File::allFiles($this->backupTestRoot.'/tmp') ?: [], 'the working directory is cleaned up');
    }

    public function test_the_server_configuration_alone_cannot_decrypt_but_either_offline_key_can(): void
    {
        $this->fakePgDump();
        $this->service()->run();
        $base = $this->baseOf($this->storedBackups()[0]);

        foreach (['primary', 'secondary'] as $which) {
            $report = $this->service()->verify($base, $this->readKeys($which));
            $this->assertTrue($report['decrypts'], "{$which} key decrypts");
            $this->assertTrue($report['is_pg_dump']);
            $this->assertTrue($report['signature_ok']);
        }

        $wrong = BackupReadKeys::from(BackupEncryption::generateKeyPair()['secret'], [$this->signingKeys['public']]);
        $this->assertFalse($this->service()->verify($base, $wrong)['decrypts']);

        // What the server config holds (public keys, the signing secret) opens nothing.
        foreach ([$this->primaryKeys['public'], $this->secondaryKeys['public'], $this->signingKeys['secret']] as $notAKey) {
            $this->assertFalse($this->service()->verify($base, BackupReadKeys::from($notAKey, [$this->signingKeys['public']]))['decrypts']);
        }
    }

    public function test_the_pg_dump_command_uses_custom_format_and_never_puts_the_password_on_the_command_line(): void
    {
        $this->fakePgDump();

        $this->service()->run();

        Process::assertRan(function (PendingProcess $process) {
            $command = implode(' ', (array) $process->command);

            return str_contains($command, '--format=custom')
                && str_contains($command, '--host=db.internal')
                && ! str_contains($command, 'secret-pw')
                && ($process->environment['PGPASSWORD'] ?? null) === 'secret-pw'
                && ($process->environment['PGSSLMODE'] ?? null) === 'require';
        });
    }

    // --- Failure handling ---

    public function test_a_failed_pg_dump_fails_the_run_and_uploads_nothing(): void
    {
        $this->fakePgDump(exitCode: 1);

        $run = $this->service()->run();

        $this->assertSame(BackupRun::STATUS_FAILED, $run->status);
        $this->assertStringContainsString('pg_dump failed', $run->error);
        $this->assertSame([], $this->backupDisk()->allFiles('db'));
        $this->assertDatabaseHas('backup_runs', ['type' => 'database', 'status' => 'failed']);
    }

    public function test_a_pg_dump_failure_reports_the_reason_but_never_a_password_or_url_credentials(): void
    {
        $this->fakePgDump(exitCode: 1, errorOutput: 'pg_dump: error: connection to server at "db.internal" failed: FATAL: password authentication failed for user "app" (password secret-pw) while using postgres://app:secret-pw@db.internal:5432/deendoon');

        $run = $this->service()->run();

        $this->assertSame(BackupRun::STATUS_FAILED, $run->status);
        if (PHP_OS_FAMILY !== 'Windows') {
            $this->assertStringContainsString('password authentication failed', $run->error, 'the useful reason is kept');
        }
        $this->assertStringNotContainsString('secret-pw', (string) $run->error);
        $this->assertStringNotContainsString('app:secret', (string) $run->error);
        $this->assertStringNotContainsString('secret-pw', json_encode($run->fresh()->summary ?? []));
    }

    public function test_without_any_encryption_key_nothing_is_dumped_and_no_unencrypted_backup_is_made(): void
    {
        config(['backup.encryption_public_key' => null, 'backup.encryption_public_key_secondary' => null]);
        Process::fake();

        $run = $this->service()->run();

        $this->assertSame(BackupRun::STATUS_FAILED, $run->status);
        $this->assertStringContainsString('No backup encryption key', $run->error);
        Process::assertNothingRan();
        $this->assertSame([], $this->backupDisk()->allFiles());
    }

    public function test_without_a_second_recovery_key_or_a_signing_key_nothing_is_dumped(): void
    {
        Process::fake();

        config(['backup.encryption_public_key_secondary' => null]);
        $single = $this->service()->run();
        $this->assertSame(BackupRun::STATUS_FAILED, $single->status);
        $this->assertStringContainsString('Only one backup recovery key', $single->error);

        config(['backup.encryption_public_key_secondary' => $this->secondaryKeys['public'], 'backup.signing_secret_key' => null]);
        $unsigned = $this->service()->run();
        $this->assertSame(BackupRun::STATUS_FAILED, $unsigned->status);
        $this->assertStringContainsString('BACKUP_SIGNING_SECRET_KEY', $unsigned->error);

        Process::assertNothingRan();
        $this->assertSame([], $this->backupDisk()->allFiles());
    }

    public function test_a_database_that_is_not_postgresql_is_refused(): void
    {
        if (config('database.connections.'.config('database.default').'.driver') === 'pgsql') {
            $this->markTestSkipped('The premise (a non-PostgreSQL primary) does not hold when the suite runs against PostgreSQL.');
        }

        Process::fake();

        $run = app(EncryptedDatabaseBackupService::class)->run();

        $this->assertSame(BackupRun::STATUS_FAILED, $run->status);
        $this->assertStringContainsString('only supported for the PostgreSQL driver', $run->error);
        Process::assertNothingRan();
    }

    public function test_a_backup_cannot_be_written_to_the_primary_files_bucket(): void
    {
        config(['backup.disk' => 't_primary']);
        $this->fakePgDump();

        $run = $this->service()->run();

        $this->assertSame(BackupRun::STATUS_FAILED, $run->status);
        $this->assertStringContainsString('same bucket/location', $run->error);
    }

    // --- pg_dump client / server compatibility ---

    public function test_a_pg_dump_older_than_the_database_server_is_refused_with_both_versions_named(): void
    {
        $this->fakePgDump(version: 'pg_dump (PostgreSQL) 17.5');

        $run = $this->service(serverMajor: 18)->run();

        $this->assertSame(BackupRun::STATUS_FAILED, $run->status);
        $this->assertStringContainsString('pg_dump is version 17 but the database server is version 18', $run->error);
        $this->assertSame([], $this->backupDisk()->allFiles('db'));
        Process::assertDidntRun(fn (PendingProcess $process) => in_array('--format=custom', (array) $process->command, true));
    }

    public function test_a_matching_or_newer_pg_dump_is_accepted(): void
    {
        foreach (['pg_dump (PostgreSQL) 18.7', 'pg_dump (PostgreSQL) 19.0'] as $version) {
            $this->fakePgDump(version: $version);

            $run = $this->service(serverMajor: 18)->run();

            $this->assertSame(BackupRun::STATUS_SUCCESS, $run->status, $version.': '.$run->error);
        }
    }

    public function test_a_missing_pg_dump_binary_is_reported_clearly(): void
    {
        Process::fake(fn () => Process::result(output: '', errorOutput: 'not found', exitCode: 127));

        $run = $this->service(serverMajor: 18)->run();

        $this->assertSame(BackupRun::STATUS_FAILED, $run->status);
        $this->assertStringContainsString('Could not run', $run->error);
        $this->assertStringContainsString('PG_DUMP_BINARY', $run->error);
    }

    // --- Integrity ---

    public function test_integrity_check_detects_a_tampered_truncated_or_forged_backup_without_any_private_key(): void
    {
        $this->fakePgDump(content: str_repeat('x', 200_000));
        $this->service()->run();
        $stored = $this->storedBackups()[0];
        $base = $this->baseOf($stored);

        $intact = $this->service()->verify($base);
        $this->assertTrue($intact['checksum_ok']);
        $this->assertTrue($intact['signature_ok'], 'the signature verifies against the signing key');

        $bytes = (string) $this->backupDisk()->get($stored);
        $this->backupDisk()->put($stored, substr_replace($bytes, 'Z', 500, 1));
        $tampered = $this->service()->verify($base, $this->readKeys());
        $this->assertFalse($tampered['checksum_ok']);
        $this->assertFalse($tampered['decrypts']);

        $this->backupDisk()->put($stored, substr($bytes, 0, 300));
        $truncated = $this->service()->verify($base);
        $this->assertFalse($truncated['checksum_ok']);

        // Re-encrypted by someone with only the public keys: intact, but not signed by us.
        $attacker = BackupEncryption::generateSigningKeyPair();
        $in = fopen('php://temp', 'w+b');
        fwrite($in, 'forged dump');
        rewind($in);
        $out = fopen('php://temp', 'w+b');
        BackupEncryption::encryptStream($in, $out, [$this->primaryKeys['public'], $this->secondaryKeys['public']], $attacker['secret'], 'database');
        rewind($out);
        $this->backupDisk()->put($stored, (string) stream_get_contents($out));
        $forged = $this->service()->verify($base);
        $this->assertTrue($forged['checksum_ok']);
        $this->assertFalse($forged['signature_ok']);
    }

    // --- Retention ---

    private function seedDatabaseBackup(string $date, string $time = '030000'): string
    {
        $base = sprintf('db/%s/deendoon-%sT%sZ', str_replace('-', '/', $date), str_replace('-', '', $date), $time);
        $this->backupDisk()->put("{$base}.dump.enc", 'enc');
        $this->backupDisk()->put("{$base}.manifest.enc", '{}');

        return $base;
    }

    public function test_database_backups_older_than_30_days_are_pruned_but_the_newest_few_are_always_kept(): void
    {
        $old = [
            $this->seedDatabaseBackup('2026-09-01'),
            $this->seedDatabaseBackup('2026-09-10'),
            $this->seedDatabaseBackup('2026-10-01'),
            $this->seedDatabaseBackup('2026-10-20'),
            $this->seedDatabaseBackup('2026-10-30'),
        ];
        $recent = [
            $this->seedDatabaseBackup('2026-12-04'),
            $this->seedDatabaseBackup('2026-12-05'),
        ];
        config(['backup.keep_min_database_backups' => 3]);

        $run = app(FileBackupService::class)->prune(now()->setDate(2026, 12, 6)->startOfDay());

        $this->assertSame(BackupRun::STATUS_SUCCESS, $run->status);
        foreach ($recent as $base) {
            $this->assertTrue($this->backupDisk()->exists("{$base}.dump.enc"), 'within 30 days: kept');
        }
        // 3 newest overall are kept: the two recent ones plus the newest old one (2026-10-30).
        $this->assertTrue($this->backupDisk()->exists("{$old[4]}.dump.enc"));
        $this->assertTrue($this->backupDisk()->exists("{$old[4]}.manifest.enc"));
        foreach ([$old[0], $old[1], $old[2], $old[3]] as $base) {
            $this->assertFalse($this->backupDisk()->exists("{$base}.dump.enc"), "{$base} is past retention");
            $this->assertFalse($this->backupDisk()->exists("{$base}.manifest.enc"));
        }
        $this->assertSame(4, $run->summary['database_backups']);
    }

    public function test_a_long_gap_in_backups_can_never_age_out_the_last_good_ones(): void
    {
        $bases = [
            $this->seedDatabaseBackup('2026-06-01'),
            $this->seedDatabaseBackup('2026-06-02'),
            $this->seedDatabaseBackup('2026-06-03'),
            $this->seedDatabaseBackup('2026-06-04'),
        ];
        config(['backup.keep_min_database_backups' => 3]);

        app(FileBackupService::class)->prune(now()->addYear());

        $this->assertFalse($this->backupDisk()->exists("{$bases[0]}.dump.enc"));
        foreach (array_slice($bases, 1) as $base) {
            $this->assertTrue($this->backupDisk()->exists("{$base}.dump.enc"), 'the newest three always survive');
        }
    }

    // --- Restore into an isolated scratch database ---

    private function configureScratch(string $database = 'deendoon_scratch_test'): void
    {
        config(['database.connections.backup_scratch' => [
            'driver' => 'pgsql', 'host' => 'scratch.internal', 'port' => '5432',
            'database' => $database, 'username' => 'scratch', 'password' => 'scratch-pw',
        ]]);
    }

    public function test_restoring_into_scratch_decrypts_runs_pg_restore_and_compares_row_counts(): void
    {
        Tenant::factory()->count(3)->create();
        $this->fakePgDump();
        $this->service()->run();
        $this->configureScratch();
        Process::fake(); // pg_restore succeeds

        $report = $this->service()->restoreToScratch(null, $this->readKeys('secondary'));

        $this->assertTrue($report['ok']);
        $this->assertSame(0, count($report['mismatched']));
        $this->assertGreaterThan(10, $report['matching']);
        Process::assertRan(function (PendingProcess $process) {
            $command = implode(' ', (array) $process->command);

            return str_contains($command, '--dbname=deendoon_scratch_test')
                && str_contains($command, '--host=scratch.internal')
                && str_contains($command, '--clean')
                && ! str_contains($command, 'scratch-pw');
        });
    }

    public function test_a_failed_pg_restore_is_reported_without_leaking_the_scratch_password(): void
    {
        $this->fakePgDump();
        $this->service()->run();
        $this->configureScratch();
        Process::fake(fn () => Process::result(output: '', errorOutput: 'pg_restore: error: could not connect, password scratch-pw rejected', exitCode: 1));

        try {
            $this->service()->restoreToScratch(null, $this->readKeys());
            $this->fail('A failed pg_restore must be reported');
        } catch (BackupException $e) {
            $this->assertStringContainsString('pg_restore into the scratch database failed', $e->getMessage());
            $this->assertStringNotContainsString('scratch-pw', $e->getMessage());
        }
    }

    public function test_a_row_count_difference_after_restore_is_reported(): void
    {
        $report = $this->service()->compareRowCounts('anything', ['tenants' => 5, 'users' => 0, 'no_such_table' => 1]);

        $this->assertFalse($report['ok']);
        $this->assertSame(['expected' => 5, 'actual' => 0], $report['mismatched']['tenants']);
        $this->assertSame(['expected' => 1, 'actual' => null], $report['mismatched']['no_such_table']);
        $this->assertSame(1, $report['matching']);
    }

    public function test_restore_is_refused_when_the_scratch_database_is_not_clearly_a_scratch_database(): void
    {
        $this->fakePgDump();
        $this->service()->run();
        Process::fake();

        foreach (['staging_db', 'production'] as $name) {
            $this->configureScratch($name);
            try {
                $this->service()->restoreToScratch(null, $this->readKeys());
                $this->fail("{$name} should be refused");
            } catch (BackupException $e) {
                $this->assertStringContainsString('does not look like a throw-away database', $e->getMessage());
            }
        }
        Process::assertDidntRun(fn (PendingProcess $process) => str_contains(implode(' ', (array) $process->command), 'pg_restore'));
    }

    public function test_restore_is_refused_when_the_scratch_database_is_the_primary_one(): void
    {
        $this->fakePgDump();
        $this->service()->run();
        // The test service's "primary" is db.internal:5432/deendoon; point the scratch connection at the very same database.
        config(['database.connections.backup_scratch' => [
            'driver' => 'pgsql', 'host' => 'db.internal', 'port' => '5432',
            'database' => 'deendoon', 'username' => 'x', 'password' => '',
        ]]);
        Process::fake();

        try {
            $this->service()->restoreToScratch(null, $this->readKeys());
            $this->fail('Restoring into the primary database must be refused.');
        } catch (BackupException $e) {
            $this->assertStringContainsString('PRIMARY database', $e->getMessage());
        }
        Process::assertDidntRun(fn (PendingProcess $process) => str_contains(implode(' ', (array) $process->command), 'pg_restore'));
    }

    public function test_restore_is_refused_when_no_scratch_database_is_configured(): void
    {
        $this->fakePgDump();
        $this->service()->run();
        config(['database.connections.backup_scratch.database' => null]);

        $this->expectException(BackupException::class);
        $this->expectExceptionMessage('scratch database is not configured');

        $this->service()->restoreToScratch(null, $this->readKeys());
    }

    public function test_a_stored_backup_that_fails_its_checksum_is_never_restored(): void
    {
        $this->fakePgDump();
        $this->service()->run();
        $stored = $this->storedBackups()[0];
        $this->backupDisk()->put($stored, $this->backupDisk()->get($stored).'tampered');
        $this->configureScratch();
        Process::fake();

        $this->expectException(BackupException::class);
        $this->expectExceptionMessage('does not match its recorded checksum');

        try {
            $this->service()->restoreToScratch(null, $this->readKeys());
        } finally {
            Process::assertDidntRun(fn (PendingProcess $process) => str_contains(implode(' ', (array) $process->command), 'pg_restore'));
        }
    }

    public function test_a_backup_signed_by_someone_else_is_never_restored(): void
    {
        $this->fakePgDump();
        $this->service()->run();
        $stored = $this->storedBackups()[0];
        $base = $this->baseOf($stored);

        $attacker = BackupEncryption::generateSigningKeyPair();
        $in = fopen('php://temp', 'w+b');
        fwrite($in, 'PGDMP evil');
        rewind($in);
        $out = fopen('php://temp', 'w+b');
        $result = BackupEncryption::encryptStream($in, $out, [$this->primaryKeys['public'], $this->secondaryKeys['public']], $attacker['secret'], 'database');
        rewind($out);
        $this->backupDisk()->put($stored, (string) stream_get_contents($out));
        $this->configureScratch();
        Process::fake();

        $this->expectException(BackupException::class);

        try {
            $this->service()->restoreToScratch($base, $this->readKeys());
        } finally {
            $this->assertNotSame('', $result['sha256']);
            Process::assertDidntRun(fn (PendingProcess $process) => str_contains(implode(' ', (array) $process->command), 'pg_restore'));
        }
    }
}
