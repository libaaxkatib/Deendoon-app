<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Makes the Laravel scheduler observable: one row per execution of a
 * scheduled task (started, finished, failed or skipped because another run
 * was still going), so "did the nightly jobs run?" has an answer that does
 * not depend on reading container logs. Operational metadata only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('scheduled_task_runs', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->string('task', 255);
            $table->string('status', 20)->default('running');
            $table->timestampTz('started_at');
            $table->timestampTz('finished_at')->nullable();
            $table->unsignedInteger('runtime_ms')->nullable();
            $table->integer('exit_code')->nullable();
            $table->text('error')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->index(['task', 'started_at']);
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('scheduled_task_runs');
    }
};
