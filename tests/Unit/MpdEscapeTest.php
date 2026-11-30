<?php
/**
 * Тесты для includes/mpd.php — mpd_escape / mpd_quote (P1-5 / P2-3).
 *
 * Проверяют правила экранирования MPD-протокола: экранируются только обратный
 * слеш и двойная кавычка, ничего больше. addslashes() переэкранировал бы
 * одинарные кавычки и NUL — это баг, который фиксит эта функция.
 */

declare(strict_types=1);

namespace MusicPlayer\Tests\Unit;

use PHPUnit\Framework\TestCase;

include_once __DIR__ . '/../bootstrap.php';

class MpdEscapeTest extends TestCase
{
    public function testNoSpecialChars(): void
    {
        $this->assertSame('plain/path.mp3', mpd_escape('plain/path.mp3'));
    }

    public function testEscapesBackslash(): void
    {
        $this->assertSame('a\\\\b', mpd_escape('a\\b'));
    }

    public function testEscapesDoubleQuote(): void
    {
        $this->assertSame('a\\"b', mpd_escape('a"b'));
    }

    public function testDoesNotEscapeSingleQuote(): void
    {
        // addslashes() would turn this into a\'b — mpd_escape must NOT.
        $this->assertSame("a'b", mpd_escape("a'b"));
    }

    public function testDoesNotEscapeNul(): void
    {
        // addslashes() would turn \0 into \\0 — mpd_escape must NOT.
        $this->assertSame("a\0b", mpd_escape("a\0b"));
    }

    public function testBackslashBeforeQuoteIsEscapedInOrder(): void
    {
        // The critical injection case: a path containing \" — must produce
        // \\\" so the receiver unescapes to \" and not to a premature close.
        $this->assertSame('\\\\"', mpd_escape('\\"'));
    }

    public function testQuoteWrapsInDoubleQuotes(): void
    {
        $this->assertSame('"hello"', mpd_quote('hello'));
        $this->assertSame('"a\\"b"', mpd_quote('a"b'));
    }

    public function testRealisticFilenames(): void
    {
        $cases = [
            'Artist - Song.mp3',
            'C:\\Music\\track.flac' => 'C:\\\\Music\\\\track.flac',
            'Track (feat. "X").mp3' => 'Track (feat. \\"X\\").mp3',
            '阿尔卑斯.mp3',           // unicode passes through
        ];
        // The first entry is a plain no-op.
        $this->assertSame('Artist - Song.mp3', mpd_escape('Artist - Song.mp3'));
        $this->assertSame('C:\\\\Music\\\\track.flac', mpd_escape('C:\\Music\\track.flac'));
        $this->assertSame('Track (feat. \\"X\\").mp3', mpd_escape('Track (feat. "X").mp3'));
        $this->assertSame('阿尔卑斯.mp3', mpd_escape('阿尔卑斯.mp3'));
    }
}
