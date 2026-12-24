<?php

declare(strict_types=1);

namespace MxPackages\Tests\Http;

use MxPackages\Http\Downloader;
use MxPackages\Mirror\HttpPackageMirror;
use MxPackages\Mirror\LocalPackageMirror;
use PHPUnit\Framework\TestCase;

/**
 * Настоящий HTTP через встроенный сервер PHP: коды ответа и basic auth.
 */
final class DownloaderTest extends TestCase
{
    /** @var resource|null */
    private static $server;

    /** @var string */
    private static $base;

    /** @var string */
    private $dir;

    public static function setUpBeforeClass(): void
    {
        $port = random_int(20000, 40000);
        self::$base = "http://127.0.0.1:{$port}";
        $command = [PHP_BINARY, '-S', "127.0.0.1:{$port}", __DIR__ . '/server.php'];
        self::$server = proc_open($command, [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) {
            usleep(100000);
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (is_resource(self::$server)) {
            proc_terminate(self::$server);
            proc_close(self::$server);
        }
    }

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/mxp-http-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    public function testDownloadWithAuth(): void
    {
        $target = $this->dir . '/a.transport.zip';

        self::assertNull((new Downloader(30, true))->download(self::$base . '/pkg/a.transport.zip', $target, 'user:secret'));
        self::assertSame('архив a.transport.zip', file_get_contents($target));
    }

    public function testUnauthorizedIsAnErrorAndLeavesNoFile(): void
    {
        $target = $this->dir . '/a.transport.zip';
        $error = (new Downloader(30, true))->download(self::$base . '/pkg/a.transport.zip', $target, 'user:wrong');

        self::assertNotNull($error);
        self::assertStringContainsString('401', $error);
        self::assertFileDoesNotExist($target);
        self::assertFileDoesNotExist($target . '.part');
    }

    public function testNotFoundAndEmptyAreErrors(): void
    {
        $downloader = new Downloader(30, true);

        self::assertStringContainsString('404', (string) $downloader->download(self::$base . '/open/x', $this->dir . '/x'));
        self::assertNotNull($downloader->download(self::$base . '/open/empty.transport.zip', $this->dir . '/e'));
    }

    public function testMirrorFetchesIntoCacheAndReusesIt(): void
    {
        $mirror = new HttpPackageMirror(self::$base . '/pkg', new LocalPackageMirror($this->dir), new Downloader(30, true), 'user:secret');
        $sha = hash('sha256', 'архив b.transport.zip');

        $path = $mirror->fetch('b.transport.zip', $sha);

        self::assertSame($this->dir . '/b.transport.zip', $path);
        self::assertSame($sha, hash_file('sha256', (string) $path));
        self::assertStringNotContainsString('secret', $mirror->describe());
    }

    public function testMirrorReportsAuthFailure(): void
    {
        $mirror = new HttpPackageMirror(self::$base . '/pkg/', new LocalPackageMirror($this->dir), new Downloader(30, true));

        self::assertNull($mirror->fetch('b.transport.zip', ''));
        self::assertStringContainsString('401', $mirror->lastError());
        self::assertFalse($mirror->put(__FILE__, 'b.transport.zip', '')['success']);
    }

    public function testRedirectToAnotherHostDoesNotGetPassword(): void
    {
        $other = str_replace('127.0.0.1', 'localhost', self::$base);
        self::assertNotSame(self::$base, $other);
        $error = (new Downloader(30, true))->download(
            self::$base . '/redirect/' . rawurlencode($other . '/pkg/a.transport.zip'),
            $this->dir . '/a',
            'user:secret'
        );

        self::assertStringContainsString('401', (string) $error);
        self::assertFileDoesNotExist($this->dir . '/a');
    }

    public function testPlainHttpNeedsConsent(): void
    {
        self::assertStringContainsString('allow_http', (string) (new Downloader())->download(self::$base . '/open/a.transport.zip', $this->dir . '/a'));
        self::assertNotNull((new Downloader(30, true))->download(self::$base . '/redirect/' . rawurlencode('file:///etc/hostname'), $this->dir . '/a'));
    }

    public function testTruncatedAndTooBigAnswersAreErrors(): void
    {
        self::assertNotNull((new Downloader(5, true))->download(self::$base . '/open/truncated.transport.zip', $this->dir . '/t'));
        self::assertNotNull((new Downloader(30, true, 1000))->download(self::$base . '/open/big.transport.zip', $this->dir . '/b'));
        self::assertNull((new Downloader(30, true))->download(self::$base . '/open/big.transport.zip', $this->dir . '/ok'));
        self::assertSame(['.', '..', 'ok'], scandir($this->dir));
    }
}
