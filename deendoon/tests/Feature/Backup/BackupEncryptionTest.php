<?php

namespace Tests\Feature\Backup;

use App\Services\Backup\BackupEncryption;
use App\Services\Backup\BackupException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The envelope encryption + signing used for every object in the backup
 * bucket: correct round trips at every size boundary with two recipients, and
 * every way a backup can go wrong (wrong key, bit flip, truncation, reordering,
 * forgery, re-labelling, garbage) is detected rather than restored.
 */
class BackupEncryptionTest extends TestCase
{
    /** @var array{public: string, secret: string} */
    private array $primary;

    /** @var array{public: string, secret: string} */
    private array $secondary;

    /** @var array{public: string, secret: string} */
    private array $signing;

    protected function setUp(): void
    {
        parent::setUp();
        $this->primary = BackupEncryption::generateKeyPair();
        $this->secondary = BackupEncryption::generateKeyPair();
        $this->signing = BackupEncryption::generateSigningKeyPair();
    }

    private function encrypt(string $plain, string $context = 'ctx', ?array $recipients = null, ?string $signingSecret = null): string
    {
        $in = fopen('php://temp', 'w+b');
        fwrite($in, $plain);
        rewind($in);
        $out = fopen('php://temp', 'w+b');

        BackupEncryption::encryptStream($in, $out, $recipients ?? [$this->primary['public'], $this->secondary['public']], $signingSecret ?? $this->signing['secret'], $context);
        rewind($out);

        return (string) stream_get_contents($out);
    }

    private function decrypt(string $encrypted, ?string $pair = null, string $context = 'ctx', array|string|null $verify = 'default'): string
    {
        $in = fopen('php://temp', 'w+b');
        fwrite($in, $encrypted);
        rewind($in);
        $out = fopen('php://temp', 'w+b');

        BackupEncryption::decryptStream($in, $out, $pair ?? $this->primary['secret'], $context, $verify === 'default' ? [$this->signing['public']] : $verify);
        rewind($out);

        return (string) stream_get_contents($out);
    }

    /** @return array<string, array{int}> */
    public static function sizes(): array
    {
        return [
            'empty' => [0],
            'one byte' => [1],
            'small' => [1000],
            'one chunk less one' => [1_048_575],
            'exactly one chunk' => [1_048_576],
            'one chunk plus one' => [1_048_577],
            'several chunks' => [3 * 1_048_576 + 12_345],
        ];
    }

    #[DataProvider('sizes')]
    public function test_every_size_round_trips_for_each_of_the_two_recipients(int $size): void
    {
        $plain = $size === 0 ? '' : random_bytes($size);

        $encrypted = $this->encrypt($plain);

        $this->assertSame($plain, $this->decrypt($encrypted, $this->primary['secret']));
        $this->assertSame($plain, $this->decrypt($encrypted, $this->secondary['secret']));
    }

    public function test_the_output_is_not_readable_and_differs_every_time_because_each_object_has_its_own_key(): void
    {
        $plain = str_repeat('customer receipt ', 100);

        $one = $this->encrypt($plain);
        $two = $this->encrypt($plain);

        $this->assertStringNotContainsString('customer receipt', $one);
        $this->assertNotSame($one, $two, 'a random per-object key and nonce');
        $this->assertNotSame(hash('sha256', $one), hash('sha256', $two));
    }

    public function test_the_header_names_the_recipient_key_ids_only(): void
    {
        $encrypted = $this->encrypt('data');
        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, $encrypted);

        $ids = BackupEncryption::recipientKeyIds($stream);

        $this->assertSame([
            substr(BackupEncryption::fingerprint($this->primary['public']), 0, 16),
            substr(BackupEncryption::fingerprint($this->secondary['public']), 0, 16),
        ], $ids);
        $this->assertSame(16, strlen($ids[0]));
        $this->assertSame(BackupEncryption::fingerprint($this->primary['public']), BackupEncryption::keyIdOfPair($this->primary['secret']));
    }

    public function test_a_key_that_is_not_a_recipient_is_refused_and_told_which_keys_can_open_it(): void
    {
        $encrypted = $this->encrypt('data');
        $stranger = BackupEncryption::generateKeyPair();

        try {
            $this->decrypt($encrypted, $stranger['secret']);
            $this->fail('A stranger must not be able to decrypt');
        } catch (BackupException $e) {
            $this->assertStringContainsString('not a recipient', $e->getMessage());
            $this->assertStringContainsString(BackupEncryption::fingerprint($this->primary['public']), $e->getMessage());
            $this->assertStringNotContainsString($stranger['secret'], $e->getMessage());
        }
    }

    public function test_the_signing_secret_cannot_decrypt_anything(): void
    {
        $encrypted = $this->encrypt('data');

        $this->expectException(BackupException::class);

        // What a compromised server has: the signing secret and the PUBLIC recovery keys.
        $this->decrypt($encrypted, $this->signing['secret'], verify: null);
    }

    public function test_a_flipped_bit_anywhere_in_the_body_is_detected(): void
    {
        $encrypted = $this->encrypt(random_bytes(5000));

        foreach ([10, 60, 130, 1000, strlen($encrypted) - 120] as $offset) {
            $damaged = $encrypted;
            $damaged[$offset] = chr(ord($damaged[$offset]) ^ 0x01);

            try {
                $this->decrypt($damaged);
                $this->fail("A flipped bit at {$offset} must be detected");
            } catch (BackupException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_every_kind_of_truncation_is_detected(): void
    {
        $encrypted = $this->encrypt(random_bytes(3000));

        foreach ([0, 3, 5, 20, 100, strlen($encrypted) - 100, strlen($encrypted) - 1] as $cut) {
            try {
                $this->decrypt(substr($encrypted, 0, $cut));
                $this->fail("Truncation at {$cut} must be detected");
            } catch (BackupException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_garbage_is_rejected(): void
    {
        $this->expectException(BackupException::class);

        $this->decrypt(random_bytes(500));
    }

    public function test_the_verify_step_needs_no_private_key_and_reports_integrity_and_signature(): void
    {
        $encrypted = $this->encrypt('data');
        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, $encrypted);

        $this->assertSame(['intact' => true, 'signature_ok' => true, 'sha256' => hash('sha256', substr($encrypted, 0, -100))], BackupEncryption::verifyStream($stream, [$this->signing['public']], 'ctx'));

        $other = BackupEncryption::generateSigningKeyPair();
        $this->assertFalse(BackupEncryption::verifyStream($stream, [$other['public']], 'ctx')['signature_ok']);
        $this->assertNull(BackupEncryption::verifyStream($stream, null, 'ctx')['signature_ok'], 'not checked without a key');
    }

    public function test_an_object_signed_by_someone_else_is_refused(): void
    {
        $attacker = BackupEncryption::generateSigningKeyPair();
        $forged = $this->encrypt('forged', signingSecret: $attacker['secret']);

        $this->expectException(BackupException::class);
        $this->expectExceptionMessage('signature');

        $this->decrypt($forged);
    }

    public function test_re_hashing_a_tampered_object_does_not_help_without_the_signing_key(): void
    {
        $encrypted = $this->encrypt(random_bytes(2000));
        $body = substr($encrypted, 0, -100);
        $body[200] = chr(ord($body[200]) ^ 0x01);
        // The attacker recomputes the hash but cannot produce the signature.
        $footer = 'DDSG'.hash('sha256', $body, true).substr($encrypted, -64);

        $this->expectException(BackupException::class);
        $this->expectExceptionMessage('signature');

        $this->decrypt($body.$footer);
    }

    public function test_a_valid_object_presented_for_another_context_is_refused(): void
    {
        $encrypted = $this->encrypt('data', 'documents/T/receipts/A.pdf');

        $this->assertSame('data', $this->decrypt($encrypted, context: 'documents/T/receipts/A.pdf'));

        $this->expectException(BackupException::class);
        $this->decrypt($encrypted, context: 'documents/T/receipts/B.pdf');
    }

    public function test_the_context_is_also_bound_inside_the_encrypted_chunks(): void
    {
        $encrypted = $this->encrypt('data', 'A');

        // Even with the signature check switched off (emergency mode), another context cannot decrypt.
        $this->expectException(BackupException::class);
        $this->expectExceptionMessage('different file');

        $this->decrypt($encrypted, context: 'B', verify: null);
    }

    public function test_reordered_chunks_are_detected_even_when_the_footer_is_valid(): void
    {
        $plain = random_bytes(3 * 1_048_576 + 10);
        $encrypted = $this->encrypt($plain);

        $headerLength = 5 + 1 + 2 * (8 + 2 + 80) + 24;
        $body = substr($encrypted, 0, -100);
        $offset = $headerLength;
        $chunks = [];
        while ($offset < strlen($body)) {
            $length = unpack('N', substr($body, $offset, 4))[1];
            $chunks[] = substr($body, $offset, 4 + $length);
            $offset += 4 + $length;
        }
        $this->assertGreaterThanOrEqual(4, count($chunks));

        [$chunks[0], $chunks[1]] = [$chunks[1], $chunks[0]];
        $reordered = substr($body, 0, $headerLength).implode('', $chunks);
        // The server's own signing key would sign this too, so only the stream layer can catch it.
        $digest = hash('sha256', $reordered, true);
        $footer = 'DDSG'.$digest.sodium_crypto_sign_detached("DDBK2-FOOTER\0ctx\0".$digest, base64_decode($this->signing['secret']));

        $this->expectException(BackupException::class);
        $this->expectExceptionMessage('corrupted');

        $this->decrypt($reordered.$footer);
    }

    public function test_the_signing_key_rotation_list_still_verifies_older_objects(): void
    {
        $older = BackupEncryption::generateSigningKeyPair();
        $encrypted = $this->encrypt('old object', signingSecret: $older['secret']);

        // After rotating the signing key, both public keys are kept for verification.
        $this->assertSame('old object', $this->decrypt($encrypted, verify: [$this->signing['public'], $older['public']]));
        $this->assertSame('old object', $this->decrypt($encrypted, verify: $this->signing['public'].','.$older['public']));
    }

    public function test_emergency_decryption_without_a_signing_key_still_authenticates_the_content(): void
    {
        $encrypted = $this->encrypt('data');

        $this->assertSame('data', $this->decrypt($encrypted, verify: null));

        $damaged = $encrypted;
        $damaged[80] = chr(ord($damaged[80]) ^ 0x01);
        $this->expectException(BackupException::class);
        $this->decrypt($damaged, verify: null);
    }

    public function test_the_signing_public_key_derives_from_the_secret(): void
    {
        $this->assertSame($this->signing['public'], BackupEncryption::signingPublicFromSecret($this->signing['secret']));
    }

    public function test_invalid_keys_are_rejected_with_clear_messages(): void
    {
        foreach ([
            fn () => BackupEncryption::fingerprint('not-a-key'),
            fn () => $this->encrypt('x', recipients: ['bad']),
            fn () => $this->encrypt('x', recipients: []),
            fn () => $this->encrypt('x', signingSecret: 'bad'),
            fn () => $this->decrypt($this->encrypt('x'), 'bad'),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('An invalid key must be rejected');
            } catch (BackupException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
    }

    public function test_generated_key_pairs_have_the_expected_shape(): void
    {
        $this->assertSame(32, strlen((string) base64_decode($this->primary['public'])));
        $this->assertSame(64, strlen((string) base64_decode($this->primary['secret'])));
        $this->assertSame(32, strlen((string) base64_decode($this->signing['public'])));
        $this->assertSame(64, strlen((string) base64_decode($this->signing['secret'])));
        $this->assertNotSame($this->primary['public'], $this->secondary['public']);
    }

    public function test_file_helpers_round_trip_on_disk(): void
    {
        $in = tempnam(sys_get_temp_dir(), 'ddbk');
        $enc = tempnam(sys_get_temp_dir(), 'ddbk');
        $out = tempnam(sys_get_temp_dir(), 'ddbk');
        file_put_contents($in, 'a database dump');

        try {
            $result = BackupEncryption::encryptFile($in, $enc, [$this->primary['public'], $this->secondary['public']], $this->signing['secret'], 'database');
            $this->assertSame(15, $result['plain_bytes']);
            $this->assertSame(filesize($enc), $result['stored_bytes']);
            $this->assertSame(hash('sha256', substr((string) file_get_contents($enc), 0, -100)), $result['sha256'], 'the digest the signature covers');

            $bytes = BackupEncryption::decryptFile($enc, $out, $this->secondary['secret'], 'database', [$this->signing['public']]);

            $this->assertSame(15, $bytes);
            $this->assertSame('a database dump', file_get_contents($out));
        } finally {
            @unlink($in);
            @unlink($enc);
            @unlink($out);
        }
    }
}
