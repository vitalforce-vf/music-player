<?php
/**
 * Тесты для includes/csrf.php (P1-3 / P2-3).
 *
 * Проверяют генерацию токена, верификацию через hash_equals и критический
 * фикс P1-3: токены НИКОГДА не принимаются из $_GET.
 */

declare(strict_types=1);

namespace MusicPlayer\Tests\Unit;

use PHPUnit\Framework\TestCase;

include_once __DIR__ . '/../bootstrap.php';

class CsrfTest extends TestCase
{
    protected function setUp(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
        @session_start();
        $_SESSION = [];
        $_POST = [];
        $_GET  = [];
        $_SERVER['REQUEST_METHOD'] = 'POST';
    }

    protected function tearDown(): void
    {
        $_POST = [];
        $_GET  = [];
        session_destroy();
    }

    public function testGenerateReturnsHexToken(): void
    {
        $tok = Csrf::generate();
        $this->assertSame(64, strlen($tok)); // bin2hex(random_bytes(32))
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $tok);
    }

    public function testGenerateIsStableWithinSession(): void
    {
        $a = Csrf::generate();
        $b = Csrf::generate();
        $this->assertSame($a, $b);
    }

    public function testVerifyAcceptsExplicitToken(): void
    {
        $_SESSION[Csrf::TOKEN_KEY] = 'known-token';
        $this->assertTrue(Csrf::verify('known-token'));
    }

    public function testVerifyRejectsWrongToken(): void
    {
        $_SESSION[Csrf::TOKEN_KEY] = 'known-token';
        $this->assertFalse(Csrf::verify('wrong'));
    }

    public function testVerifyRejectsEmptyToken(): void
    {
        $_SESSION[Csrf::TOKEN_KEY] = 'known-token';
        $this->assertFalse(Csrf::verify(''));
        $this->assertFalse(Csrf::verify(null));
    }

    public function testVerifyAcceptsPostBodyToken(): void
    {
        $_SESSION[Csrf::TOKEN_KEY] = 'post-token';
        $_POST[Csrf::FIELD_NAME] = 'post-token';
        $this->assertTrue(Csrf::verify());
    }

    public function testVerifyAcceptsHeaderToken(): void
    {
        $_SESSION[Csrf::TOKEN_KEY] = 'header-token';
        $_SERVER['HTTP_X_CSRF_TOKEN'] = 'header-token';
        $this->assertTrue(Csrf::verify());
        unset($_SERVER['HTTP_X_CSRF_TOKEN']);
    }

    /**
     * The critical P1-3 assertion: a token supplied via $_GET MUST be rejected
     * even if it matches the session token, so it cannot leak via Referer /
     * browser history / proxy logs.
     */
    public function testVerifyRejectsGetToken(): void
    {
        $_SESSION[Csrf::TOKEN_KEY] = 'get-token';
        $_GET[Csrf::FIELD_NAME] = 'get-token';
        $this->assertFalse(Csrf::verify());
    }

    public function testVerifyPrefersPostOverHeader(): void
    {
        $_SESSION[Csrf::TOKEN_KEY] = 'real';
        $_POST[Csrf::FIELD_NAME] = 'real';
        $_SERVER['HTTP_X_CSRF_TOKEN'] = 'wrong';
        $this->assertTrue(Csrf::verify());
        unset($_SERVER['HTTP_X_CSRF_TOKEN']);
    }

    public function testFieldReturnsHiddenInput(): void
    {
        $html = Csrf::field();
        $this->assertStringContainsString('<input type="hidden"', $html);
        $this->assertStringContainsString('name="_csrf"', $html);
        $this->assertStringContainsString('value="', $html);
    }

    public function testMetaReturnsMetaTag(): void
    {
        $html = Csrf::meta();
        $this->assertStringContainsString('<meta name="csrf-token"', $html);
        $this->assertStringContainsString('content="', $html);
    }
}
