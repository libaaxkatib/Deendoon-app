<?php

namespace App\Console\Commands;

use App\Models\DeletedAttachment;
use App\Services\AttachmentTrashService;
use App\Services\Backup\BackupException;
use Illuminate\Console\Command;

class AttachmentsRestoreDeleted extends Command
{
    protected $signature = 'attachments:restore-deleted
        {id : The recycle id from attachments:list-deleted}
        {--replace-file : Replace a file that now exists at the original location}';

    protected $description = 'Restore a deleted attachment (record and file) exactly as it was, for its original business.';

    public function handle(AttachmentTrashService $trash): int
    {
        $item = DeletedAttachment::find((string) $this->argument('id'));
        if ($item === null) {
            $this->components->error('No such item in the recycle bin (it may have expired or been restored).');

            return self::FAILURE;
        }

        try {
            $trash->restore($item, (bool) $this->option('replace-file'));
        } catch (BackupException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $this->components->info("Restored {$item->payload['original_filename']} ({$item->attachment_type}) for business {$item->tenant_id}.");

        return self::SUCCESS;
    }
}
