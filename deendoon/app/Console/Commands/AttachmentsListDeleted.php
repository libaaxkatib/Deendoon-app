<?php

namespace App\Console\Commands;

use App\Models\DeletedAttachment;
use Illuminate\Console\Command;

class AttachmentsListDeleted extends Command
{
    protected $signature = 'attachments:list-deleted {--tenant= : Limit to one business} {--all : Include already restored items}';

    protected $description = 'List deleted attachments still inside their recovery period (default 30 days).';

    public function handle(): int
    {
        $items = DeletedAttachment::query()
            ->when($this->option('tenant'), fn ($q, $tenant) => $q->where('tenant_id', $tenant))
            ->when(! $this->option('all'), fn ($q) => $q->whereNull('restored_at'))
            ->orderByDesc('deleted_at')
            ->get();

        if ($items->isEmpty()) {
            $this->components->info('No deleted attachments are waiting in the recycle bin.');

            return self::SUCCESS;
        }

        $this->table(
            ['Recycle id', 'Business', 'Type', 'Filename', 'Size', 'Deleted', 'Recoverable until', 'File kept'],
            $items->map(fn (DeletedAttachment $i) => [
                $i->id,
                $i->tenant_id,
                $i->attachment_type,
                $i->payload['original_filename'] ?? '—',
                $i->file_size ?? '—',
                $i->deleted_at->toDateTimeString(),
                $i->restored_at ? 'restored '.$i->restored_at->toDateString() : $i->purge_after->toDateString(),
                $i->trash_path ? 'yes' : 'no (file was already lost)',
            ])->all(),
        );

        return self::SUCCESS;
    }
}
