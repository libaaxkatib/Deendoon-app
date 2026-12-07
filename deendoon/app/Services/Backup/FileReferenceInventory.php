<?php

namespace App\Services\Backup;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Every file the DATABASE says should exist, read straight from the tables
 * that reference storage keys (`file_path` columns and `tenants.logo_path`).
 * This is the other half of "do the database and the files match": backup
 * and restore verification compare these references against what is actually
 * on a disk.
 *
 * Reads with the query builder, not the Eloquent models, on purpose: the
 * models' tenant scopes depend on the authenticated user, and this runs from
 * the console across every business.
 */
final class FileReferenceInventory
{
    /**
     * Tables with a `file_path` column. `professional_collection_request_documents`
     * has none (it renders existing records), so it is not listed.
     */
    public const TABLES = [
        'receipts',
        'demand_letters',
        'statements',
        'invoices',
        'customer_attachments',
        'debt_attachments',
        'collection_case_attachments',
        'professional_collection_request_attachments',
        'support_ticket_attachments',
    ];

    /**
     * @return array<string, array{table: string, id: string, tenant_id: string|null, size: int|null, original_filename: string|null, mime_type: string|null, reference: string|null}>
     */
    public function all(): array
    {
        $references = [];

        foreach (self::TABLES as $table) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            $columns = array_values(array_intersect(
                ['id', 'tenant_id', 'file_path', 'file_size', 'original_filename', 'mime_type', 'reference_number'],
                Schema::getColumnListing($table),
            ));

            foreach (DB::table($table)->select($columns)->whereNotNull('file_path')->get() as $row) {
                $references[(string) $row->file_path] = [
                    'table' => $table,
                    'id' => (string) $row->id,
                    'tenant_id' => isset($row->tenant_id) ? (string) $row->tenant_id : null,
                    'size' => isset($row->file_size) ? (int) $row->file_size : null,
                    'original_filename' => $row->original_filename ?? null,
                    'mime_type' => $row->mime_type ?? null,
                    'reference' => $row->reference_number ?? null,
                ];
            }
        }

        if (Schema::hasTable('tenants')) {
            foreach (DB::table('tenants')->whereNotNull('logo_path')->get(['id', 'logo_path']) as $tenant) {
                $references[(string) $tenant->logo_path] = [
                    'table' => 'tenants',
                    'id' => (string) $tenant->id,
                    'tenant_id' => (string) $tenant->id,
                    'size' => null,
                    'original_filename' => null,
                    'mime_type' => null,
                    'reference' => null,
                ];
            }
        }

        return $references;
    }

    /**
     * @return array<string, array{table: string, id: string, tenant_id: string|null, size: int|null, original_filename: string|null, mime_type: string|null, reference: string|null}>
     */
    public function forTenant(string $tenantId): array
    {
        return array_filter(
            $this->all(),
            fn (string $path) => self::tenantOf($path) === $tenantId,
            ARRAY_FILTER_USE_KEY,
        );
    }

    /**
     * The business a storage key belongs to: the second path segment of
     * `documents/{tenant}/…` and `branding/{tenant}/…`.
     */
    public static function tenantOf(string $key): ?string
    {
        $parts = explode('/', $key);

        return in_array($parts[0] ?? '', ['documents', 'branding'], true) && ($parts[1] ?? '') !== ''
            ? $parts[1]
            : null;
    }
}
