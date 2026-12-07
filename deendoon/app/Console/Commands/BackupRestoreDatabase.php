<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ReadsBackupSecretKey;
use App\Services\Backup\BackupException;
use App\Services\Backup\EncryptedDatabaseBackupService;
use Illuminate\Console\Command;

class BackupRestoreDatabase extends Command
{
    use ReadsBackupSecretKey;

    protected $signature = 'backup:restore-database
        {--backup= : The backup to restore, e.g. db/2026/12/06/deendoon-20261206T033000Z (default: the latest)}
        {--secret-key-file= : File holding the offline recovery key (otherwise you are prompted)}
        {--signing-public-key= : Signing PUBLIC key(s), comma separated (default: BACKUP_SIGNING_PUBLIC_KEY)}
        {--skip-signature-check : Emergency only: decrypt without verifying who wrote the backup}';

    protected $description = 'Restore a database backup into the isolated SCRATCH database (never the primary one) and compare it with the manifest. Needs the offline recovery key.';

    public function handle(EncryptedDatabaseBackupService $backups): int
    {
        try {
            $report = $backups->restoreToScratch($this->option('backup') ?: null, $this->backupReadKeys());
        } catch (BackupException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $this->line("Restored {$report['base']} into the scratch database.");
        $this->line("Tables expected {$report['tables_expected']}, restored {$report['tables_restored']}, row counts matching {$report['matching']}.");
        foreach ($report['mismatched'] as $table => $counts) {
            $this->components->warn("{$table}: expected {$counts['expected']}, found ".($counts['actual'] ?? 'no such table'));
        }

        $report['ok']
            ? $this->components->info('The restored database matches the backup manifest.')
            : $this->components->error('The restored database does NOT match the manifest.');

        return $report['ok'] ? self::SUCCESS : self::FAILURE;
    }
}
