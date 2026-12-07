<?php

namespace Tests\Feature;

use App\Console\ApplicationSchedule;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Scheduler service separation, overlap-lock expiry, the hourly catch-up and
 * the shared-cache requirement. The existing jobs' times are asserted here
 * once more so a refactor can never change them silently.
 */
class SchedulerRolesTest extends TestCase
{
    use RefreshDatabase;

    /** @return list<Event> */
    private function build(string $role): array
    {
        config(['backup.scheduler_role' => $role]);
        $schedule = new Schedule;
        ApplicationSchedule::register($schedule);

        return $schedule->events();
    }

    /** @param list<Event> $events @return list<string> */
    private function names(array $events): array
    {
        return array_map(fn (Event $e) => $e->command !== null
            ? trim((string) preg_replace('/^.*artisan[\'"]?\s+/', '', $e->command), "'\" ")
            : (string) $e->description, $events);
    }

    public function test_a_single_scheduler_service_runs_everything_by_default(): void
    {
        $names = $this->names($this->build('all'));

        foreach (['reminders:fire-due', 'subscriptions:expire-trials', 'subscriptions:expire', 'notifications:prune-read', 'attachments:purge-trash', 'backup:files', 'backup:database', 'backup:prune', 'backup:files --if-overdue', 'backup:database --if-overdue', 'scheduler-heartbeat'] as $job) {
            $this->assertContains($job, $names);
        }
    }

    public function test_an_unknown_role_falls_back_to_running_everything_rather_than_nothing(): void
    {
        $this->assertSame($this->names($this->build('all')), $this->names($this->build('typo')));
    }

    public function test_the_core_service_has_no_backup_job_so_backup_credentials_never_belong_on_it(): void
    {
        $names = $this->names($this->build('core'));

        $this->assertContains('reminders:fire-due', $names);
        $this->assertContains('attachments:purge-trash', $names);
        $this->assertContains('scheduler-heartbeat', $names);
        $this->assertSame([], array_values(array_filter($names, fn (string $n) => str_starts_with($n, 'backup:'))));
    }

    public function test_the_backup_service_has_only_backup_jobs_and_no_business_or_primary_bucket_job(): void
    {
        $names = $this->names($this->build('backup'));

        $this->assertEqualsCanonicalizing([
            'backup:files', 'backup:database', 'backup:prune',
            'backup:files --if-overdue', 'backup:database --if-overdue',
            'scheduler-heartbeat-backup',
        ], $names);
    }

    public function test_the_existing_jobs_keep_their_exact_times(): void
    {
        $expressions = [];
        foreach ($this->build('core') as $event) {
            $expressions[$this->names([$event])[0]] = $event->expression;
        }

        $this->assertSame('*/15 * * * *', $expressions['reminders:fire-due']);
        $this->assertSame('0 1 * * *', $expressions['subscriptions:expire-trials']);
        $this->assertSame('5 1 * * *', $expressions['subscriptions:expire']);
        $this->assertSame('0 2 * * *', $expressions['notifications:prune-read']);
    }

    public function test_every_job_in_every_role_runs_once_per_tick_and_cannot_overlap_itself(): void
    {
        foreach (['all', 'core', 'backup'] as $role) {
            foreach ($this->build($role) as $event) {
                $name = $this->names([$event])[0];
                $this->assertTrue($event->onOneServer, "{$name} ({$role}) must be onOneServer");

                if (! str_starts_with($name, 'scheduler-heartbeat')) {
                    $this->assertTrue($event->withoutOverlapping, "{$name} ({$role}) must not stack");
                }
            }
        }
    }

    public function test_no_overlap_lock_can_outlive_a_killed_run_for_a_day(): void
    {
        $maximum = ['reminders:fire-due' => 10];

        foreach ($this->build('all') as $event) {
            $name = $this->names([$event])[0];
            if (str_starts_with($name, 'scheduler-heartbeat')) {
                continue;
            }

            $this->assertLessThanOrEqual($maximum[$name] ?? 120, $event->expiresAt, "{$name}: the lock must expire quickly if its process is killed");
            $this->assertLessThan(1440, $event->expiresAt, $name);
        }
    }

    public function test_the_reminder_job_lock_expires_before_its_next_tick_so_it_can_never_block_the_next_run(): void
    {
        $reminders = collect($this->build('core'))->first(fn (Event $e) => str_contains((string) $e->command, 'reminders:fire-due'));

        $this->assertLessThan(15, $reminders->expiresAt, 'ticks every 15 minutes');
    }

    public function test_the_hourly_catch_up_is_registered_for_both_backups_and_stays_off_until_enabled(): void
    {
        $events = $this->build('backup');
        $files = collect($events)->first(fn (Event $e) => str_contains((string) $e->command, 'backup:files --if-overdue'));
        $database = collect($events)->first(fn (Event $e) => str_contains((string) $e->command, 'backup:database --if-overdue'));

        $this->assertSame('30 * * * *', $files->expression);
        $this->assertSame('40 * * * *', $database->expression);

        config(['backup.enabled' => false]);
        $this->assertFalse($files->filtersPass($this->app));
        $this->assertFalse($database->filtersPass($this->app));

        config(['backup.enabled' => true]);
        $this->assertTrue($files->filtersPass($this->app));
    }

    public function test_each_service_stamps_its_own_heartbeat(): void
    {
        Cache::forget('scheduler:heartbeat');
        Cache::forget('scheduler:heartbeat:backup');

        $backupBeat = collect($this->build('backup'))->first(fn (Event $e) => $e->description === 'scheduler-heartbeat-backup');
        $backupBeat->run($this->app);
        $this->assertNotNull(Cache::get('scheduler:heartbeat:backup'));
        $this->assertNull(Cache::get('scheduler:heartbeat'), 'the backup service does not claim the main scheduler is alive');

        $coreBeat = collect($this->build('core'))->first(fn (Event $e) => $e->description === 'scheduler-heartbeat');
        $coreBeat->run($this->app);
        $this->assertNotNull(Cache::get('scheduler:heartbeat'));
    }

    // --- shared cache ---

    public function test_a_per_process_cache_is_a_failure_in_production_but_only_a_warning_elsewhere(): void
    {
        Cache::put('scheduler:heartbeat', now()->toIso8601String());
        config(['cache.default' => 'array']);

        $this->artisan('scheduler:status')->expectsOutputToContain('not shared between processes')->assertExitCode(0);

        $this->app['env'] = 'production';
        $this->artisan('scheduler:status')->expectsOutputToContain('not shared between processes')->assertExitCode(1);
    }

    public function test_the_database_cache_store_is_shared_and_supports_the_one_server_lock(): void
    {
        config(['cache.default' => 'database']);
        $this->app['env'] = 'production';
        Cache::put('scheduler:heartbeat', now()->toIso8601String());

        $this->artisan('scheduler:status')->assertExitCode(0);

        // The cross-process lock the scheduler uses is a real, working lock on this store.
        $this->assertInstanceOf(LockProvider::class, Cache::store('database')->getStore());

        $first = Cache::store('database')->lock('framework/schedule-test', 60);
        $this->assertTrue($first->get());
        // (On PostgreSQL a contended insert aborts this test's own wrapping transaction, so the
        // contention itself is asserted on the default SQLite run only.)
        if (config('database.connections.'.config('database.default').'.driver') !== 'pgsql') {
            $this->assertFalse(Cache::store('database')->lock('framework/schedule-test', 60)->get(), 'a second scheduler process cannot take it');
        }
        $first->release();
    }
}
