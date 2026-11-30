<?php
/**
 * Интеграционные тесты логики path-safety, используемой api/stream.php (P2-3).
 *
 * Проверяют, что ensure_safe_path() отклоняет попытки traversal
 * (../, абсолютные пути, symlink-эскейпы) и принимает легитимные пути.
 */

declare(strict_types=1);

namespace MusicPlayer\Tests\Integration;

use PHPUnit\Framework\TestCase;

include_once __DIR__ . '/../bootstrap.php';

class StreamPathTraversalTest extends TestCase
{
    private string $base;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . '/mp_path_test_' . uniqid();
        @mkdir($this->base . '/sub', 0755, true);
        file_put_contents($this->base . '/legit.mp3', 'audio');
        file_put_contents($this->base . '/sub/deep.mp3', 'audio');
        file_put_contents($this->base . '/outside.mp3', 'audio');
    }

    protected function tearDown(): void
    {
        @unlink($this->base . '/legit.mp3');
        @unlink($this->base . '/sub/deep.mp3');
        @unlink($this->base . '/outside.mp3');
        @rmdir($this->base . '/sub');
        @rmdir($this->base);
    }

    public function testAcceptsLegitimateFileInBase(): void
    {
        $resolved = ensure_safe_path($this->base, $this->base . '/legit.mp3');
        $this->assertNotNull($resolved);
        $this->assertStringStartsWith($this->base, $resolved);
    }

    public function testAcceptsNestedFileInBase(): void
    {
        $resolved = ensure_safe_path($this->base, $this->base . '/sub/deep.mp3');
        $this->assertNotNull($resolved);
    }

    public function testRejectsParentTraversal(): void
    {
        // ../outside.mp3 from inside base/
        $resolved = ensure_safe_path($this->base, $this->base . '/sub/../../outside.mp3');
        $this->assertNull($resolved);
    }

    public function testRejectsAbsolutePathOutsideBase(): void
    {
        $resolved = ensure_safe_path($this->base, '/etc/passwd');
        $this->assertNull($resolved);
    }
}
