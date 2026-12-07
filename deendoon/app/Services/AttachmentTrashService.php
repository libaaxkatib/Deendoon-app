<?php

namespace App\Services;

use App\Models\BackupRun;
use App\Models\DeletedAttachment;
use App\Models\User;
use App\Services\Backup\BackupException;
use App\Services\Backup\FileReferenceInventory;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/**
 * The 30-day recycle bin for deleted customer, debt, case and support-ticket
 * attachments.
 *
 * Deleting no longer destroys anything immediately: the attachment's database
 * row is saved in full in `deleted_attachments` and its file is COPIED to
 * `trash/{tenant}/{id}/{name}` before the original is removed. Both are kept
 * for the retention period (config backup.trash.retention_days, default 30),
 * after which {@see purgeExpired()} removes them for good. Restoring puts the
 * file back under its original key and re-inserts the original row — same id,
 * same business, same filename, type, description, uploader and date — so the
 * app sees exactly what it had before the deletion.
 *
 * Quota and listings are unaffected: the attachment row is gone, so the file
 * stops counting toward the business's storage and disappears from the app,
 * exactly as a delete always did.
 *
 * This is the first of two recovery layers. The second is the separate backup
 * bucket (see FileBackupService), which also keeps a deleted file's copy for
 * 30 days — so a file is recoverable even if this recycle bin is bypassed.
 */
class AttachmentTrashService
{
    /** Tables whose rows may be moved to / restored from the recycle bin. */
    private const ELIGIBLE_TABLES = [
        'customer_attachments',
        'debt_attachments',
        'collection_case_attachments',
        'support_ticket_attachments',
    ];

    /**
     * Moves an attachment to the recycle bin and deletes it.
     *
     * @param  Closure|null  $inTransaction  extra work (e.g. the audit-log entry)
     *                                       that must commit or roll back together with the deletion
     */
    public function trash(Model $attachment, string $attachmentType, ?User $actor = null, ?Closure $inTransaction = null): ?DeletedAttachment
    {
        $table = $attachment->getTable();
        if (! in_array($table, self::ELIGIBLE_TABLES, true)) {
            throw new BackupException("Attachments in [{$table}] are not eligible for the recycle bin.");
        }

        // Deploy-order safety: if this code is live before the recycle-bin
        // migration has run, deleting an attachment must still work exactly as
        // it always did (same rules, same ownership checks upstream, same audit
        // entry) instead of failing on a missing table. The recycle bin simply
        // is not available until the migration is applied.
        if (! Schema::hasTable('deleted_attachments')) {
            return $this->deleteWithoutRecycleBin($attachment, $inTransaction);
        }

        $row = (array) DB::table($table)->where('id', $attachment->getKey())->first();
        $originalPath = (string) $row['file_path'];
        $tenantId = $row['tenant_id'] ?? FileReferenceInventory::tenantOf($originalPath);
        if ($tenantId === null) {
            throw new BackupException('Could not determine which business this attachment belongs to.');
        }

        $id = (string) Str::ulid();
        $trashPath = $this->trashPrefix()."/{$tenantId}/{$id}/".basename($originalPath);
        $hasFile = AppFiles::exists($originalPath);

        // The copy is made FIRST and lives outside the database transaction:
        // if it fails the attachment is not deleted at all.
        if ($hasFile) {
            AppFiles::copy($originalPath, $trashPath);
        }

        try {
            $item = DB::transaction(function () use ($attachment, $attachmentType, $actor, $inTransaction, $table, $row, $tenantId, $id, $originalPath, $trashPath, $hasFile) {
                $item = new DeletedAttachment([
                    'attachment_type' => $attachmentType,
                    'source_table' => $table,
                    'original_id' => (string) $attachment->getKey(),
                    'payload' => $row,
                    'original_path' => $originalPath,
                    'trash_path' => $hasFile ? $trashPath : null,
                    'file_size' => isset($row['file_size']) ? (int) $row['file_size'] : null,
                    'deleted_by_user_id' => $actor?->id === null ? null : (string) $actor->id,
                    'deleted_at' => CarbonImmutable::now(),
                    'purge_after' => CarbonImmutable::now()->addDays((int) config('backup.trash.retention_days')),
                ]);
                $item->id = $id;
                $item->tenant_id = $tenantId;
                $item->save();

                if ($inTransaction !== null) {
                    $inTransaction();
                }

                $attachment->delete();

                return $item;
            });
        } catch (Throwable $e) {
            if ($hasFile) {
                AppFiles::delete($trashPath);
            }

            throw $e;
        }

        // Committed: the original object can go (best effort, as before).
        if ($hasFile) {
            AppFiles::delete($originalPath);
        }

        return $item;
    }

    /**
     * The behavior from before the recycle bin existed: the row (and the audit
     * entry) in one transaction, then the file, best effort.
     */
    private function deleteWithoutRecycleBin(Model $attachment, ?Closure $inTransaction): null
    {
        $path = (string) $attachment->getAttribute('file_path');

        DB::transaction(function () use ($attachment, $inTransaction) {
            if ($inTransaction !== null) {
                $inTransaction();
            }

            $attachment->delete();
        });

        AppFiles::delete($path);

        return null;
    }

    /**
     * Puts a deleted attachment back, exactly as it was.
     *
     * @throws BackupException when it cannot be restored safely
     */
    public function restore(DeletedAttachment $item, bool $replaceExistingFile = false): DeletedAttachment
    {
        if ($item->restored_at !== null) {
            throw new BackupException('This attachment has already been restored.');
        }
        if (! in_array($item->source_table, self::ELIGIBLE_TABLES, true)) {
            throw new BackupException("Attachments in [{$item->source_table}] are not eligible for restore.");
        }
        if (DB::table($item->source_table)->where('id', $item->original_id)->exists()) {
            throw new BackupException('A record with this id already exists; nothing was restored.');
        }

        $hasFile = $item->trash_path !== null;
        $copiedBack = false;

        if ($hasFile) {
            if (! AppFiles::exists($item->trash_path)) {
                throw new BackupException('The recycled file is no longer in the recycle bin (expired or removed).');
            }
            if (! $replaceExistingFile && AppFiles::exists($item->original_path)) {
                throw new BackupException('A file already exists at the original location; not overwritten (use the replace option deliberately).');
            }

            AppFiles::copy($item->trash_path, $item->original_path);
            $copiedBack = true;
        }

        try {
            DB::transaction(function () use ($item) {
                try {
                    DB::table($item->source_table)->insert($item->payload);
                } catch (Throwable $e) {
                    throw new BackupException('The record could not be re-created (its customer/debt/case/ticket may no longer exist): '.class_basename($e));
                }

                $item->forceFill(['restored_at' => CarbonImmutable::now()])->save();
            });
        } catch (Throwable $e) {
            if ($copiedBack) {
                AppFiles::delete($item->original_path);
            }

            throw $e;
        }

        if ($hasFile) {
            AppFiles::delete($item->trash_path);
        }

        return $item->refresh();
    }

    /**
     * Removes what is past its recovery period: expired recycled files and
     * their rows, and bookkeeping rows of attachments restored long ago.
     */
    public function purgeExpired(?CarbonInterface $now = null): BackupRun
    {
        $run = BackupRun::begin(BackupRun::TYPE_TRASH);

        try {
            $now = CarbonImmutable::instance($now ?? now());
            $purged = 0;
            $failed = 0;

            DeletedAttachment::query()
                ->whereNull('restored_at')
                ->where('purge_after', '<=', $now)
                ->get()
                ->each(function (DeletedAttachment $item) use (&$purged, &$failed) {
                    try {
                        if ($item->trash_path !== null) {
                            AppFiles::disk()->delete($item->trash_path);
                        }
                        $item->delete();
                        $purged++;
                    } catch (Throwable $e) {
                        $failed++;
                        report($e);
                    }
                });

            $bookkeeping = DeletedAttachment::query()
                ->whereNotNull('restored_at')
                ->where('restored_at', '<=', $now->subDays((int) config('backup.trash.retention_days')))
                ->delete();

            $summary = ['purged' => $purged, 'failed' => $failed, 'restored_rows_removed' => $bookkeeping];

            return $failed === 0
                ? $run->succeed($summary)
                : $run->fail("{$failed} recycled attachment(s) could not be removed", $summary);
        } catch (Throwable $e) {
            return $run->fail(class_basename($e).': '.mb_substr($e->getMessage(), 0, 300));
        }
    }

    private function trashPrefix(): string
    {
        return trim((string) config('backup.trash.prefix'), '/');
    }
}
