<?php

namespace App\Listeners;

use App\Models\ScheduledTaskRun;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskSkipped;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Turns the scheduler's own events into `scheduled_task_runs` rows, so "did
 * the nightly jobs run, and did they succeed?" can be answered from the
 * database (scheduler:status, the Web Panel) instead of from container logs.
 *
 * Recording must never break the job it observes: any failure to write a row
 * is logged and swallowed. The heartbeat task is not recorded (it ticks every
 * minute and has its own cache key).
 *
 * Registered by Laravel's listener auto-discovery (the type-hinted `handle()`
 * below, in app/Listeners). Do NOT also register it with Event::listen():
 * that records every run twice (a test guards this).
 */
class RecordScheduledTaskRun
{
    /** @var array<int, string> run ids of tasks currently running in this process, by task object id */
    private static array $running = [];

    public function handle(ScheduledTaskStarting|ScheduledTaskFinished|ScheduledTaskFailed|ScheduledTaskSkipped $event): void
    {
        $name = self::taskName($event->task->command, $event->task->description);
        if (str_starts_with($name, 'scheduler-heartbeat')) {
            return;
        }

        try {
            match (true) {
                $event instanceof ScheduledTaskStarting => $this->started($event, $name),
                $event instanceof ScheduledTaskFinished => $this->finished($event, $name),
                $event instanceof ScheduledTaskFailed => $this->failed($event, $name),
                default => $this->skipped($name),
            };
        } catch (Throwable $e) {
            Log::warning('Could not record a scheduled task run.', ['task' => $name, 'error' => $e->getMessage()]);
        }
    }

    /** A readable task name: the artisan command, or the closure's name. */
    public static function taskName(?string $command, ?string $description): string
    {
        if ($command !== null && preg_match("/artisan['\"]?\\s+([^'\"]+)/", $command, $m) === 1) {
            return trim($m[1]);
        }

        return $description ?: ($command ?: 'unknown');
    }

    private function started(ScheduledTaskStarting $event, string $name): void
    {
        $run = ScheduledTaskRun::create([
            'task' => $name,
            'status' => ScheduledTaskRun::STATUS_RUNNING,
            'started_at' => now(),
        ]);

        self::$running[spl_object_id($event->task)] = $run->id;
    }

    private function finished(ScheduledTaskFinished $event, string $name): void
    {
        $exitCode = $event->task->exitCode;
        $failed = $exitCode !== null && $exitCode !== 0;

        $this->close($event->task, $name, [
            'status' => $failed ? ScheduledTaskRun::STATUS_FAILED : ScheduledTaskRun::STATUS_SUCCESS,
            'finished_at' => now(),
            'runtime_ms' => (int) round(($event->runtime ?? 0) * 1000),
            'exit_code' => $exitCode,
            'error' => $failed ? "Exited with code {$exitCode}." : null,
        ]);

        if ($failed) {
            Log::error('Scheduled task failed.', ['task' => $name, 'exit_code' => $exitCode]);
        }
    }

    private function failed(ScheduledTaskFailed $event, string $name): void
    {
        $this->close($event->task, $name, [
            'status' => ScheduledTaskRun::STATUS_FAILED,
            'finished_at' => now(),
            'exit_code' => $event->task->exitCode,
            'error' => mb_substr($event->exception->getMessage(), 0, 1000),
        ]);

        Log::error('Scheduled task failed.', ['task' => $name, 'exception' => $event->exception->getMessage()]);
    }

    private function skipped(string $name): void
    {
        ScheduledTaskRun::create([
            'task' => $name,
            'status' => ScheduledTaskRun::STATUS_SKIPPED,
            'started_at' => now(),
            'finished_at' => now(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function close(object $task, string $name, array $attributes): void
    {
        $id = self::$running[spl_object_id($task)] ?? null;
        $run = $id !== null
            ? ScheduledTaskRun::find($id)
            : ScheduledTaskRun::where('task', $name)->where('status', ScheduledTaskRun::STATUS_RUNNING)->latest('started_at')->first();

        if ($run === null) {
            $run = ScheduledTaskRun::create(['task' => $name, 'started_at' => now()] + $attributes);
        } else {
            $run->update($attributes);
        }

        unset(self::$running[spl_object_id($task)]);
    }
}
