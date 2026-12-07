<?php

namespace Tests\Feature;

use App\Models\ScheduledTaskRun;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\RoleSeeder;
use Exception;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskSkipped;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Console\Scheduling\CacheSchedulingMutex;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The scheduler: every job is registered to run once per tick even with more
 * than one scheduler process, slow runs cannot stack, outcomes (including
 * failures) are recorded, and a dead scheduler is detectable.
 *
 * The existing jobs' times and business rules are covered unchanged by
 * tests/Unit/SchedulerRegistrationTest.php.
 */
class SchedulerReliabilityTest extends TestCase
{
    use RefreshDatabase;

    private const JOBS = [
        'reminders:fire-due',
        'subscriptions:expire-trials',
        'subscriptions:expire',
        'notifications:prune-read',
        'attachments:purge-trash',
        'backup:files',
        'backup:database',
        'backup:prune',
    ];

    private function event(string $needle): Event
    {
        Artisan::call('schedule:list'); // boots the schedule (see SchedulerRegistrationTest)

        return collect(app(Schedule::class)->events())
            ->first(fn (Event $e) => str_contains((string) $e->command, $needle) || $e->description === $needle)
            ?? $this->fail("No scheduled event for {$needle}");
    }

    // --- Registration and duplicate prevention ---

    public function test_every_job_is_registered_to_run_on_one_server_only_and_without_overlapping(): void
    {
        foreach (self::JOBS as $job) {
            $event = $this->event($job);

            $this->assertTrue($event->onOneServer, "{$job} must run once per tick even with several schedulers");
            $this->assertTrue($event->withoutOverlapping, "{$job} must not stack on a slow run");
        }
    }

    public function test_a_second_scheduler_process_does_not_run_the_same_job_again_for_the_same_tick(): void
    {
        $event = $this->event('reminders:fire-due');
        $schedule = app(Schedule::class);
        $tick = CarbonImmutable::parse('2026-12-07 09:15:00');

        // The shared lock that spans scheduler processes (Laravel memoizes it per process, so the
        // cross-process primitive itself is what is exercised here).
        $mutex = app(CacheSchedulingMutex::class);

        $this->assertTrue($mutex->create($event, $tick), 'the first scheduler process claims the tick');
        $this->assertTrue($mutex->exists($event, $tick));
        $this->assertFalse($mutex->create($event, $tick), 'a second process finds it claimed and skips it');
        $this->assertTrue($mutex->create($event, $tick->addMinutes(15)), 'the next tick is a new run');

        // And the schedule only consults that lock for one-server events.
        $this->assertTrue($schedule->serverShouldRun($event, $tick->addMinutes(30)));
    }

    public function test_a_job_that_is_still_running_is_skipped_instead_of_started_twice(): void
    {
        $event = $this->event('backup:files');

        $event->mutex->create($event); // a previous run is still in progress
        $this->assertTrue($event->shouldSkipDueToOverlapping());

        $event->mutex->forget($event);
        $this->assertFalse($event->shouldSkipDueToOverlapping());
    }

    public function test_the_backup_jobs_stay_off_until_backups_are_explicitly_enabled(): void
    {
        $files = $this->event('backup:files');
        $reminders = $this->event('reminders:fire-due');

        config(['backup.enabled' => false]);
        $this->assertFalse($files->filtersPass($this->app));
        $this->assertTrue($reminders->filtersPass($this->app), 'existing jobs are not affected by the backup switch');

        config(['backup.enabled' => true]);
        $this->assertTrue($files->filtersPass($this->app));
    }

    public function test_the_backup_jobs_run_at_the_configured_daily_times_after_the_existing_jobs(): void
    {
        $this->assertSame('0 3 * * *', $this->event('backup:files')->expression);
        $this->assertSame('30 3 * * *', $this->event('backup:database')->expression);
        $this->assertSame('0 4 * * *', $this->event('backup:prune')->expression);
        $this->assertSame('30 4 * * *', $this->event('attachments:purge-trash')->expression);
    }

    // --- Failure observability ---

    public function test_a_successful_run_is_recorded_with_its_duration(): void
    {
        $event = $this->event('subscriptions:expire-trials');
        $event->exitCode = 0;

        event(new ScheduledTaskStarting($event));
        event(new ScheduledTaskFinished($event, 1.5));

        $run = ScheduledTaskRun::firstOrFail();
        $this->assertSame('subscriptions:expire-trials', $run->task);
        $this->assertSame('success', $run->status);
        $this->assertSame(1500, $run->runtime_ms);
        $this->assertSame(0, $run->exit_code);
        $this->assertNotNull($run->finished_at);
        $this->assertSame(1, ScheduledTaskRun::count(), 'one row per run, updated in place');
    }

    public function test_a_job_that_exits_with_an_error_is_recorded_as_failed_and_logged(): void
    {
        Log::spy();
        $event = $this->event('backup:database');
        $event->exitCode = 1;

        event(new ScheduledTaskStarting($event));
        event(new ScheduledTaskFinished($event, 0.2));

        $run = ScheduledTaskRun::firstOrFail();
        $this->assertSame('failed', $run->status);
        $this->assertSame(1, $run->exit_code);
        Log::shouldHaveReceived('error')->withArgs(fn (string $message) => str_contains($message, 'Scheduled task failed'))->atLeast()->once();
    }

    public function test_a_job_that_throws_is_recorded_as_failed_with_the_reason(): void
    {
        $event = $this->event('reminders:fire-due');

        event(new ScheduledTaskStarting($event));
        event(new ScheduledTaskFailed($event, new Exception('database is gone')));

        $run = ScheduledTaskRun::firstOrFail();
        $this->assertSame('failed', $run->status);
        $this->assertSame('database is gone', $run->error);
    }

    public function test_a_skipped_duplicate_is_recorded_so_overlaps_are_visible(): void
    {
        $event = $this->event('backup:files');

        event(new ScheduledTaskSkipped($event));

        $this->assertSame('skipped', ScheduledTaskRun::firstOrFail()->status);
    }

    public function test_the_heartbeat_is_not_recorded_as_a_task_run(): void
    {
        $heartbeat = $this->event('scheduler-heartbeat');

        event(new ScheduledTaskStarting($heartbeat));
        event(new ScheduledTaskFinished($heartbeat, 0.01));

        $this->assertSame(0, ScheduledTaskRun::count());
    }

    public function test_a_failure_to_record_a_run_never_breaks_the_job(): void
    {
        $event = $this->event('backup:prune');
        Schema::drop('scheduled_task_runs');

        event(new ScheduledTaskStarting($event)); // must not throw
        event(new ScheduledTaskFinished($event, 0.1));

        $this->addToAssertionCount(1);
    }

    // --- Heartbeat / scheduler:status ---

    public function test_the_heartbeat_task_really_stamps_the_cache(): void
    {
        Cache::forget('scheduler:heartbeat');

        $this->event('scheduler-heartbeat')->run($this->app);

        $this->assertNotNull(Cache::get('scheduler:heartbeat'));
    }

    public function test_status_fails_when_nothing_has_ever_ticked_the_scheduler(): void
    {
        Cache::forget('scheduler:heartbeat');

        $this->artisan('scheduler:status')->expectsOutputToContain('nothing is running')->assertExitCode(1);
    }

    public function test_status_passes_with_a_fresh_heartbeat_and_successful_runs(): void
    {
        Cache::put('scheduler:heartbeat', now()->toIso8601String());
        ScheduledTaskRun::create(['task' => 'reminders:fire-due', 'status' => 'success', 'started_at' => now()->subMinutes(5)]);

        $this->artisan('scheduler:status')->expectsOutputToContain('heartbeat OK')->assertExitCode(0);
    }

    public function test_status_fails_when_the_scheduler_has_gone_silent(): void
    {
        Cache::put('scheduler:heartbeat', now()->subMinutes(20)->toIso8601String());

        $this->artisan('scheduler:status')->expectsOutputToContain('silent for 20 minute')->assertExitCode(1);
    }

    public function test_status_fails_when_the_latest_run_of_a_task_failed_but_not_after_it_recovers(): void
    {
        Cache::put('scheduler:heartbeat', now()->toIso8601String());
        ScheduledTaskRun::create(['task' => 'backup:files', 'status' => 'failed', 'started_at' => now()->subHours(2), 'error' => 'boom']);

        $this->artisan('scheduler:status')->assertExitCode(1);

        ScheduledTaskRun::create(['task' => 'backup:files', 'status' => 'success', 'started_at' => now()->subHour()]);
        $this->artisan('scheduler:status')->assertExitCode(0);
    }

    // --- Web Panel ---

    private function platformAdmin(): User
    {
        $this->seed(RoleSeeder::class);
        $admin = User::factory()->create();
        $admin->assignRole('deendoon_platform_administrator');

        return $admin;
    }

    public function test_the_admin_scheduler_page_warns_when_nothing_is_running_the_scheduler(): void
    {
        Cache::forget('scheduler:heartbeat');

        $this->actingAs($this->platformAdmin())->get('/admin/system/scheduler')
            ->assertOk()
            ->assertSee('No scheduler heartbeat has been recorded')
            ->assertSee('backup:files')
            ->assertSee('attachments:purge-trash');
    }

    public function test_the_admin_scheduler_page_shows_a_healthy_scheduler_and_the_latest_result_per_job(): void
    {
        Cache::put('scheduler:heartbeat', now()->toIso8601String());
        ScheduledTaskRun::create(['task' => 'reminders:fire-due', 'status' => 'success', 'started_at' => now()->subMinutes(3)]);
        ScheduledTaskRun::create(['task' => 'subscriptions:expire', 'status' => 'failed', 'started_at' => now()->subHour(), 'error' => 'db timeout']);

        $this->actingAs($this->platformAdmin())->get('/admin/system/scheduler')
            ->assertOk()
            ->assertSee('Scheduler is running')
            ->assertSee('Succeeded')
            ->assertSee('Failed')
            ->assertSee('the banner above reports whether it is alive')
            ->assertSee('failures are recorded here')
            ->assertDontSee('scheduler-heartbeat');
    }

    public function test_the_scheduler_page_stays_platform_administrator_only(): void
    {
        $this->get('/admin/system/scheduler')->assertRedirect(route('admin.login'));
    }
}
