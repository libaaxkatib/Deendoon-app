<?php

namespace Tests\Feature\Backup;

use App\Models\BackupRun;
use App\Models\Tenant;
use App\Services\Backup\EncryptedDatabaseBackupService;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\UsesBackupDisks;
use Tests\TestCase;

/**
 * REAL PostgreSQL round trip: real pg_dump (from one exported snapshot) ->
 * encrypt to two offline keys + sign -> backup disk -> verify without any
 * private key -> decrypt with EITHER recovery key -> real pg_restore into a
 * scratch database -> compare every table's row count and spot-check data. Also
 * proves a DB_URL-configured connection is dumped correctly.
 *
 * Opt-in: it needs a throw-away PostgreSQL server and the client binaries, so
 * it is skipped unless BACKUP_PG_INTEGRATION=1. Run it with the whole test run
 * pointed at that server, e.g.:
 *
 *   BACKUP_PG_INTEGRATION=1 DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_PORT=5432 \
 *   DB_DATABASE=deendoon_pgtest DB_USERNAME=postgres DB_PASSWORD= \
 *   PG_DUMP_BINARY=/usr/bin/pg_dump PG_RESTORE_BINARY=/usr/bin/pg_restore \
 *   php artisan test tests/Feature/Backup/PostgresRoundTripTest.php
 *
 * (DatabaseTruncation, not RefreshDatabase: pg_dump runs in a separate process
 * and only sees COMMITTED rows.) Never point it at a real database.
 */
class PostgresRoundTripTest extends TestCase
{
    use DatabaseTruncation, UsesBackupDisks;

    private const SCRATCH = 'deendoon_scratch_restore';

    /** The real connection settings, captured before a test deliberately breaks them. */
    private array $originalConnection;

    protected function setUp(): void
    {
        if (getenv('BACKUP_PG_INTEGRATION') !== '1') {
            $this->markTestSkipped('Set BACKUP_PG_INTEGRATION=1 (with a throw-away PostgreSQL) to run the real pg_dump/pg_restore round trip.');
        }

        parent::setUp();

        if (config('database.default') !== 'pgsql') {
            $this->markTestSkipped('This test must run with DB_CONNECTION=pgsql.');
        }

        $this->originalConnection = config('database.connections.pgsql');
        $this->setUpBackupDisks();
    }

    protected function tearDown(): void
    {
        if (isset($this->backupTestRoot)) {
            $this->tearDownBackupDisks();
        }
        parent::tearDown();
    }

    private function createScratchDatabase(): void
    {
        $primary = $this->originalConnection;
        config(['database.connections.pg_admin' => array_merge($primary, ['database' => 'postgres'])]);

        $admin = DB::connection('pg_admin');
        DB::purge('backup_scratch');
        $admin->statement('DROP DATABASE IF EXISTS '.self::SCRATCH.' WITH (FORCE)');
        $admin->statement('CREATE DATABASE '.self::SCRATCH);

        config(['database.connections.backup_scratch' => array_merge($primary, ['database' => self::SCRATCH])]);
        DB::purge('backup_scratch');
    }

    private function assertRoundTrip(): void
    {
        $this->createScratchDatabase();

        Tenant::factory()->create(['business_name' => 'Round Trip Trading Co']);
        Tenant::factory()->count(4)->create();

        $service = app(EncryptedDatabaseBackupService::class);

        // Backup: real pg_dump from an exported snapshot, encrypted, signed, uploaded, read back and checksummed.
        $run = $service->run();
        $this->assertSame(BackupRun::STATUS_SUCCESS, $run->status, (string) $run->error);
        $this->assertTrue($run->summary['consistent_snapshot'], 'the dump and the row counts share one snapshot');

        $stored = collect($this->backupDisk()->allFiles('db'))->first(fn ($p) => str_ends_with($p, '.dump.enc'));
        $this->assertNotNull($stored);
        $this->assertStringNotContainsString('PGDMP', (string) $this->backupDisk()->get($stored));
        $base = str_replace('.dump.enc', '', $stored);

        $manifest = json_decode($this->decryptedBackup("{$base}.manifest.enc", 'database-manifest'), true);
        $this->assertTrue($manifest['row_counts_from_dump_snapshot']);
        $this->assertMatchesRegularExpression('/pg_dump \(PostgreSQL\) \d+/', $manifest['pg_dump'], 'the real client version is recorded');

        // Integrity and authenticity without any private key, then with either recovery key.
        $check = $service->verify($base);
        $this->assertTrue($check['checksum_ok']);
        $this->assertTrue($check['signature_ok']);
        foreach (['primary', 'secondary'] as $which) {
            $deep = $service->verify($base, $this->readKeys($which));
            $this->assertTrue($deep['decrypts'], "{$which} recovery key decrypts");
            $this->assertTrue($deep['is_pg_dump']);
        }

        // Restore: real pg_restore into the SCRATCH database, never the primary.
        $report = $service->restoreToScratch($base, $this->readKeys('secondary'));

        $this->assertTrue($report['ok'], 'row counts differ: '.json_encode($report['mismatched']));
        $this->assertGreaterThan(40, $report['matching'], 'every application table was restored');
        $this->assertSame(0, count($report['mismatched']));

        // Spot-check real data, including that the primary was not touched.
        $restored = DB::connection('backup_scratch')->table('tenants')->where('business_name', 'Round Trip Trading Co')->first();
        $this->assertNotNull($restored, 'the restored database contains the original business');
        $this->assertSame(5, (int) DB::connection('backup_scratch')->table('tenants')->count());
        $this->assertSame(5, Tenant::count(), 'the primary database is unchanged');
    }

    public function test_a_real_database_backs_up_encrypted_and_restores_into_scratch_with_identical_data(): void
    {
        $this->assertRoundTrip();
    }

    public function test_a_database_configured_only_through_db_url_is_dumped_correctly(): void
    {
        $c = $this->originalConnection;
        $url = sprintf('postgresql://%s:%s@%s:%s/%s', rawurlencode((string) $c['username']), rawurlencode((string) $c['password']), $c['host'], $c['port'], $c['database']);

        // The separate variables now point nowhere: only the URL can reach the database.
        config(['database.connections.pgsql' => array_merge($c, ['url' => $url, 'host' => '203.0.113.1', 'port' => '1', 'database' => 'nonexistent'])]);
        DB::purge('pgsql');

        $this->assertRoundTrip();
    }

    public function test_pg_dump_failure_against_a_missing_binary_fails_the_run_without_uploading(): void
    {
        config(['backup.pg_dump_binary' => '/definitely/not/a/real/pg_dump']);

        $run = app(EncryptedDatabaseBackupService::class)->run();

        $this->assertSame(BackupRun::STATUS_FAILED, $run->status);
        $this->assertSame([], $this->backupDisk()->allFiles('db'));
    }

    public function test_the_manifest_row_counts_describe_the_backup_not_what_the_database_looks_like_later(): void
    {
        $this->createScratchDatabase();
        Tenant::factory()->count(3)->create();

        $service = app(EncryptedDatabaseBackupService::class);
        $run = $service->run();
        $this->assertSame(BackupRun::STATUS_SUCCESS, $run->status, (string) $run->error);

        Tenant::factory()->count(2)->create(); // rows added after the backup

        $stored = collect($this->backupDisk()->allFiles('db'))->first(fn ($p) => str_ends_with($p, '.dump.enc'));
        $report = $service->restoreToScratch(str_replace('.dump.enc', '', $stored), $this->readKeys());

        $this->assertTrue($report['ok'], 'the restored data matches the manifest taken at backup time: '.json_encode($report['mismatched']));
        $this->assertSame(3, (int) DB::connection('backup_scratch')->table('tenants')->count());
        $this->assertSame(5, Tenant::count(), 'the live database moved on, the backup did not');
    }
}
