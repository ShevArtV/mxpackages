<?php

declare(strict_types=1);

namespace MxPackages\Tests\Mirror;

use PHPUnit\Framework\TestCase;
use MxPackages\Mirror\HttpPackageMirror;
use MxPackages\Mirror\LocalPackageMirror;
use MxPackages\Mirror\MirrorFactory;
use MxPackages\Mirror\S3PackageMirror;

/**
 * Разбор `SG_PACKAGES_MIRROR` (#2608-15, S3 с 07.08.2026).
 *
 * Ошибка здесь тихая и дорогая: значение разобрано не так — зеркало окажется
 * не тем, установка пойдёт мимо реестра, а понятно это станет на чужой машине.
 */
final class MirrorFactoryTest extends TestCase
{

    public function testEmptyValueFallsBackToDefaultDirectory(): void
    {
        $mirror = MirrorFactory::create('', '/srv/site/core/packages-mirror');

        self::assertInstanceOf(LocalPackageMirror::class, $mirror);
        self::assertSame('/srv/site/core/packages-mirror/', $mirror->describe());
    }

    public function testBucketWithoutPrefix(): void
    {
        $mirror = MirrorFactory::create('s3://sleepandglow-packages/', '/tmp/cache');

        self::assertInstanceOf(S3PackageMirror::class, $mirror);
        self::assertSame('s3://sleepandglow-packages/', $mirror->describe());
    }

    /**
     * Префикс внутри бакета — рабочий случай: зеркало может делить бакет с
     * чем-то ещё, и тогда ключи обязаны лечь под своим каталогом.
     */
    public function testBucketWithPrefix(): void
    {
        $mirror = MirrorFactory::create('s3://bucket/mirror/packages', '/tmp/cache');

        self::assertSame('s3://bucket/mirror/packages/', $mirror->describe());
    }

    public function testHttpPrefixIsReadOnlyMirror(): void
    {
        $mirror = MirrorFactory::create('https://example.com/mirror/', '/tmp/cache');

        self::assertInstanceOf(HttpPackageMirror::class, $mirror);
        self::assertFalse($mirror->put('/tmp/x.zip', 'x.transport.zip', 'abc')['success']);
    }

    public function testPlainPathIsLocalMirror(): void
    {
        $mirror = MirrorFactory::create('/mnt/shared/mirror', '/tmp/cache');

        self::assertInstanceOf(LocalPackageMirror::class, $mirror);
        self::assertSame('/mnt/shared/mirror/', $mirror->describe());
    }
}
