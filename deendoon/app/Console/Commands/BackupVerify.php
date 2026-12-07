<?php

namespace App\Console\Commands;

use App\Services\Backup\BackupException;
use App\Services\Backup\FileRestoreService;
use Illuminate\Console\Command;

class BackupVerify extends Command
{
    protected $signature = 'backup:verify
        {--disk= : Check the database file references against this disk (e.g. restore_test after a restore test)}
        {--backup : Check the database file references against the BACKUP instead}
        {--tenant= : Limit to one business}';

    protected $description = 'Do the database\'s file references match the files? Reports missing files, wrong sizes and unreferenced objects. Read-only.';

    public function handle(FileRestoreService $restore): int
    {
        $tenant = $this->option('tenant') ?: null;

        try {
            if ($this->option('backup')) {
                $label = 'the backup';
                $report = $restore->verifyBackup($tenant);
            } else {
                $disk = (string) ($this->option('disk') ?: config('filesystems.app_files_disk'));
                $label = "disk [{$disk}]";
                $report = $restore->verifyDisk($disk, $tenant);
            }
        } catch (BackupException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $this->line("Checked {$report['checked']} database file reference(s) against {$label}: {$report['ok']} OK.");
        foreach (['missing' => 'MISSING', 'size_mismatch' => 'WRONG SIZE'] as $key => $label) {
            foreach (array_slice($report[$key], 0, 25) as $path) {
                $this->components->warn("{$label}: {$path}");
            }
        }
        $this->line('Objects with no database row: '.count($report['unreferenced']));

        $problems = count($report['missing']) + count($report['size_mismatch']);
        if ($problems === 0) {
            $this->components->info('Database references and files agree.');

            return self::SUCCESS;
        }

        $this->components->error("{$problems} reference(s) do not match.");

        return self::FAILURE;
    }
}
