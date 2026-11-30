<?php
/**
 * Тесты для includes/crypto.php — шифрование паролей MPD (P0-3 / P2-3).
 *
 * Проверяют AES-256-GCM round-trip, детекцию tamper-а, префикс формата и
 * legacy-fallback plaintext, который держит существующие источники рабочими
 * до пересохранения через админку.
 */

declare(strict_types=1);

namespace MusicPlayer\Tests\Unit;

use PHPUnit\Framework\TestCase;

include_once __DIR__ . '/../bootstrap.php';

class CryptoTest extends TestCase
{
    public function testEncryptProducesGcm1Envelope(): void
    {
        $blob = mpd_encrypt('s3cret-pwd');
        $this->assertNotNull($blob);
        $this->assertStringStartsWith('gcm1:', $blob);
    }

    public function testRoundTripPreservesPlaintext(): void
    {
        $cases = ['', 'a', 'short', 'P@ssw0rd!', str_repeat('x', 100), 'пароль-unicode'];
        foreach ($cases as $plain) {
            if ($plain === '') {
                $this->assertNull(mpd_encrypt('')); // empty input → null
                continue;
            }
            $blob = mpd_encrypt($plain);
            $this->assertNotNull($blob, "encrypt failed for: $plain");
            $dec = mpd_decrypt($blob);
            $this->assertSame($plain, $dec, "round-trip mismatch for: $plain");
        }
    }

    public function testEachEncryptionProducesDifferentCiphertext(): void
    {
        // Fresh IV per call → ciphertexts must differ even for same plaintext.
        $a = mpd_encrypt('same-password');
        $b = mpd_encrypt('same-password');
        $this->assertNotEquals($a, $b);
        $this->assertSame('same-password', mpd_decrypt($a));
        $this->assertSame('same-password', mpd_decrypt($b));
    }

    public function testDecryptNullAndEmpty(): void
    {
        $this->assertNull(mpd_decrypt(null));
        $this->assertNull(mpd_decrypt(''));
    }

    public function testTamperedTagFailsAuth(): void
    {
        $blob = mpd_encrypt('secret');
        $this->assertNotNull($blob);
        // Flip a byte in the base64 payload to corrupt the auth tag.
        $payload = substr($blob, 5);
        $raw = base64_decode($payload, true);
        $this->assertNotFalse($raw);
        $tampered = $raw;
        $tampered[strlen($tampered) - 1] = chr((ord($tampered[strlen($tampered) - 1]) ^ 0xFF));
        $badBlob = 'gcm1:' . base64_encode($tampered);
        $this->assertNull(mpd_decrypt($badBlob));
    }

    public function testGarbageInputReturnsNull(): void
    {
        $this->assertNull(mpd_decrypt('gcm1:not-valid-base64!!!'));
        $this->assertNull(mpd_decrypt('gcm1:' . base64_encode(str_repeat('x', 5)))); // too short for IV+tag
    }

    public function testLegacyPlaintextFallback(): void
    {
        // A value that is not in gcm1: format is treated as legacy plaintext.
        $this->assertSame('old-plain-password', mpd_decrypt('old-plain-password'));
    }

    public function testIsEncryptedDetection(): void
    {
        $this->assertFalse(mpd_password_is_encrypted(null));
        $this->assertFalse(mpd_password_is_encrypted(''));
        $this->assertFalse(mpd_password_is_encrypted('plain'));
        $blob = mpd_encrypt('x');
        $this->assertTrue(mpd_password_is_encrypted($blob));
    }
}
