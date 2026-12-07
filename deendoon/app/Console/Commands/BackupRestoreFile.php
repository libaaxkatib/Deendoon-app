<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ReadsBackupSecretKey;
use App\Services\Backup\BackupException;
use App\Services\Backup\FileRestoreService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

class BackupRestoreFile extends Command
{
    use ReadsBackupSecretKey;

    protected $signature = 'backup:restore-file
        {key : The original object key, e.g. documents/TENANT_ID/debt_attachments/FILE}
        {--to= : Disk to restore into (default: the isolated restore-test disk)}
        {--as-of= : Restore the version that existed at this date/time (default: the latest)}
        {--overwrite : Replace the object if it already exists at the target}
        {--production : Restore into the PRODUCTION files location (requires --yes)}
        {--yes : Confirm a production restore}
        {--confirm-overwrite= : To overwrite a LIVE production file, type the exact key again}
        {--allow-unreferenced : Production only: restore even though no database row references the file}
        {--secret-key-file= : File holding the offline recovery key (otherwise you are prompted)}
        {--signing-public-key= : Signing PUBLIC key(s), comma separated (default: BACKUP_SIGNING_PUBLIC_KEY)}
        {--skip-signature-check : Emergency only: decrypt without verifying who wrote the backup}';

    protected $description = 'Restore ONE file from the encrypted backup under its original key. Needs the offline recovery key. Defaults to an isolated test location; never overwrites unless told to.';

    public function handle(FileRestoreService $restore): int
    {
        $production = (bool) $this->option('production');
        if ($production && ! $this->option('yes')) {
            $this->components->error('A production restore needs --yes. Restore into the restore-test disk first to check the file.');

            return self::FAILURE;
        }

        $target = (string) ($this->option('to') ?: ($production ? config('filesystems.app_files_disk') : config('backup.restore_test_disk')));

        try {
            $asOf = $this->option('as-of') ? CarbonImmutable::parse((string) $this->option('as-of')) : null;
            $result = $restore->restoreFile(
                (string) $this->argument('key'),
                $target,
                $this->backupReadKeys(),
                (bool) $this->option('overwrite'),
                $asOf,
                $production,
                $this->option('confirm-overwrite') ?: null,
                (bool) $this->option('allow-unreferenced'),
            );
        } catch (BackupException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $line = strtoupper($result['status']).': '.$result['key'].(isset($result['version']) ? " (version {$result['version']})" : '').' -> disk ['.$target.']';
        if (($result['deleted_in_source'] ?? false) === true) {
            $line .= ' - this file had been deleted from the live bucket';
        }
        if (isset($result['message'])) {
            $line .= ' - '.$result['message'];
        }

        if ($result['status'] === FileRestoreService::RESTORED) {
            $this->components->info($line);

            return self::SUCCESS;
        }

        $this->components->warn($line);

        return $result['status'] === FileRestoreService::SKIPPED_EXISTS ? self::SUCCESS : self::FAILURE;
    }
}
