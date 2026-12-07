<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ReadsBackupSecretKey;
use App\Services\Backup\BackupException;
use App\Services\Backup\FileRestoreService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

class BackupRestoreBusiness extends Command
{
    use ReadsBackupSecretKey;

    protected $signature = 'backup:restore-business
        {tenant : The business (tenant) id}
        {--to= : Disk to restore into (default: the isolated restore-test disk)}
        {--as-of= : Restore the versions that existed at this date/time (default: the latest)}
        {--include-deleted : Also restore files that were deleted within the retention window}
        {--overwrite : Replace objects that already exist at the target}
        {--production : Restore into the PRODUCTION files location (requires --yes)}
        {--yes : Confirm a production restore}
        {--confirm-overwrite= : To overwrite LIVE production files, type the exact business id again}
        {--allow-unreferenced : Production only: restore files that no database row references}
        {--secret-key-file= : File holding the offline recovery key (otherwise you are prompted)}
        {--signing-public-key= : Signing PUBLIC key(s), comma separated (default: BACKUP_SIGNING_PUBLIC_KEY)}
        {--skip-signature-check : Emergency only: decrypt without verifying who wrote the backup}';

    protected $description = 'Restore all files (documents, attachments, logo) of ONE business from the encrypted backup. Needs the offline recovery key. Defaults to an isolated test location.';

    public function handle(FileRestoreService $restore): int
    {
        $production = (bool) $this->option('production');
        if ($production && ! $this->option('yes')) {
            $this->components->error('A production restore needs --yes. Restore into the restore-test disk and run backup:verify first.');

            return self::FAILURE;
        }

        $target = (string) ($this->option('to') ?: ($production ? config('filesystems.app_files_disk') : config('backup.restore_test_disk')));

        try {
            // Checked before the secret key is asked for.
            $restore->assertValidTenantId((string) $this->argument('tenant'));

            $asOf = $this->option('as-of') ? CarbonImmutable::parse((string) $this->option('as-of')) : null;
            $result = $restore->restoreBusiness(
                (string) $this->argument('tenant'),
                $target,
                $this->backupReadKeys(),
                (bool) $this->option('overwrite'),
                $asOf,
                (bool) $this->option('include-deleted'),
                $production,
                $this->option('confirm-overwrite') ?: null,
                (bool) $this->option('allow-unreferenced'),
            );
        } catch (BackupException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        foreach ($result['warnings'] as $warning) {
            $this->components->warn($warning);
        }

        $this->line("Target disk [{$target}]: {$result['restored']} restored, {$result['skipped_exists']} already present, {$result['not_found']} not found, {$result['refused']} refused, {$result['failed']} failed.");
        foreach ($result['items'] as $item) {
            if (! in_array($item['status'], [FileRestoreService::RESTORED, FileRestoreService::SKIPPED_EXISTS], true)) {
                $this->components->warn(strtoupper($item['status']).': '.$item['key'].' - '.($item['message'] ?? ''));
            }
        }

        if ($result['restored'] + $result['skipped_exists'] === 0 && $result['failed'] === 0 && $result['refused'] === 0) {
            $this->components->warn('Nothing was found in the backup for this business.');
        }

        return $result['failed'] + $result['refused'] === 0 ? self::SUCCESS : self::FAILURE;
    }
}
