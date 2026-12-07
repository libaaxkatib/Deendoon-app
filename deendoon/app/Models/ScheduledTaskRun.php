<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * One execution of a scheduled task (see the migration). Written by
 * App\Listeners\RecordScheduledTaskRun from the scheduler's own events.
 */
#[Fillable(['task', 'status', 'started_at', 'finished_at', 'runtime_ms', 'exit_code', 'error'])]
class ScheduledTaskRun extends Model
{
    use HasUlids;

    public const STATUS_RUNNING = 'running';

    public const STATUS_SUCCESS = 'success';

    public const STATUS_FAILED = 'failed';

    /** Not run because the previous execution was still in progress (or another server holds it). */
    public const STATUS_SKIPPED = 'skipped';

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'runtime_ms' => 'integer',
            'exit_code' => 'integer',
        ];
    }
}
