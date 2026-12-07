<?php

namespace App\Console\Commands;

use App\Models\BackupRun;
use App\Services\AttachmentTrashService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

class AttachmentsPurgeTrash extends Command
{
    protected $signature = 'attachments:purge-trash';

    protected $description = 'Permanently remove deleted attachments whose recovery period (default 30 days) has expired.';

    public function handle(AttachmentTrashService $trash): int
    {
        // Deploy-order safety: before the recycle-bin migration there is nothing to purge,
        // and that must not make the nightly scheduled job fail.
        if (! Schema::hasTable('deleted_attachments') || ! Schema::hasTable('backup_runs')) {
            $this->components->info('The recycle bin is not installed yet (the migration has not run); nothing to purge.');

            return self::SUCCESS;
        }

        $run = $trash->purgeExpired();

        if ($run->status === BackupRun::STATUS_SUCCESS) {
            $this->components->info("Recycle bin: removed {$run->summary['purged']} expired attachment(s).");

            return self::SUCCESS;
        }

        $this->components->error('Recycle bin purge FAILED: '.$run->error);

        return self::FAILURE;
    }
}
