<?php

namespace App\Console\Commands;

use App\Models\BackupRun;
use App\Services\Backup\FileBackupService;
use Illuminate\Console\Command;

class BackupPrune extends Command
{
    protected $signature = 'backup:prune';

    protected $description = 'Apply the backup retention policy (default 30 days) to file copies, manifests and database backups.';

    public function handle(FileBackupService $backups): int
    {
        $run = $backups->prune();

        if ($run->status === BackupRun::STATUS_SUCCESS) {
            $s = $run->summary;
            $this->components->info("Retention applied: removed {$s['versions']} old file copies, {$s['tombstones']} markers, {$s['manifests']} manifests, {$s['database_backups']} database backups.");

            return self::SUCCESS;
        }

        $this->components->error('Retention FAILED: '.$run->error);

        return self::FAILURE;
    }
}
