<?php

namespace App\Console\Commands;

use App\Console\ApplicationSchedule;
use App\Models\ScheduledTaskRun;
use App\Support\SharedCache;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

class SchedulerStatus extends Command
{
    protected $signature = 'scheduler:status {--max-heartbeat-age=5 : Minutes after which the scheduler is considered not running}';

    protected $description = 'Is the scheduler running, and did the latest run of each task succeed? Exits non-zero if not (usable as a health check).';

    public function handle(): int
    {
        $problems = 0;

        if (! SharedCache::isShared()) {
            $message = 'The cache store ['.SharedCache::store().'] is not shared between processes. The scheduler\'s heartbeat and its one-server locks only work across the web and scheduler services with CACHE_STORE=database or redis.';

            // Fine on a developer machine; a real problem in production.
            if (app()->isProduction()) {
                $this->components->error($message);
                $problems++;
            } else {
                $this->components->warn($message);
            }
        }

        // Backup-only rollout (CORE_SCHEDULER_ENABLED=false): there is deliberately no
        // core scheduler, so the heartbeat that must be alive is the backup one.
        $coreEnabled = ApplicationSchedule::coreEnabled();
        $expectedKey = ApplicationSchedule::expectedHeartbeatKey();
        $who = $coreEnabled ? 'scheduler' : 'backup scheduler';

        $heartbeat = Cache::get($expectedKey);
        $age = $heartbeat === null ? null : CarbonImmutable::parse($heartbeat)->diffInMinutes(now(), true);

        if ($age === null) {
            $this->components->error("No {$who} heartbeat has been recorded recently: nothing is running `php artisan schedule:work`".($coreEnabled ? '.' : ' on the backup service.'));
            $problems++;
        } elseif ($age > (int) $this->option('max-heartbeat-age')) {
            $this->components->error(sprintf('The %s has been silent for %d minute(s) (last heartbeat %s).', $who, $age, $heartbeat));
            $problems++;
        } else {
            $this->components->info(ucfirst($who).' heartbeat OK ('.(int) $age.' min ago).');
        }

        if (! $coreEnabled) {
            $this->line('Core jobs (reminders, trial/subscription expiry, notification and recycle-bin cleanup) are DISABLED by CORE_SCHEDULER_ENABLED=false: they are not scheduled anywhere.');
        } else {
            $backupHeartbeat = Cache::get(ApplicationSchedule::HEARTBEAT_BACKUP);
            if ($backupHeartbeat !== null) {
                $this->line('Backup scheduler heartbeat: '.CarbonImmutable::parse($backupHeartbeat)->diffInMinutes(now(), true).' min ago.');
            }
        }

        if (! Schema::hasTable('scheduled_task_runs')) {
            $this->components->error('The scheduler run history table is not installed yet: run `php artisan migrate --force`.');

            return self::FAILURE;
        }

        $rows = [];
        $tasks = ScheduledTaskRun::query()->distinct()->orderBy('task')->pluck('task');

        foreach ($tasks as $task) {
            $latest = ScheduledTaskRun::where('task', $task)->where('status', '!=', ScheduledTaskRun::STATUS_SKIPPED)->latest('started_at')->first();
            $failed24h = ScheduledTaskRun::where('task', $task)->where('status', ScheduledTaskRun::STATUS_FAILED)->where('started_at', '>=', now()->subDay())->count();
            $skipped24h = ScheduledTaskRun::where('task', $task)->where('status', ScheduledTaskRun::STATUS_SKIPPED)->where('started_at', '>=', now()->subDay())->count();

            if ($latest?->status === ScheduledTaskRun::STATUS_FAILED) {
                $problems++;
            }

            $rows[] = [$task, $latest?->status ?? '-', $latest?->started_at?->toDateTimeString() ?? '-', $failed24h, $skipped24h];
        }

        $rows === []
            ? $this->line('No scheduled task has run yet.')
            : $this->table(['Task', 'Latest status', 'Started (UTC)', 'Failures (24h)', 'Skipped (24h)'], $rows);

        return $problems === 0 ? self::SUCCESS : self::FAILURE;
    }
}
