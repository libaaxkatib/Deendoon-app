<?php

namespace App\Services\Backup;

/**
 * What an OFFLINE operator needs to READ a backup: one recovery key pair (the
 * primary OR the secondary one) and the signing public key(s). Built on the
 * operator's trusted machine from a key file or a hidden prompt; it is never
 * read from configuration and the production server never has it.
 */
final class BackupReadKeys
{
    /**
     * @param  list<string>|null  $signingPublicKeys  null = skip the signature check (emergency recovery only)
     */
    public function __construct(
        public readonly string $secretKeyPair,
        public readonly ?array $signingPublicKeys,
    ) {}

    /**
     * Verification keys default to the configured ones (BACKUP_SIGNING_PUBLIC_KEY).
     *
     * @param  list<string>|null  $signingPublicKeys
     */
    public static function from(string $secretKeyPair, ?array $signingPublicKeys = null, bool $skipSignatureCheck = false): self
    {
        if ($skipSignatureCheck) {
            return new self($secretKeyPair, null);
        }

        $keys = $signingPublicKeys ?? BackupKeys::configuredVerifyKeys();
        if ($keys === null || $keys === []) {
            throw new BackupException('The signing PUBLIC key is needed to verify backups: set BACKUP_SIGNING_PUBLIC_KEY or pass --signing-public-key. (Only if it is truly lost, --skip-signature-check decrypts without proving who wrote the backup.)');
        }

        return new self($secretKeyPair, $keys);
    }
}
