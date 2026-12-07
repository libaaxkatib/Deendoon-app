<?php

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Cache;

/**
 * The application's scheduled jobs (called from bootstrap/app.php's
 * withSchedule()). Kept in a class so it can be built per scheduler role in
 * tests.
 *
 * EXECUTION: the container's web process (`artisan serve`) never ticks this
 * schedule, so something dedicated must. The supported way is a separate
 * always-on Railway service whose start command is `php artisan
 * schedule:work` (docs/Backup_and_Restore.md, "Scheduler"). Every task is
 * also ->onOneServer(): if two scheduler processes ever run (a restart
 * overlap, a second replica), each task still executes once per tick (a cache
 * lock, which needs a SHARED cache: CACHE_STORE=database or redis), and
 * ->withoutOverlapping() keeps a slow run from stacking. Every overlap lock has
 * a SHORT expiry, so a process killed mid-run can block its task for minutes,
 * not for the framework's default 24 hours. Outcomes are recorded per run
 * (scheduled_task_runs) and `scheduler:status` reports a stale heartbeat or a
 * failed task. Times and business rules of the existing jobs are unchanged.
 *
 * SERVICE SEPARATION (config backup.scheduler_role / SCHEDULER_ROLE):
 *   all    - everything in one process (the default)
 *   core   - reminders, expiry, notification pruning, recycle-bin purge
 *   backup - only the backup jobs
 * Running `core` and `backup` as two services means the backup credentials and
 * the primary bucket's write credentials never share one process.
 *
 * BACKUP-ONLY ROLLOUT (CORE_SCHEDULER_ENABLED=false): the jobs listed under
 * `core` are registered nowhere, so a mis-set role cannot start them. Enabling
 * them is a separate, explicitly approved step (docs/Backup_and_Restore.md).
 */
final class ApplicationSchedule
{
    public const HEARTBEAT_MAIN = 'scheduler:heartbeat';

    public const HEARTBEAT_BACKUP = 'scheduler:heartbeat:backup';

    /**
     * CORE_SCHEDULER_ENABLED=false is the "backup-only rollout" lock: the
     * customer-facing jobs (reminders, trial/subscription expiry, notification
     * and recycle-bin cleanup) are not registered in ANY process, whatever
     * SCHEDULER_ROLE says. Default true = the behavior before this switch.
     */
    public static function coreEnabled(): bool
    {
        return (bool) config('backup.core_scheduler_enabled', true);
    }

    /** True when this process's heartbeat is the backup one (a backup-role or backup-only process). */
    private static function stampsBackupHeartbeat(): bool
    {
        return (string) config('backup.scheduler_role') === 'backup' || ! self::coreEnabled();
    }

    /** The heartbeat key that must be fresh for the scheduler deployment the settings describe. */
    public static function expectedHeartbeatKey(): string
    {
        return self::coreEnabled() ? self::HEARTBEAT_MAIN : self::HEARTBEAT_BACKUP;
    }

    public static function register(Schedule $schedule): void
    {
        $role = (string) config('backup.scheduler_role');
        $runsCore = $role !== 'backup' && self::coreEnabled();
        $runsBackup = $role !== 'core';

        if ($runsCore) {
            self::core($schedule);
        }

        if ($runsBackup) {
            self::backup($schedule);
        }

        // Heartbeat: proof the scheduler process itself is alive (read by
        // `scheduler:status` and the Web Panel). Not recorded as a task run.
        // A dedicated backup service stamps its own key.
        $heartbeatKey = self::stampsBackupHeartbeat() ? self::HEARTBEAT_BACKUP : self::HEARTBEAT_MAIN;
        $schedule->call(fn () => Cache::put($heartbeatKey, now()->toIso8601String(), 900))
            ->name(self::stampsBackupHeartbeat() ? 'scheduler-heartbeat-backup' : 'scheduler-heartbeat')
            ->everyMinute()
            ->onOneServer();
    }

    private static function core(Schedule $schedule): void
    {
        // Reminder due-times are minute-precise; 15 minutes matches the
        // existing SmartReminderEngine's own granularity without polling
        // needlessly often. withoutOverlapping() guards against a slow
        // run still executing when the next tick fires.
        $schedule->command('reminders:fire-due')->everyFifteenMinutes()->withoutOverlapping(10)->onOneServer();

        // Trial/subscription expiry are date-boundary events, not
        // time-sensitive: once daily is sufficient. Staggered by a
        // minute purely to avoid both touching the same tenant rows in
        // the same instant; there is no real ordering dependency between
        // them (see ExpireSubscriptions' own docblock).
        $schedule->command('subscriptions:expire-trials')->dailyAt('01:00')->withoutOverlapping(60)->onOneServer();
        $schedule->command('subscriptions:expire')->dailyAt('01:05')->withoutOverlapping(60)->onOneServer();

        // Module 9 retention. Daily is sufficient for a 90-day window;
        // 02:00 avoids the 01:00/01:05 trial/subscription expiry window.
        $schedule->command('notifications:prune-read')->dailyAt('02:00')->withoutOverlapping(60)->onOneServer();

        // Deleted-attachment recycle bin: remove what is past its recovery period.
        $schedule->command('attachments:purge-trash')->dailyAt((string) config('backup.schedule.trash'))->withoutOverlapping(60)->onOneServer();
    }

    private static function backup(Schedule $schedule): void
    {
        // Backup & recovery (docs/Backup_and_Restore.md). Off until the
        // backup bucket, credentials and keys exist, `backup:preflight`
        // passes and BACKUP_ENABLED=true is set on the backup scheduler
        // service, so a half-configured environment does not fail every night.
        $enabled = fn (): bool => (bool) config('backup.enabled');

        $schedule->command('backup:files')->dailyAt((string) config('backup.schedule.files'))->withoutOverlapping(120)->onOneServer()->when($enabled);
        $schedule->command('backup:database')->dailyAt((string) config('backup.schedule.database'))->withoutOverlapping(120)->onOneServer()->when($enabled);
        $schedule->command('backup:prune')->dailyAt((string) config('backup.schedule.prune'))->withoutOverlapping(60)->onOneServer()->when($enabled);

        // Hourly catch-up: if the scheduler was down or restarting at the
        // daily time, the missed backup runs within the hour instead of
        // waiting a day. A no-op whenever a backup succeeded recently.
        $schedule->command('backup:files --if-overdue')->hourlyAt(30)->withoutOverlapping(120)->onOneServer()->when($enabled);
        $schedule->command('backup:database --if-overdue')->hourlyAt(40)->withoutOverlapping(120)->onOneServer()->when($enabled);
    }
}
