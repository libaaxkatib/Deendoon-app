<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ReadsBackupSecretKey;
use App\Services\Backup\BackupException;
use App\Services\Backup\EncryptedDatabaseBackupService;
use Illuminate\Console\Command;

class BackupVerifyDatabase extends Command
{
    use ReadsBackupSecretKey;

    protected $signature = 'backup:verify-database
        {--backup= : The backup to check, e.g. db/2026/12/06/deendoon-20261206T033000Z (default: the latest)}
        {--deep : Also decrypt it with the offline recovery key and check it is a PostgreSQL dump}
        {--secret-key-file= : File holding the offline recovery key (otherwise you are prompted)}
        {--signing-public-key= : Signing PUBLIC key(s), comma separated (default: BACKUP_SIGNING_PUBLIC_KEY)}
        {--skip-signature-check : Emergency only: decrypt without verifying who wrote the backup}';

    protected $description = 'Check a stored database backup is intact: checksum and signature without any private key; with --deep also decryption. Read-only.';

    public function handle(EncryptedDatabaseBackupService $backups): int
    {
        try {
            $base = $this->option('backup') ?: ($backups->list()[0]['base'] ?? null);
            if ($base === null) {
                $this->components->error('There is no database backup to verify.');

                return self::FAILURE;
            }

            $report = $backups->verify((string) $base, $this->option('deep') ? $this->backupReadKeys() : null);
        } catch (BackupException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $this->line("Backup: {$report['base']}");
        $this->line('Checksum matches (intact, not truncated): '.($report['checksum_ok'] ? 'yes' : 'NO'));
        $this->line('Signature verifies: '.($report['signature_ok'] === null ? 'not checked (no signing public key)' : ($report['signature_ok'] ? 'yes' : 'NO')));
        if ($report['decrypts'] !== null) {
            $this->line('Decrypts with the recovery key: '.($report['decrypts'] ? 'yes' : 'NO'));
            $this->line('Is a PostgreSQL dump: '.($report['is_pg_dump'] ? 'yes' : 'NO'));
        }

        $ok = $report['checksum_ok'] && ($report['signature_ok'] ?? true) && ($report['decrypts'] ?? true) && ($report['is_pg_dump'] ?? true);

        $ok ? $this->components->info('The backup is intact.') : $this->components->error('The backup is DAMAGED or not authentic.');

        return $ok ? self::SUCCESS : self::FAILURE;
    }
}
