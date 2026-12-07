<?php

namespace App\Services\Backup;

use Illuminate\Support\Facades\DB;

/**
 * The EFFECTIVE settings of the application's PostgreSQL connection, for the
 * `pg_dump` / `pg_restore` processes.
 *
 * Why not read config('database.connections.pgsql.host') directly: with
 * DB_URL / DATABASE_URL set (the usual hosted-Postgres style) Laravel only
 * merges the URL's host, port, database, user and password into the
 * connection when it connects, so the raw config array still holds the
 * defaults (127.0.0.1, ...) and a dump would aim at the wrong server.
 * `DB::connection()->getConfig()` returns what Laravel really connects with,
 * URL included.
 */
final class DatabaseConnectionSettings
{
    /**
     * @return array{host: string, port: string, database: string, username: string, password: string, sslmode: string|null}
     *
     * @throws BackupException when the connection is not PostgreSQL
     */
    public static function resolve(?string $connection = null): array
    {
        $name = $connection ?? (string) config('database.default');
        $config = DB::connection($name)->getConfig();

        if (($config['driver'] ?? null) !== 'pgsql') {
            throw new BackupException("Database backup is only supported for the PostgreSQL driver; the active connection ('{$name}') is not PostgreSQL.");
        }

        return [
            'host' => (string) ($config['host'] ?? ''),
            'port' => (string) ($config['port'] ?? '5432'),
            'database' => (string) ($config['database'] ?? ''),
            'username' => (string) ($config['username'] ?? ''),
            'password' => (string) ($config['password'] ?? ''),
            'sslmode' => isset($config['sslmode']) && $config['sslmode'] !== '' ? (string) $config['sslmode'] : null,
        ];
    }

    /**
     * Environment for a client process: the password only ever travels here,
     * never on the command line (where `ps` would show it).
     *
     * @param  array<string, mixed>  $settings
     * @return array<string, string>
     */
    public static function processEnvironment(array $settings): array
    {
        $env = ['PGPASSWORD' => (string) ($settings['password'] ?? '')];

        if (! empty($settings['sslmode'])) {
            $env['PGSSLMODE'] = (string) $settings['sslmode'];
        }

        return $env;
    }

    /**
     * Makes tool output safe to store or log: the password itself and any
     * `scheme://user:password@` credentials are replaced.
     *
     * @param  array<string, mixed>  $settings
     */
    public static function redact(string $text, array $settings = [], int $limit = 400): string
    {
        $password = (string) ($settings['password'] ?? '');
        if ($password !== '') {
            $text = str_replace($password, '***', $text);
        }

        $text = (string) preg_replace('#([a-z][a-z0-9+.\-]*://)[^/\s@]*@#i', '$1***@', $text);

        return mb_substr(trim($text), 0, $limit);
    }
}
