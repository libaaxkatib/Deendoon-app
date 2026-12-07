<?php

namespace App\Console\Commands\Concerns;

use App\Services\Backup\BackupException;
use App\Services\Backup\BackupKeys;
use App\Services\Backup\BackupReadKeys;

/**
 * Reads the OFFLINE backup recovery key for the commands that decrypt. It is
 * taken from a file (--secret-key-file) or typed/pasted at a hidden prompt:
 * never from an environment variable, configuration or a command-line value,
 * so it does not end up in a shell history, a process listing or a server's
 * configuration. These commands are meant to be run on the operator's trusted
 * machine, not on the production server.
 *
 * The commands using it declare these options:
 *   {--secret-key-file= : File holding the recovery key (otherwise you are prompted)}
 *   {--signing-public-key= : Signing PUBLIC key(s), comma separated (default: BACKUP_SIGNING_PUBLIC_KEY)}
 *   {--skip-signature-check : Emergency only: decrypt without verifying who wrote the backup}
 */
trait ReadsBackupSecretKey
{
    protected function backupSecretKey(): string
    {
        $file = $this->option('secret-key-file');

        if (is_string($file) && $file !== '') {
            if (! is_file($file)) {
                throw new BackupException("The secret key file [{$file}] does not exist.");
            }
            $key = trim((string) file_get_contents($file));
        } else {
            $key = trim((string) $this->secret('Paste the backup SECRET recovery key (input is hidden)'));
        }

        if ($key === '') {
            throw new BackupException('No secret key was provided.');
        }

        return $key;
    }

    /**
     * The recovery key plus the signing public key(s) needed to verify what is
     * being decrypted. The signing key is checked BEFORE the secret is asked
     * for, so a missing one fails fast.
     */
    protected function backupReadKeys(): BackupReadKeys
    {
        $skip = (bool) $this->option('skip-signature-check');
        $given = $this->option('signing-public-key');
        $signing = is_string($given) && $given !== ''
            ? array_values(array_filter(array_map('trim', explode(',', $given))))
            : null;

        if (! $skip && ($signing ?? BackupKeys::configuredVerifyKeys()) === null) {
            // Same message the value object would raise; raised first so nobody is prompted for a secret in vain.
            BackupReadKeys::from('', null, false);
        }

        return BackupReadKeys::from($this->backupSecretKey(), $signing, $skip);
    }
}
