<?php

namespace App\Services\Backup;

use App\Models\BackupRun;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Makes a backup outcome visible beyond the database: an error-level log
 * entry for anything that needs attention, and an optional external heartbeat
 * (BACKUP_HEARTBEAT_URL_FILES / _DATABASE, e.g. a Healthchecks.io check).
 *
 * The monitor, not this application, then raises the alarm, including when
 * the scheduler or the whole server stops and nothing runs to report. A
 * success pings the URL; a failure or a guard warning pings `{url}/fail`.
 * The URL is a secret: it is never logged, only its host on a delivery
 * problem, and delivery problems never affect the backup itself.
 */
final class BackupAlerts
{
    public function report(string $job, BackupRun $run): void
    {
        $warnings = (array) ($run->summary['warnings'] ?? []);
        $ok = $run->status === BackupRun::STATUS_SUCCESS && $warnings === [];

        if (! $ok) {
            Log::error('A backup run needs attention.', [
                'job' => $job,
                'status' => $run->status,
                'error' => mb_substr((string) $run->error, 0, 300),
                'warnings' => count($warnings),
            ]);
        }

        $url = trim((string) config("backup.heartbeat.{$job}"));
        if ($url === '') {
            return;
        }

        $message = $ok
            ? "{$job} backup ok"
            : mb_substr($job.' backup: '.($run->error ?: implode(' ', $warnings)), 0, 500);

        try {
            Http::timeout(5)
                ->withBody($message, 'text/plain')
                ->post($ok ? $url : rtrim($url, '/').'/fail');
        } catch (Throwable) {
            Log::warning('The backup heartbeat could not be delivered.', ['job' => $job, 'host' => parse_url($url, PHP_URL_HOST)]);
        }
    }
}
