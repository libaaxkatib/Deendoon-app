<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The application-level recycle bin for deleted customer/debt/case/support
 * attachments (docs/Backup_and_Restore.md). Deleting an attachment no longer
 * destroys it at once: its database row is saved here in full and its file is
 * moved to `trash/{tenant}/{id}/…`, both kept for the retention period
 * (default 30 days) so the exact record — original id, owner, filename, type,
 * description, uploader, date — can be put back.
 *
 * Not tenant-scoped on purpose: it is only read by operator commands, never
 * exposed through an API.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('deleted_attachments', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('tenant_id', 26);
            $table->string('attachment_type', 40);
            $table->string('source_table', 60);
            $table->char('original_id', 26);
            $table->text('payload');
            $table->string('original_path', 500);
            $table->string('trash_path', 500)->nullable();
            $table->unsignedBigInteger('file_size')->nullable();
            $table->char('deleted_by_user_id', 26)->nullable();
            $table->timestampTz('deleted_at');
            $table->timestampTz('purge_after');
            $table->timestampTz('restored_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->index('tenant_id');
            $table->index('purge_after');
            $table->index(['source_table', 'original_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('deleted_attachments');
    }
};
