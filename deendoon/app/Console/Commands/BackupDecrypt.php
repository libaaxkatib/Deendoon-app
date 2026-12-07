<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ReadsBackupSecretKey;
use App\Services\Backup\BackupEncryption;
use App\Services\Backup\BackupException;
use Illuminate\Console\Command;

class BackupDecrypt extends Command
{
    use ReadsBackupSecretKey;

    protected $signature = 'backup:decrypt
        {input : A downloaded backup object (.dump.enc, .manifest.enc, .json.enc or a file version)}
        {--context= : What the object was sealed for: the original file key for a customer file. Detected for dumps and manifests}
        {--output= : Where to write the decrypted result (default: the input name without .enc)}
        {--secret-key-file= : File holding the offline recovery key (otherwise you are prompted)}
        {--signing-public-key= : Signing PUBLIC key(s), comma separated (default: BACKUP_SIGNING_PUBLIC_KEY)}
        {--skip-signature-check : Emergency only: decrypt without verifying who wrote the backup}';

    protected $description = 'Decrypt a downloaded backup object on YOUR machine with an offline recovery key (database dump for pg_restore, manifest, or a customer file).';

    public function handle(): int
    {
        $input = (string) $this->argument('input');
        $output = (string) ($this->option('output') ?: preg_replace('/\.enc$/', '', $input));

        if (! is_file($input)) {
            $this->components->error("[{$input}] does not exist.");

            return self::FAILURE;
        }
        if ($output === $input || file_exists($output)) {
            $this->components->error("[{$output}] already exists; refusing to overwrite. Choose another --output.");

            return self::FAILURE;
        }

        $context = (string) ($this->option('context') ?: $this->detectContext($input));
        if ($context === '') {
            $this->components->error('This object type needs --context: for a customer file, the ORIGINAL key it was backed up under (e.g. documents/TENANT/receipts/FILE.pdf).');

            return self::FAILURE;
        }

        try {
            $keys = $this->backupReadKeys();
            $bytes = BackupEncryption::decryptFile($input, $output, $keys->secretKeyPair, $context, $keys->signingPublicKeys);
        } catch (BackupException $e) {
            @unlink($output);
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $this->components->info("Decrypted {$bytes} bytes to {$output}.");
        if ($context === 'database') {
            $this->line("Restore with: pg_restore --no-owner --dbname=<scratch db> {$output}");
        }

        return self::SUCCESS;
    }

    private function detectContext(string $input): string
    {
        $name = basename($input);

        return match (true) {
            str_ends_with($name, '.dump.enc') => 'database',
            str_ends_with($name, '.manifest.enc') => 'database-manifest',
            str_ends_with($name, '.json.enc') => 'file-manifest',
            default => '',
        };
    }
}
