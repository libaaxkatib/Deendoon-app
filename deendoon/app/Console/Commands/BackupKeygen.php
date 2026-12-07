<?php

namespace App\Console\Commands;

use App\Services\Backup\BackupEncryption;
use Illuminate\Console\Command;

class BackupKeygen extends Command
{
    protected $signature = 'backup:keygen
        {--primary-secret-file= : New file to write the PRIMARY recovery private key to}
        {--secondary-secret-file= : New file to write the SECONDARY recovery private key to}
        {--recipient-only : Generate ONE new recovery key pair (for key rotation) instead of the full set}
        {--secret-file= : With --recipient-only: new file to write that recovery private key to}';

    protected $description = 'Generate the backup keys (run on a trusted offline machine, never on a server): two recovery key pairs and the signing key pair.';

    public function handle(): int
    {
        return $this->option('recipient-only') ? $this->singleRecipient() : $this->fullSet();
    }

    private function fullSet(): int
    {
        $primaryFile = (string) $this->option('primary-secret-file');
        $secondaryFile = (string) $this->option('secondary-secret-file');

        if ($primaryFile === '' || $secondaryFile === '') {
            $this->components->error('Give two separate files for the two recovery private keys: --primary-secret-file=... --secondary-secret-file=... (they must be kept in different places, so they are never printed together).');

            return self::FAILURE;
        }
        if ($primaryFile === $secondaryFile) {
            $this->components->error('The two private keys need two different files.');

            return self::FAILURE;
        }
        foreach ([$primaryFile, $secondaryFile] as $file) {
            if (file_exists($file)) {
                $this->components->error("[{$file}] already exists; refusing to overwrite it. Nothing was written.");

                return self::FAILURE;
            }
        }

        $primary = BackupEncryption::generateKeyPair();
        $secondary = BackupEncryption::generateKeyPair();
        $signing = BackupEncryption::generateSigningKeyPair();

        $this->writeSecret($primaryFile, $primary['secret']);
        $this->writeSecret($secondaryFile, $secondary['secret']);

        $this->components->info('Backup keys generated.');
        $this->newLine();
        $this->line('Set these on the BACKUP scheduler service (all but the signing secret are public):');
        $this->line('BACKUP_ENCRYPTION_PUBLIC_KEY='.$primary['public'].'   (key id '.BackupEncryption::fingerprint($primary['public']).')');
        $this->line('BACKUP_ENCRYPTION_PUBLIC_KEY_SECONDARY='.$secondary['public'].'   (key id '.BackupEncryption::fingerprint($secondary['public']).')');
        $this->line('BACKUP_SIGNING_SECRET_KEY='.$signing['secret'].'   (a SERVER secret: it signs, it cannot decrypt anything)');
        $this->newLine();
        $this->line('Keep with the offline recovery kit (public, needed to verify backups when restoring):');
        $this->line('BACKUP_SIGNING_PUBLIC_KEY='.$signing['public']);
        $this->newLine();
        $this->line("PRIMARY recovery private key written to {$primaryFile}");
        $this->line("SECONDARY recovery private key written to {$secondaryFile}");
        $this->components->warn('Store the two private key files in DIFFERENT secure places (e.g. a password manager and a sealed offline copy held by someone else) and delete the local files. Never put a recovery private key in an environment variable, on a server or in the application storage. Losing BOTH makes every backup permanently unreadable.');

        return self::SUCCESS;
    }

    private function singleRecipient(): int
    {
        $file = (string) $this->option('secret-file');

        if ($file === '') {
            $this->components->error('--recipient-only needs --secret-file=<new file> for the private key.');

            return self::FAILURE;
        }
        if (file_exists($file)) {
            $this->components->error("[{$file}] already exists; refusing to overwrite it. Nothing was written.");

            return self::FAILURE;
        }

        $pair = BackupEncryption::generateKeyPair();
        $this->writeSecret($file, $pair['secret']);

        $this->components->info('New recovery key pair generated (key id '.BackupEncryption::fingerprint($pair['public']).').');
        $this->line('Public key (set as BACKUP_ENCRYPTION_PUBLIC_KEY or ..._SECONDARY on the backup scheduler service): '.$pair['public']);
        $this->line("Private key written to {$file}. Store it offline and delete the local file.");

        return self::SUCCESS;
    }

    private function writeSecret(string $file, string $secret): void
    {
        file_put_contents($file, $secret.PHP_EOL);
        @chmod($file, 0600);
    }
}
