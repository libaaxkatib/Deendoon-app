<?php

namespace App\Services\Backup;

/**
 * Public-key envelope encryption + signing for everything written to the
 * backup bucket (customer files, manifests and database dumps), built on PHP's
 * bundled libsodium.
 *
 * Why this shape:
 *  - The server must be able to WRITE a backup but never READ one back, so a
 *    stolen server, a stolen backup token or a leaked bucket exposes nothing.
 *    Every object has its own random 256-bit key; that key is sealed
 *    (crypto_box_seal) to each OFFLINE recipient public key. The matching
 *    private keys are never configured anywhere on a server.
 *  - Two recipients (primary + secondary recovery key) are required by
 *    default, so losing one private key does not lose the backups.
 *  - Anyone who holds the public keys can produce a validly *encrypted*
 *    object, so encryption alone proves nothing about who wrote it. Each
 *    object therefore ends with an Ed25519 signature (made with a signing key
 *    the server holds, but the bucket token does not) over a SHA-256 of the
 *    whole object and a CONTEXT string (the original storage key for a file,
 *    "database" for a dump, ...). A forged, truncated, re-labelled or
 *    swapped object fails verification before anything is decrypted.
 *  - The context is also authenticated data inside every encrypted chunk, so a
 *    valid object moved under another key does not decrypt.
 *
 * File format (all integers big-endian):
 *
 *   "DDBK2"                          5 bytes   magic + format version
 *   recipient count                  1 byte
 *   per recipient:
 *     key id                         8 bytes   first 8 bytes of sha256(public key)
 *     sealed key length              2 bytes
 *     sealed key                     n bytes   the stream key, sealed to that recipient
 *   stream header                   24 bytes   secretstream header
 *   repeated: chunk length (4) + chunk          XChaCha20-Poly1305 secretstream chunks
 *                                               of up to 1 MiB of plaintext, with the
 *                                               context as associated data; the last
 *                                               chunk carries the FINAL tag
 *   footer                          100 bytes   "DDSG" + sha256(everything before the
 *                                               footer) (32) + Ed25519 signature (64)
 *
 * Key ids are public identifiers, not secrets: they say WHICH recovery key
 * can open an object, which is what makes key rotation and recovery workable.
 */
final class BackupEncryption
{
    private const MAGIC = 'DDBK2';

    private const FOOTER_MAGIC = 'DDSG';

    private const FOOTER_BYTES = 100;

    private const CHUNK_SIZE = 1_048_576;

    private const KEY_ID_BYTES = 8;

    /**
     * A recipient (recovery) key pair.
     *
     * @return array{public: string, secret: string} both base64. `secret` is
     *                                               the full key pair and must be stored OFFLINE; `public` is what the
     *                                               server is configured with.
     */
    public static function generateKeyPair(): array
    {
        $pair = sodium_crypto_box_keypair();

        return [
            'public' => base64_encode(sodium_crypto_box_publickey($pair)),
            'secret' => base64_encode($pair),
        ];
    }

    /**
     * The signing key pair. The SECRET half is configured on the scheduler
     * service (it has to sign); the PUBLIC half verifies and is kept with the
     * recovery keys.
     *
     * @return array{public: string, secret: string}
     */
    public static function generateSigningKeyPair(): array
    {
        $pair = sodium_crypto_sign_keypair();

        return [
            'public' => base64_encode(sodium_crypto_sign_publickey($pair)),
            'secret' => base64_encode(sodium_crypto_sign_secretkey($pair)),
        ];
    }

    /** A short, non-secret identifier (the key id) of a recipient public key. */
    public static function fingerprint(string $publicKeyBase64): string
    {
        return substr(hash('sha256', self::decodePublicKey($publicKeyBase64)), 0, 16);
    }

    /** The key id of a recipient KEY PAIR (the offline secret). */
    public static function keyIdOfPair(string $keyPairBase64): string
    {
        return substr(hash('sha256', sodium_crypto_box_publickey(self::decodePair($keyPairBase64))), 0, 16);
    }

    public static function signingPublicFromSecret(string $signingSecretBase64): string
    {
        $secret = self::decodeSigningSecret($signingSecretBase64);

        return base64_encode(sodium_crypto_sign_publickey_from_secretkey($secret));
    }

    /**
     * Encrypts a stream to every recipient and signs it.
     *
     * @param  resource  $in
     * @param  resource  $out
     * @param  list<string>  $recipientPublicKeys  base64 public keys
     * @return array{plain_bytes: int, stored_bytes: int, sha256: string} stored_bytes is the whole object (footer included);
     *                                                                    sha256 is the digest the signature covers: the encrypted bytes BEFORE the footer
     */
    public static function encryptStream($in, $out, array $recipientPublicKeys, string $signingSecretKey, string $context): array
    {
        if ($recipientPublicKeys === []) {
            throw new BackupException('At least one recipient key is required to encrypt a backup.');
        }
        $signingSecret = self::decodeSigningSecret($signingSecretKey);
        $recipients = array_map(fn (string $key) => self::decodePublicKey($key), array_values($recipientPublicKeys));

        $streamKey = sodium_crypto_secretstream_xchacha20poly1305_keygen();
        [$state, $streamHeader] = sodium_crypto_secretstream_xchacha20poly1305_init_push($streamKey);
        $hash = hash_init('sha256');
        $stored = 0;

        $emit = function (string $data) use ($out, $hash, &$stored): void {
            if ($data === '') {
                return;
            }
            if (fwrite($out, $data) !== strlen($data)) {
                throw new BackupException('Could not write the encrypted output (disk full?).');
            }
            hash_update($hash, $data);
            $stored += strlen($data);
        };

        $header = self::MAGIC.pack('C', count($recipients));
        foreach ($recipients as $publicKey) {
            $sealed = sodium_crypto_box_seal($streamKey, $publicKey);
            $header .= hex2bin(substr(hash('sha256', $publicKey), 0, self::KEY_ID_BYTES * 2)).pack('n', strlen($sealed)).$sealed;
        }
        $emit($header.$streamHeader);

        $plain = 0;
        $buffer = (string) fread($in, self::CHUNK_SIZE);
        while (true) {
            $next = feof($in) ? '' : (string) fread($in, self::CHUNK_SIZE);
            $isLast = $next === '' && feof($in);
            $plain += strlen($buffer);

            $cipher = sodium_crypto_secretstream_xchacha20poly1305_push(
                $state,
                $buffer,
                $context,
                $isLast
                    ? SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL
                    : SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE,
            );
            $emit(pack('N', strlen($cipher)).$cipher);

            if ($isLast) {
                break;
            }
            $buffer = $next;
        }
        sodium_memzero($streamKey);

        $digest = hash_final($hash, true);
        $footer = self::FOOTER_MAGIC.$digest.sodium_crypto_sign_detached(self::signedMessage($context, $digest), $signingSecret);
        if (fwrite($out, $footer) !== strlen($footer)) {
            throw new BackupException('Could not write the encrypted output (disk full?).');
        }
        sodium_memzero($signingSecret);

        return ['plain_bytes' => $plain, 'stored_bytes' => $stored + strlen($footer), 'sha256' => bin2hex($digest)];
    }

    /**
     * @param  list<string>  $recipientPublicKeys
     * @return array{plain_bytes: int, stored_bytes: int, sha256: string}
     */
    public static function encryptFile(string $inputPath, string $outputPath, array $recipientPublicKeys, string $signingSecretKey, string $context): array
    {
        $in = fopen($inputPath, 'rb');
        $out = fopen($outputPath, 'wb');
        if ($in === false || $out === false) {
            throw new BackupException('Could not open the files needed for encryption.');
        }

        try {
            return self::encryptStream($in, $out, $recipientPublicKeys, $signingSecretKey, $context);
        } finally {
            fclose($in);
            fclose($out);
        }
    }

    /**
     * Checks an encrypted object WITHOUT decrypting it (so it needs no private
     * key): the footer hash must match the stored bytes and, when verification
     * keys are given, the signature must verify against one of them.
     *
     * @param  resource  $in  a seekable stream
     * @param  list<string>|string|null  $signingPublicKeys  base64 key(s); null = skip the signature check
     * @return array{intact: bool, signature_ok: bool|null, sha256: string|null}
     */
    public static function verifyStream($in, array|string|null $signingPublicKeys, string $context): array
    {
        $size = self::sizeOf($in);
        if ($size < strlen(self::MAGIC) + self::FOOTER_BYTES) {
            return ['intact' => false, 'signature_ok' => null, 'sha256' => null];
        }

        fseek($in, $size - self::FOOTER_BYTES);
        $footer = (string) fread($in, self::FOOTER_BYTES);
        if (strlen($footer) !== self::FOOTER_BYTES || ! str_starts_with($footer, self::FOOTER_MAGIC)) {
            return ['intact' => false, 'signature_ok' => null, 'sha256' => null];
        }
        $digest = substr($footer, 4, 32);
        $signature = substr($footer, 36, 64);

        rewind($in);
        $hash = hash_init('sha256');
        $remaining = $size - self::FOOTER_BYTES;
        while ($remaining > 0) {
            $chunk = fread($in, min(self::CHUNK_SIZE, $remaining));
            if ($chunk === false || $chunk === '') {
                return ['intact' => false, 'signature_ok' => null, 'sha256' => null];
            }
            hash_update($hash, $chunk);
            $remaining -= strlen($chunk);
        }

        $actual = hash_final($hash, true);
        $intact = hash_equals($digest, $actual);
        $signatureOk = null;

        if ($intact && $signingPublicKeys !== null) {
            $signatureOk = false;
            foreach (self::splitKeys($signingPublicKeys) as $public) {
                $publicKey = base64_decode($public, true);
                if ($publicKey !== false && strlen($publicKey) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
                    && sodium_crypto_sign_verify_detached($signature, self::signedMessage($context, $digest), $publicKey)) {
                    $signatureOk = true;
                    break;
                }
            }
        }

        return ['intact' => $intact, 'signature_ok' => $signatureOk, 'sha256' => bin2hex($actual)];
    }

    /**
     * The key ids (hex) of the recipients an encrypted object was sealed to.
     *
     * @param  resource  $in
     * @return list<string>
     */
    public static function recipientKeyIds($in): array
    {
        rewind($in);
        [$ids] = self::readHeader($in, null);

        return $ids;
    }

    /**
     * Decrypts with ONE offline recipient key pair. The object's signature is
     * checked first against $signingPublicKeys; pass null only for an
     * emergency recovery where the signing public key is truly unavailable
     * (the encryption itself is still authenticated, but who wrote the object
     * is then not proven).
     *
     * @param  resource  $in  a seekable stream
     * @param  resource  $out
     * @param  list<string>|string|null  $signingPublicKeys
     * @return int plaintext bytes
     */
    public static function decryptStream($in, $out, string $keyPairBase64, string $context, array|string|null $signingPublicKeys): int
    {
        $pair = self::decodePair($keyPairBase64);

        $check = self::verifyStream($in, $signingPublicKeys, $context);
        if (! $check['intact']) {
            throw new BackupException('The encrypted backup is truncated, corrupted or has been tampered with (its checksum does not match).');
        }
        if ($signingPublicKeys !== null && $check['signature_ok'] !== true) {
            throw new BackupException('The signature of this backup does not verify: it was not written by the Deendoon backup signing key, or it belongs to a different file/context. It was NOT decrypted.');
        }

        $bodyEnd = self::sizeOf($in) - self::FOOTER_BYTES;
        rewind($in);
        [, $streamKey, $streamHeader] = self::readHeader($in, $pair);

        $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull($streamHeader, $streamKey);
        sodium_memzero($streamKey);

        $total = 0;
        $sawFinal = false;
        while (ftell($in) < $bodyEnd) {
            if ($sawFinal) {
                throw new BackupException('The encrypted backup has unexpected data after its end marker.');
            }

            $lengthBytes = (string) fread($in, 4);
            if (strlen($lengthBytes) !== 4) {
                throw new BackupException('The encrypted backup is truncated.');
            }
            $chunkLength = unpack('N', $lengthBytes)[1];
            if ($chunkLength > self::CHUNK_SIZE + 64 || ftell($in) + $chunkLength > $bodyEnd) {
                throw new BackupException('The encrypted backup is truncated or corrupted (bad chunk length).');
            }

            $cipher = $chunkLength === 0 ? '' : (string) fread($in, $chunkLength);
            if (strlen($cipher) !== $chunkLength) {
                throw new BackupException('The encrypted backup is truncated.');
            }

            $pulled = sodium_crypto_secretstream_xchacha20poly1305_pull($state, $cipher, $context);
            if ($pulled === false) {
                throw new BackupException('The encrypted backup is corrupted, has been tampered with, or belongs to a different file.');
            }

            [$plain, $tag] = $pulled;
            if ($plain !== '' && fwrite($out, $plain) !== strlen($plain)) {
                throw new BackupException('Could not write the decrypted output (disk full?).');
            }
            $total += strlen($plain);
            $sawFinal = $tag === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL;
        }

        if (! $sawFinal) {
            throw new BackupException('The encrypted backup is truncated (no end marker).');
        }

        return $total;
    }

    /**
     * @param  list<string>|string|null  $signingPublicKeys
     */
    public static function decryptFile(string $inputPath, string $outputPath, string $keyPairBase64, string $context, array|string|null $signingPublicKeys): int
    {
        $in = fopen($inputPath, 'rb');
        $out = fopen($outputPath, 'wb');
        if ($in === false || $out === false) {
            throw new BackupException('Could not open the files needed for decryption.');
        }

        try {
            return self::decryptStream($in, $out, $keyPairBase64, $context, $signingPublicKeys);
        } finally {
            fclose($in);
            fclose($out);
        }
    }

    /**
     * Parses the header. With a key pair it also opens that recipient's sealed
     * key.
     *
     * @param  resource  $in
     * @return array{0: list<string>, 1: string|null, 2: string|null} key ids, stream key, stream header
     */
    private static function readHeader($in, ?string $pair): array
    {
        if (fread($in, strlen(self::MAGIC)) !== self::MAGIC) {
            throw new BackupException('This is not a Deendoon encrypted backup (bad header).');
        }

        $count = unpack('C', (string) fread($in, 1) ?: "\0")[1];
        if ($count < 1 || $count > 8) {
            throw new BackupException('The encrypted backup has an invalid header.');
        }

        $ids = [];
        $sealedFor = [];
        for ($i = 0; $i < $count; $i++) {
            $id = (string) fread($in, self::KEY_ID_BYTES);
            $lengthBytes = (string) fread($in, 2);
            if (strlen($id) !== self::KEY_ID_BYTES || strlen($lengthBytes) !== 2) {
                throw new BackupException('The encrypted backup is truncated (incomplete header).');
            }
            $length = unpack('n', $lengthBytes)[1];
            $sealed = $length > 0 ? (string) fread($in, $length) : '';
            if ($length === 0 || strlen($sealed) !== $length) {
                throw new BackupException('The encrypted backup is truncated (incomplete header).');
            }
            $ids[] = bin2hex($id);
            $sealedFor[bin2hex($id)] = $sealed;
        }

        $streamHeader = (string) fread($in, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES);
        if (strlen($streamHeader) !== SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES) {
            throw new BackupException('The encrypted backup is truncated (incomplete header).');
        }

        if ($pair === null) {
            return [$ids, null, $streamHeader];
        }

        $myId = substr(hash('sha256', sodium_crypto_box_publickey($pair)), 0, self::KEY_ID_BYTES * 2);
        if (! isset($sealedFor[$myId])) {
            throw new BackupException(sprintf(
                'This secret key (id %s) is not a recipient of this backup. It can be opened only by the key(s): %s.',
                $myId,
                implode(', ', $ids),
            ));
        }

        $streamKey = sodium_crypto_box_seal_open($sealedFor[$myId], $pair);
        if ($streamKey === false) {
            throw new BackupException('Wrong secret key for this backup (could not open its key envelope).');
        }

        return [$ids, $streamKey, $streamHeader];
    }

    private static function signedMessage(string $context, string $digest): string
    {
        return 'DDBK2-FOOTER'."\0".$context."\0".$digest;
    }

    /**
     * @param  resource  $stream
     */
    private static function sizeOf($stream): int
    {
        $stat = fstat($stream);

        return (int) ($stat['size'] ?? 0);
    }

    /**
     * @param  list<string>|string  $keys
     * @return list<string>
     */
    private static function splitKeys(array|string $keys): array
    {
        $list = is_array($keys) ? $keys : explode(',', $keys);

        return array_values(array_filter(array_map('trim', $list), fn (string $k) => $k !== ''));
    }

    private static function decodePublicKey(string $publicKeyBase64): string
    {
        $key = base64_decode(trim($publicKeyBase64), true);
        if ($key === false || strlen($key) !== SODIUM_CRYPTO_BOX_PUBLICKEYBYTES) {
            throw new BackupException('A backup encryption public key is missing or invalid (generate keys with `php artisan backup:keygen`).');
        }

        return $key;
    }

    private static function decodePair(string $keyPairBase64): string
    {
        $pair = base64_decode(trim($keyPairBase64), true);
        if ($pair === false || strlen($pair) !== SODIUM_CRYPTO_BOX_KEYPAIRBYTES) {
            throw new BackupException('The secret key is not a valid Deendoon backup key pair.');
        }

        return $pair;
    }

    private static function decodeSigningSecret(string $signingSecretBase64): string
    {
        $secret = base64_decode(trim($signingSecretBase64), true);
        if ($secret === false || strlen($secret) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            throw new BackupException('BACKUP_SIGNING_SECRET_KEY is missing or invalid (generate it with `php artisan backup:keygen`).');
        }

        return $secret;
    }
}
