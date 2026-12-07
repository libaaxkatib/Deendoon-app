<?php

namespace App\Console\Commands;

use App\Models\BackupRun;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

class BackupStatus extends Command
{
    protected $signature = 'backup:status';

    protected $description = 'Show the latest backup runs. Exits non-zero if a backup failed, needs attention, never ran, or is stale (usable as a health check).';

    public function handle(): int
    {
        if (! Schema::hasTable('backup_runs')) {
            $this->components->error('The backup tables are not installed yet: run `php artisan migrate --force` first.');

            return self::FAILURE;
        }

        $staleAfter = (int) config('backup.stale_after_hours');
        $problems = 0;
        $rows = [];

        foreach ([BackupRun::TYPE_FILES, BackupRun::TYPE_DATABASE, BackupRun::TYPE_PRUNE, BackupRun::TYPE_TRASH] as $type) {
            $latest = BackupRun::where('type', $type)->latest('started_at')->first();
            $lastGood = BackupRun::where('type', $type)->where('status', BackupRun::STATUS_SUCCESS)->latest('started_at')->first();
            $critical = in_array($type, [BackupRun::TYPE_FILES, BackupRun::TYPE_DATABASE], true);
            $warnings = (array) ($latest?->summary['warnings'] ?? []);

            $verdict = 'ok';
            if ($latest === null) {
                $verdict = $critical ? 'NEVER RAN' : 'never ran';
            } elseif ($latest->status === BackupRun::STATUS_FAILED) {
                $verdict = 'FAILED';
            } elseif ($critical && ($lastGood === null || $lastGood->started_at->lt(now()->subHours($staleAfter)))) {
                $verdict = 'STALE';
            } elseif ($warnings !== []) {
                // The run itself worked, but something needs a human (e.g. the mass-deletion guard).
                $verdict = 'WARNING';
            }

            if ($critical && $verdict !== 'ok') {
                $problems++;
            } elseif (in_array($verdict, ['FAILED', 'WARNING'], true)) {
                $problems++;
            }

            $rows[] = [
                $type,
                $verdict,
                $latest?->started_at?->toDateTimeString() ?? '-',
                $lastGood?->started_at?->toDateTimeString() ?? '-',
                $latest?->status === BackupRun::STATUS_FAILED ? mb_substr((string) $latest->error, 0, 80) : mb_substr((string) ($warnings[0] ?? ''), 0, 80),
            ];
        }

        $this->table(['Job', 'Status', 'Last run (UTC)', 'Last success (UTC)', 'Error / warning'], $rows);

        if ($problems > 0) {
            $this->components->error("{$problems} backup problem(s) need attention.");

            return self::FAILURE;
        }

        $this->components->info('Backups are healthy.');

        return self::SUCCESS;
    }
}
