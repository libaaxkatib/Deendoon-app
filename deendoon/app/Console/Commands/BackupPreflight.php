<?php

namespace App\Console\Commands;

use App\Console\ApplicationSchedule;
use App\Services\Backup\BackupException;
use App\Services\Backup\BackupKeys;
use App\Services\Backup\BackupStorage;
use App\Services\Backup\EncryptedDatabaseBackupService;
use App\Support\SharedCache;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/**
 * The checklist to pass BEFORE `BACKUP_ENABLED=true` is set: everything the
 * scheduled backup needs is installed, configured and reachable. It changes
 * nothing except one tiny canary object written to (and removed from) the
 * BACKUP bucket to prove that bucket and its token work.
 */
class BackupPreflight extends Command
{
    protected $signature = 'backup:preflight {--skip-write : Do not write the temporary canary object to the backup bucket}';

    protected $description = 'Check everything the scheduled backups need (migrations, keys, buckets, pg_dump, cache) before enabling them. Exits non-zero on any failure.';

    public function handle(EncryptedDatabaseBackupService $database): int
    {
        $rows = [];
        $failures = 0;

        $check = function (string $name, Closure $test) use (&$rows, &$failures): void {
            try {
                [$status, $detail] = $test();
            } catch (BackupException $e) {
                [$status, $detail] = ['FAIL', $e->getMessage()];
            } catch (Throwable $e) {
                [$status, $detail] = ['FAIL', class_basename($e).': '.mb_substr($e->getMessage(), 0, 160)];
            }

            if ($status === 'FAIL') {
                $failures++;
            }
            $rows[] = [$status, $name, $detail];
        };

        $check('Migrations installed', function () {
            $missing = array_values(array_filter(['backup_runs', 'deleted_attachments', 'scheduled_task_runs'], fn (string $table) => ! Schema::hasTable($table)));

            return $missing === []
                ? ['PASS', 'backup_runs, deleted_attachments, scheduled_task_runs']
                : ['FAIL', 'missing: '.implode(', ', $missing).' (run `php artisan migrate --force` first)'];
        });

        $check('Encryption and signing keys', function () {
            $keys = BackupKeys::fromConfig();

            return ['PASS', count($keys->recipients).' recovery recipient(s) ['.implode(', ', $keys->recipientIds()).'], signing key set'];
        });

        $check('Backup bucket is separate', function () {
            BackupStorage::assertIsolated();

            return ['PASS', 'disk ['.BackupStorage::backupDiskName().'] is a different bucket with different credentials'];
        });

        $check('Backup bucket write / read / delete', function () {
            if ($this->option('skip-write')) {
                return ['WARN', 'skipped (--skip-write)'];
            }

            $disk = BackupStorage::backup();
            $path = 'preflight/canary-'.Str::lower((string) Str::ulid()).'.txt';
            $disk->put($path, 'deendoon backup preflight');
            $ok = $disk->get($path) === 'deendoon backup preflight';
            $disk->delete($path);

            return $ok && ! $disk->exists($path)
                ? ['PASS', 'a canary object was written, read back and removed']
                : ['FAIL', 'the canary object could not be read back or removed'];
        });

        $check('Source files are readable', function () {
            foreach (BackupStorage::source()->getDriver()->listContents('documents', false) as $item) {
                break;
            }

            return ['PASS', 'disk ['.BackupStorage::sourceDiskName().'] can be listed'];
        });

        $check('pg_dump matches the database server', function () use ($database) {
            $version = $database->assertClientCompatible();

            return $version === ''
                ? ['WARN', 'not PostgreSQL here; cannot compare versions']
                : ['PASS', $version];
        });

        $check('Shared cache for the scheduler', function () {
            if (SharedCache::isShared()) {
                return ['PASS', 'cache store ['.SharedCache::store().'] is shared between processes'];
            }

            return [app()->isProduction() ? 'FAIL' : 'WARN', 'cache store ['.SharedCache::store().'] is per-process: use CACHE_STORE=database or redis'];
        });

        $check('Scratch database for restore rehearsals', function () use ($database) {
            $scratch = $database->assertScratchIsSafe();

            return ['PASS', 'database ['.$scratch['database'].']'];
        });

        $check('Customer-facing jobs are not scheduled here', function () {
            $role = (string) config('backup.scheduler_role');

            if (! ApplicationSchedule::coreEnabled()) {
                return ['PASS', 'CORE_SCHEDULER_ENABLED=false: reminders, expiry and cleanup jobs are registered nowhere (backup-only mode)'];
            }

            return $role === 'backup'
                ? ['PASS', 'SCHEDULER_ROLE=backup runs only the backup jobs (set CORE_SCHEDULER_ENABLED=false as well for a backup-only rollout)']
                : ['WARN', "SCHEDULER_ROLE={$role} with CORE_SCHEDULER_ENABLED=true: this scheduler would also run reminders, trial/subscription expiry and cleanup. For a backup-only rollout set CORE_SCHEDULER_ENABLED=false and SCHEDULER_ROLE=backup"];
        });

        $check('Backup scheduler is running', function () {
            $beat = Cache::get(ApplicationSchedule::HEARTBEAT_BACKUP);
            $age = $beat === null ? null : (int) CarbonImmutable::parse($beat)->diffInMinutes(now(), true);

            if ($age !== null && $age <= 5) {
                return ['PASS', "heartbeat {$age} min ago"];
            }

            $detail = $age === null
                ? 'no heartbeat: the scheduler-backup service is not running `php artisan schedule:work`, or it does not share this cache'
                : "last heartbeat {$age} min ago: the scheduler-backup service appears to have stopped";

            return [app()->isProduction() ? 'FAIL' : 'WARN', $detail];
        });

        $check('External heartbeat', function () {
            $set = array_keys(array_filter((array) config('backup.heartbeat')));

            return $set === []
                ? ['WARN', 'no BACKUP_HEARTBEAT_URL_* set: failures are only visible in the Web Panel, logs and backup:status']
                : ['PASS', 'configured for: '.implode(', ', $set)];
        });

        $this->table(['', 'Check', 'Result'], $rows);
        $this->line('Scheduler role: '.config('backup.scheduler_role').' | BACKUP_ENABLED is currently '.(config('backup.enabled') ? 'TRUE' : 'false').'.');

        if ($failures > 0) {
            $this->components->error("{$failures} check(s) failed. Do not enable backups yet.");

            return self::FAILURE;
        }

        $this->components->info('All required checks passed. Run backup:files and backup:database once by hand, verify them, then set BACKUP_ENABLED=true.');

        return self::SUCCESS;
    }
}
