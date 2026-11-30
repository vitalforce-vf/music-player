<?php
/**
 * Тесты для includes/functions.php (P2-3).
 */

declare(strict_types=1);

namespace MusicPlayer\Tests\Unit;

use PHPUnit\Framework\TestCase;

include_once __DIR__ . '/../bootstrap.php';

class FunctionsTest extends TestCase
{
    public function testFormatDurationNullReturnsPlaceholder(): void
    {
        $this->assertSame('--:--', format_duration(null));
        $this->assertSame('--:--', format_duration(0));
        $this->assertSame('--:--', format_duration(-1));
    }

    public function testFormatDurationSeconds(): void
    {
        $this->assertSame('0:05', format_duration(5));
        $this->assertSame('1:00', format_duration(60));
        $this->assertSame('4:35', format_duration(275));
    }

    public function testFormatDurationHours(): void
    {
        $this->assertSame('1:00:00', format_duration(3600));
        $this->assertSame('1:30:45', format_duration(3600 + 1800 + 45));
    }

    public function testFormatDurationFloatRounds(): void
    {
        $this->assertSame('0:04', format_duration(3.7));
        $this->assertSame('0:05', format_duration(4.5));
    }

    public function testFormatBytes(): void
    {
        $this->assertSame('', format_bytes(null));
        $this->assertSame('0 B', format_bytes(0));
        $this->assertSame('500 B', format_bytes(500));
        $this->assertSame('1.0 KB', format_bytes(1024));
        $this->assertSame('1.0 MB', format_bytes(1024 * 1024));
        $this->assertSame('1.5 MB', format_bytes(1024 * 1024 * 1.5));
    }

    public function testIsSupportedAudio(): void
    {
        $this->assertTrue(is_supported_audio('song.mp3'));
        $this->assertTrue(is_supported_audio('SONG.FLAC'));
        $this->assertTrue(is_supported_audio('track.m4a'));
        $this->assertFalse(is_supported_audio('readme.txt'));
        $this->assertFalse(is_supported_audio('video.mp4'));
        $this->assertFalse(is_supported_audio('noext'));
    }

    public function testRandomPasswordLengthAndCharset(): void
    {
        $pwd = random_password(20);
        $this->assertSame(20, strlen($pwd));
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9!@#$%^&*()\-_=+]+$/', $pwd);
        // Two calls must differ.
        $this->assertNotEquals($pwd, random_password(20));
    }
}
