<?php

namespace App\Console\Commands;

use App\Models\BackupRun;
use App\Services\Backup\BackupAlerts;
use App\Services\Backup\EncryptedDatabaseBackupService;
use Illuminate\Console\Command;

class BackupDatabase extends Command
{
    protected $signature = 'backup:database
        {--if-overdue : Run only if no database backup has succeeded recently (used by the hourly catch-up)}';

    protected $description = 'Take an encrypted PostgreSQL backup and store it in the separate backup bucket.';

    public function handle(EncryptedDatabaseBackupService $backups, BackupAlerts $alerts): int
    {
        if ($this->option('if-overdue') && ! $this->isOverdue()) {
            $this->line('A database backup succeeded recently (or one is running); nothing to catch up.');

            return self::SUCCESS;
        }

        $run = $backups->run();
        $alerts->report('database', $run);

        if ($run->status === BackupRun::STATUS_SUCCESS) {
            $s = $run->summary;
            $this->components->info("Database backup OK: {$s['path']} ({$s['encrypted_size']} bytes, {$s['tables']} tables, {$s['rows']} rows).");

            return self::SUCCESS;
        }

        $this->components->error('Database backup FAILED: '.$run->error);

        return self::FAILURE;
    }

    private function isOverdue(): bool
    {
        $hours = max(1, (int) config('backup.catchup_after_hours'));

        $recentSuccess = BackupRun::where('type', BackupRun::TYPE_DATABASE)
            ->where('status', BackupRun::STATUS_SUCCESS)
            ->where('started_at', '>=', now()->subHours($hours))
            ->exists();

        $running = BackupRun::where('type', BackupRun::TYPE_DATABASE)
            ->where('status', BackupRun::STATUS_RUNNING)
            ->where('started_at', '>=', now()->subHours(2))
            ->exists();

        return ! $recentSuccess && ! $running;
    }
}
