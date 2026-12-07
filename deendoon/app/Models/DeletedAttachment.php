<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * A deleted attachment waiting out its recovery period: the full original
 * database row (`payload`) plus where its file was moved to (`trash_path`).
 * Restoring puts both back exactly; purging (after `purge_after`) removes the
 * file and this row. `tenant_id` is deliberately not mass-assignable (same
 * rule as every tenant-owned model) — set it explicitly.
 */
#[Fillable([
    'attachment_type', 'source_table', 'original_id', 'payload', 'original_path', 'trash_path',
    'file_size', 'deleted_by_user_id', 'deleted_at', 'purge_after', 'restored_at',
])]
class DeletedAttachment extends Model
{
    use HasUlids;

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'file_size' => 'integer',
            'deleted_at' => 'datetime',
            'purge_after' => 'datetime',
            'restored_at' => 'datetime',
        ];
    }
}
