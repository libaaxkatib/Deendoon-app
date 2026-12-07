<?php

namespace App\Services\Backup;

/**
 * Everything the SERVER needs to WRITE encrypted backups: the public keys of
 * the offline recovery recipients and the signing secret. Nothing here can
 * read a backup back.
 *
 * Two recipients are required unless BACKUP_ALLOW_SINGLE_RECIPIENT=true is set
 * deliberately: with a single recovery key, losing it loses every backup.
 */
final class BackupKeys
{
    /**
     * @param  list<string>  $recipients  base64 public keys
     */
    private function __construct(
        public readonly array $recipients,
        public readonly string $signingSecret,
    ) {}

    /**
     * @throws BackupException when anything needed to write a safe backup is missing or invalid
     */
    public static function fromConfig(): self
    {
        $recipients = array_values(array_filter([
            trim((string) config('backup.encryption_public_key')),
            trim((string) config('backup.encryption_public_key_secondary')),
        ], fn (string $key) => $key !== ''));

        if ($recipients === []) {
            throw new BackupException('No backup encryption key is configured: set BACKUP_ENCRYPTION_PUBLIC_KEY and BACKUP_ENCRYPTION_PUBLIC_KEY_SECONDARY (generate them with `php artisan backup:keygen`).');
        }

        $ids = array_map(fn (string $key) => BackupEncryption::fingerprint($key), $recipients);
        if (count(array_unique($ids)) !== count($ids)) {
            throw new BackupException('The primary and secondary backup encryption keys are the same key. They must be two different recovery keys.');
        }

        if (count($recipients) < 2 && ! config('backup.allow_single_recipient')) {
            throw new BackupException('Only one backup recovery key is configured. Set BACKUP_ENCRYPTION_PUBLIC_KEY_SECONDARY too (losing a single key would lose every backup), or set BACKUP_ALLOW_SINGLE_RECIPIENT=true to accept that risk.');
        }

        $signing = trim((string) config('backup.signing_secret_key'));
        if ($signing === '') {
            throw new BackupException('BACKUP_SIGNING_SECRET_KEY is not set: backups must be signed (generate it with `php artisan backup:keygen`).');
        }
        BackupEncryption::signingPublicFromSecret($signing); // validates it

        return new self($recipients, $signing);
    }

    /** @return list<string> the recipients' key ids */
    public function recipientIds(): array
    {
        return array_map(fn (string $key) => BackupEncryption::fingerprint($key), $this->recipients);
    }

    /**
     * A short id of the exact set of recipients. It is part of every file's
     * version name, so changing the recipients (key rotation) makes the next
     * backup re-encrypt every live file to the new set.
     */
    public function recipientSetId(): string
    {
        $ids = $this->recipientIds();
        sort($ids);

        return substr(hash('sha256', implode(',', $ids)), 0, 8);
    }

    /** The public keys that verify signatures: the configured list, else the one derived from the signing secret. */
    public function verifyKeys(): array
    {
        return self::configuredVerifyKeys() ?? [BackupEncryption::signingPublicFromSecret($this->signingSecret)];
    }

    /**
     * Verification keys from configuration (a comma-separated list is allowed
     * so keys from before a signing-key rotation still verify), else derived
     * from the signing secret when this process has it, else null.
     *
     * @return list<string>|null
     */
    public static function configuredVerifyKeys(): ?array
    {
        $configured = array_values(array_filter(array_map('trim', explode(',', (string) config('backup.signing_public_key'))), fn (string $k) => $k !== ''));
        if ($configured !== []) {
            return $configured;
        }

        $secret = trim((string) config('backup.signing_secret_key'));

        return $secret === '' ? null : [BackupEncryption::signingPublicFromSecret($secret)];
    }
}
