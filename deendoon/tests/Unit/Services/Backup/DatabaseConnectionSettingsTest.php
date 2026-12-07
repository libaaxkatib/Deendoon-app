<?php

namespace Tests\Unit\Services\Backup;

use App\Services\Admin\DatabaseBackupService;
use App\Services\Backup\BackupException;
use App\Services\Backup\DatabaseConnectionSettings;
use App\Services\Backup\EncryptedDatabaseBackupService;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

/**
 * B2: pg_dump must aim at the database the application really uses, whether
 * that is configured with separate DB_* variables or with a single DB_URL /
 * DATABASE_URL (the usual hosted-PostgreSQL style). No database is touched:
 * the connection settings are only resolved, never opened.
 */
class DatabaseConnectionSettingsTest extends TestCase
{
    private const URL = 'postgresql://urluser:p%40ss%2Fword@db.railway.internal:5433/railway?sslmode=require';

    private function usePostgres(array $overrides): void
    {
        config([
            'database.default' => 'pgsql',
            'database.connections.pgsql' => $overrides + [
                'driver' => 'pgsql', 'url' => null,
                'host' => '127.0.0.1', 'port' => '5432', 'database' => 'laravel',
                'username' => 'root', 'password' => '', 'charset' => 'utf8',
                'prefix' => '', 'search_path' => 'public', 'sslmode' => 'prefer',
            ],
        ]);
        DB::purge('pgsql');
    }

    protected function tearDown(): void
    {
        DB::purge('pgsql');
        parent::tearDown();
    }

    public function test_individual_db_variables_are_used(): void
    {
        $this->usePostgres(['host' => 'db.example.com', 'port' => '6543', 'database' => 'deendoon', 'username' => 'app', 'password' => 'pw']);

        $this->assertSame([
            'host' => 'db.example.com', 'port' => '6543', 'database' => 'deendoon',
            'username' => 'app', 'password' => 'pw', 'sslmode' => 'prefer',
        ], DatabaseConnectionSettings::resolve());
    }

    public function test_a_db_url_is_honoured_even_though_the_raw_config_array_still_holds_the_defaults(): void
    {
        $this->usePostgres(['url' => self::URL]);

        // This is the trap: the raw config knows nothing of the URL...
        $this->assertSame('127.0.0.1', config('database.connections.pgsql.host'));
        $this->assertSame('laravel', config('database.connections.pgsql.database'));

        // ...but the settings used for pg_dump are what Laravel really connects with.
        $settings = DatabaseConnectionSettings::resolve();
        $this->assertSame('db.railway.internal', $settings['host']);
        $this->assertSame('5433', $settings['port']);
        $this->assertSame('railway', $settings['database']);
        $this->assertSame('urluser', $settings['username']);
        $this->assertSame('p@ss/word', $settings['password'], 'URL-encoded characters are decoded');
        $this->assertSame('require', $settings['sslmode']);
    }

    public function test_the_postgres_scheme_alias_works_too(): void
    {
        $this->usePostgres(['url' => 'postgres://u:p@h.internal:5432/db']);

        $settings = DatabaseConnectionSettings::resolve();

        $this->assertSame('h.internal', $settings['host']);
        $this->assertSame('db', $settings['database']);
    }

    public function test_a_non_postgresql_connection_is_refused(): void
    {
        if (config('database.connections.'.config('database.default').'.driver') === 'pgsql') {
            $this->markTestSkipped('The premise (a non-PostgreSQL default connection) does not hold when the suite runs against PostgreSQL.');
        }

        $this->expectException(BackupException::class);
        $this->expectExceptionMessage('only supported for the PostgreSQL driver');

        DatabaseConnectionSettings::resolve(); // the suite's own connection is SQLite
    }

    public function test_the_password_travels_in_the_environment_only(): void
    {
        $env = DatabaseConnectionSettings::processEnvironment(['password' => 'pw', 'sslmode' => 'require']);
        $this->assertSame(['PGPASSWORD' => 'pw', 'PGSSLMODE' => 'require'], $env);

        $this->assertSame(['PGPASSWORD' => 'pw'], DatabaseConnectionSettings::processEnvironment(['password' => 'pw', 'sslmode' => null]));
    }

    public function test_redaction_removes_the_password_and_url_credentials_from_tool_output(): void
    {
        $text = 'connection to "postgresql://urluser:p@ss/word@db:5433/railway" failed: password "p@ss/word" rejected for user urluser';

        $clean = DatabaseConnectionSettings::redact($text, ['password' => 'p@ss/word']);

        $this->assertStringNotContainsString('p@ss/word', $clean);
        $this->assertStringNotContainsString('urluser:', $clean);
        $this->assertStringContainsString('rejected', $clean, 'the useful reason survives');
        $this->assertLessThanOrEqual(400, strlen(DatabaseConnectionSettings::redact(str_repeat('x', 5000))));
    }

    // --- the commands that actually run pg_dump ---

    public function test_the_encrypted_backup_service_reads_the_url_settings(): void
    {
        $this->usePostgres(['url' => self::URL]);

        $service = new class extends EncryptedDatabaseBackupService
        {
            public function connection(): array
            {
                return $this->primaryConnection();
            }
        };

        $this->assertSame('db.railway.internal', $service->connection()['host']);
        $this->assertSame('railway', $service->connection()['database']);
    }

    public function test_the_admin_dump_service_runs_pg_dump_against_the_db_url_database_without_exposing_the_password(): void
    {
        $this->usePostgres(['url' => self::URL]);
        Process::fake(function (PendingProcess $process) {
            foreach ((array) $process->command as $argument) {
                if (str_starts_with((string) $argument, '--file=')) {
                    file_put_contents(substr($argument, 7), "-- fake\n");
                }
            }

            return Process::result();
        });

        $result = (new DatabaseBackupService)->createDump();
        @unlink($result['path']);

        Process::assertRan(function (PendingProcess $process) {
            $command = (array) $process->command;
            $joined = implode(' ', $command);

            return in_array('--host=db.railway.internal', $command, true)
                && in_array('--port=5433', $command, true)
                && in_array('--username=urluser', $command, true)
                && end($command) === 'railway'
                && ! str_contains($joined, 'p@ss')
                && ! str_contains($joined, 'p%40ss')
                && $process->environment['PGPASSWORD'] === 'p@ss/word'
                && $process->environment['PGSSLMODE'] === 'require';
        });
    }

    public function test_the_admin_dump_service_with_separate_variables_still_works_as_before(): void
    {
        $this->usePostgres(['host' => 'plain.example.com', 'port' => '5432', 'database' => 'deendoon', 'username' => 'app', 'password' => 'pw']);
        Process::fake(function (PendingProcess $process) {
            foreach ((array) $process->command as $argument) {
                if (str_starts_with((string) $argument, '--file=')) {
                    file_put_contents(substr($argument, 7), "-- fake\n");
                }
            }

            return Process::result();
        });

        $result = (new DatabaseBackupService)->createDump();
        @unlink($result['path']);

        Process::assertRan(fn (PendingProcess $process) => in_array('--host=plain.example.com', (array) $process->command, true)
            && end($process->command) === 'deendoon');
    }
}
