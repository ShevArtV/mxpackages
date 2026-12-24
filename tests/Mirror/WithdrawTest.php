<?php

declare(strict_types=1);

namespace MxPackages\Tests\Mirror;

use MxPackages\Mirror\AwsCli;
use MxPackages\Mirror\LocalPackageMirror;
use MxPackages\Mirror\PackageMirrorInterface;
use MxPackages\Mirror\S3PackageMirror;
use PHPUnit\Framework\TestCase;

final class WithdrawTest extends TestCase
{
    /** @var string */
    private $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/mxp-w-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/bucket', 0777, true);
        mkdir($this->root . '/dir');
        putenv('MXP_FAKE_S3_STORE=' . $this->root . '/bucket');
    }

    protected function tearDown(): void
    {
        putenv('MXP_FAKE_S3_STORE');
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    /** @dataProvider kinds */
    public function testOnlyTheGivenArchiveIsWithdrawn(string $kind): void
    {
        $mirror = $this->mirror($kind);
        file_put_contents($this->root . '/a.zip', 'содержимое');
        $sum = hash('sha256', 'содержимое');

        self::assertFalse($mirror->put($this->root . '/a.zip', 'a.transport.zip', str_repeat('0', 64))['success']);
        self::assertFalse($mirror->has('a.transport.zip'));

        self::assertTrue($mirror->put($this->root . '/a.zip', 'a.transport.zip', $sum)['success']);
        self::assertFalse($mirror->withdraw('a.transport.zip', str_repeat('0', 64)));
        self::assertTrue($mirror->has('a.transport.zip'));
        self::assertTrue($mirror->withdraw('a.transport.zip', $sum));
        self::assertFalse($mirror->has('a.transport.zip'));
        self::assertNull($mirror->localPath('a.transport.zip'));
    }

    public function kinds(): array
    {
        return [['dir'], ['s3']];
    }

    private function mirror(string $kind): PackageMirrorInterface
    {
        $local = new LocalPackageMirror($this->root . '/dir');

        return $kind === 'dir' ? $local : new S3PackageMirror('bucket', '', $local, new AwsCli(dirname(__DIR__) . '/Support/fake-aws.sh'));
    }
}
