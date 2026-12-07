<?php

namespace App\Console\Commands;

use App\Models\BackupRun;
use App\Services\Backup\BackupAlerts;
use App\Services\Backup\BackupException;
use App\Services\Backup\FileBackupService;
use Illuminate\Console\Command;

class BackupFiles extends Command
{
    protected $signature = 'backup:files
        {--dry-run : Show what would be copied without writing anything}
        {--accept-deletions : Accept a mass deletion the deletion guard is holding back (only after investigating it)}
        {--if-overdue : Run only if no file backup has succeeded recently (used by the hourly catch-up)}';

    protected $description = 'Back up every customer file (documents, attachments, logos), encrypted, to the separate backup bucket.';

    public function handle(FileBackupService $backups, BackupAlerts $alerts): int
    {
        if ($this->option('dry-run')) {
            try {
                $plan = $backups->plan();
            } catch (BackupException $e) {
                $this->components->error($e->getMessage());

                return self::FAILURE;
            }

            $this->line("Source files: {$plan['source_files']} | already backed up: {$plan['backed_up_keys']}");
            $this->line('Would copy: '.count($plan['to_copy']).' | would mark deleted: '.count($plan['to_tombstone']));
            if ($plan['deletion_guard_would_trip']) {
                $this->components->warn('The DELETION GUARD would hold back those deletions: the source is missing most of what was backed up. Investigate first; accept with --accept-deletions only if the deletion is real.');
            }
            foreach (array_slice($plan['to_copy'], 0, 20) as $key) {
                $this->line("  + {$key}");
            }

            return self::SUCCESS;
        }

        if ($this->option('if-overdue') && ! $this->isOverdue()) {
            $this->line('A file backup succeeded recently (or one is running); nothing to catch up.');

            return self::SUCCESS;
        }

        $run = $backups->run((bool) $this->option('accept-deletions'));
        $alerts->report('files', $run);

        if ($run->status !== BackupRun::STATUS_SUCCESS) {
            $this->components->error('File backup FAILED: '.$run->error);

            return self::FAILURE;
        }

        $s = $run->summary;
        $this->components->info("File backup OK: {$s['copied']} copied, {$s['unchanged']} unchanged, {$s['tombstoned']} marked deleted, {$s['revived']} revived.");
        foreach ((array) ($s['warnings'] ?? []) as $warning) {
            $this->components->warn($warning);
        }

        // A tripped guard is an operator-attention condition, not a clean pass.
        return ($s['deletion_guard_tripped'] ?? false) ? self::FAILURE : self::SUCCESS;
    }

    private function isOverdue(): bool
    {
        $hours = max(1, (int) config('backup.catchup_after_hours'));

        $recentSuccess = BackupRun::where('type', BackupRun::TYPE_FILES)
            ->where('status', BackupRun::STATUS_SUCCESS)
            ->where('started_at', '>=', now()->subHours($hours))
            ->exists();

        $running = BackupRun::where('type', BackupRun::TYPE_FILES)
            ->where('status', BackupRun::STATUS_RUNNING)
            ->where('started_at', '>=', now()->subHours(2))
            ->exists();

        return ! $recentSuccess && ! $running;
    }
}
