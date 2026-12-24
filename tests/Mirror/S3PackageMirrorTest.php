<?php

declare(strict_types=1);

namespace MxPackages\Tests\Mirror;

use PHPUnit\Framework\TestCase;
use MxPackages\Mirror\AwsCli;
use MxPackages\Mirror\LocalPackageMirror;
use MxPackages\Mirror\S3PackageMirror;

/**
 * Зеркало в S3 (#2608-15, переезд 07.08.2026).
 *
 * Вместо aws-cli подставляется заглушка `tests/Support/fake-aws.sh`, держащая
 * «бакет» в каталоге. Проверяется настоящий разбор ответов и вся логика решений;
 * что не проверяется — реальные права и сеть, они закрываются прогоном на стенде.
 */
final class S3PackageMirrorTest extends TestCase
{
    /** @var string */
    private $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/mxp-s3-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/bucket', 0777, true);
        mkdir($this->root . '/cache', 0777, true);
        mkdir($this->root . '/src', 0777, true);
        putenv('MXP_FAKE_S3_STORE=' . $this->root . '/bucket');
    }

    protected function tearDown(): void
    {
        putenv('MXP_FAKE_S3_STORE');
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    private function mirror(): S3PackageMirror
    {
        $binary = dirname(__DIR__) . '/Support/fake-aws.sh';
        chmod($binary, 0755);

        return new S3PackageMirror(
            'sleepandglow-packages',
            '',
            new LocalPackageMirror($this->root . '/cache'),
            new AwsCli($binary)
        );
    }

    private function sourceFile(string $name, string $content): string
    {
        $path = $this->root . '/src/' . $name;
        file_put_contents($path, $content);

        return $path;
    }

    public function testPutUploadsAndFillsCache(): void
    {
        $mirror = $this->mirror();
        $source = $this->sourceFile('a.transport.zip', 'payload');

        $result = $mirror->put($source, 'a.transport.zip', hash('sha256', 'payload'));

        self::assertTrue($result['success'], $result['message']);
        self::assertTrue($result['changed']);
        self::assertTrue($mirror->has('a.transport.zip'));
        // Сразу после add идёт установка — качать только что залитое незачем.
        self::assertFileExists($this->root . '/cache/a.transport.zip');
    }

    public function testPuttingSameArchiveTwiceChangesNothing(): void
    {
        $mirror = $this->mirror();
        $source = $this->sourceFile('a.transport.zip', 'payload');
        $sha = hash('sha256', 'payload');
        $mirror->put($source, 'a.transport.zip', $sha);

        $result = $mirror->put($source, 'a.transport.zip', $sha);

        self::assertTrue($result['success']);
        self::assertFalse($result['changed']);
    }

    /**
     * Пересобранный без подъёма версии архив не должен затирать чужой: реестры
     * на других машинах ссылаются на прежнюю сумму, и их установка встала бы.
     */
    public function testDifferentContentUnderSameKeyIsRefused(): void
    {
        $mirror = $this->mirror();
        $mirror->put($this->sourceFile('a.transport.zip', 'payload'), 'a.transport.zip', hash('sha256', 'payload'));

        $result = $mirror->put(
            $this->sourceFile('other.zip', 'tampered'),
            'a.transport.zip',
            hash('sha256', 'tampered')
        );

        self::assertFalse($result['success']);
        self::assertStringContainsString('--force', $result['message']);
        self::assertSame('payload', file_get_contents($this->root . '/bucket/a.transport.zip'));
    }

    public function testForceOverwrites(): void
    {
        $mirror = $this->mirror();
        $mirror->put($this->sourceFile('a.transport.zip', 'payload'), 'a.transport.zip', hash('sha256', 'payload'));

        $result = $mirror->put(
            $this->sourceFile('other.zip', 'tampered'),
            'a.transport.zip',
            hash('sha256', 'tampered'),
            true
        );

        self::assertTrue($result['success'], $result['message']);
        self::assertSame('tampered', file_get_contents($this->root . '/bucket/a.transport.zip'));
    }

    /**
     * Объект, залитый мимо драйвера, метаданных не имеет — сумму приходится
     * считать по содержимому, иначе первый же такой архив упёрся бы в отказ.
     */
    public function testObjectWithoutMetadataIsComparedByContent(): void
    {
        file_put_contents($this->root . '/bucket/a.transport.zip', 'payload');

        $result = $this->mirror()->put(
            $this->sourceFile('a.transport.zip', 'payload'),
            'a.transport.zip',
            hash('sha256', 'payload')
        );

        self::assertTrue($result['success'], $result['message']);
        self::assertFalse($result['changed']);
    }

    public function testFetchDownloadsIntoCache(): void
    {
        $mirror = $this->mirror();
        $sha = hash('sha256', 'payload');
        $mirror->put($this->sourceFile('a.transport.zip', 'payload'), 'a.transport.zip', $sha);
        unlink($this->root . '/cache/a.transport.zip');

        $path = $mirror->fetch('a.transport.zip', $sha);

        self::assertSame($this->root . '/cache/a.transport.zip', $path);
        self::assertSame('payload', file_get_contents((string) $path));
    }

    /**
     * Кэш с неверным содержимым переиспользоваться не должен: иначе испорченный
     * файл пережил бы любое число прогонов install.
     */
    public function testStaleCacheIsRefetched(): void
    {
        $mirror = $this->mirror();
        $sha = hash('sha256', 'payload');
        $mirror->put($this->sourceFile('a.transport.zip', 'payload'), 'a.transport.zip', $sha);
        file_put_contents($this->root . '/cache/a.transport.zip', 'broken');

        $path = $mirror->fetch('a.transport.zip', $sha);

        self::assertSame('payload', file_get_contents((string) $path));
    }

    public function testMissingArchiveIsReported(): void
    {
        $mirror = $this->mirror();

        self::assertFalse($mirror->has('nope.transport.zip'));
        self::assertNull($mirror->fetch('nope.transport.zip', hash('sha256', 'x')));
    }

    public function testListReturnsOnlyTransportArchives(): void
    {
        $mirror = $this->mirror();
        $mirror->put($this->sourceFile('a.transport.zip', 'one'), 'a.transport.zip', hash('sha256', 'one'));
        file_put_contents($this->root . '/bucket/readme.txt', 'not a package');

        self::assertSame(['a.transport.zip'], array_keys($mirror->listArchives()));
    }

    /** @return mixed */
    private function withEnv(string $name, callable $body)
    {
        putenv($name . '=1');
        try {
            return $body();
        } finally {
            putenv($name);
        }
    }

    /** Узнать, есть ли объект, не удалось — это не «объекта нет». */
    public function testAccessErrorStopsUpload(): void
    {
        $mirror = $this->mirror();
        $mirror->put($this->sourceFile('a.transport.zip', 'one'), 'a.transport.zip', hash('sha256', 'one'));
        $other = $this->sourceFile('b.transport.zip', 'two');

        foreach (['put', 'publish'] as $method) {
            $result = $this->withEnv('MXP_FAKE_S3_FAIL', static function () use ($mirror, $method, $other): array {
                return $mirror->$method($other, 'a.transport.zip', hash('sha256', 'two'));
            });
            self::assertFalse($result['success']);
            self::assertStringContainsString('не удалось проверить', $result['message']);
        }
        self::assertSame('one', file_get_contents($this->root . '/bucket/a.transport.zip'));
    }

    public function testObjectPlacedMeanwhileIsNotOverwritten(): void
    {
        $source = $this->sourceFile('a.transport.zip', 'one');
        $result = $this->withEnv('MXP_FAKE_S3_RACE', function () use ($source): array {
            return $this->mirror()->put($source, 'a.transport.zip', hash('sha256', 'one'));
        });

        self::assertFalse($result['success']);
        self::assertSame('чужой', file_get_contents($this->root . '/bucket/a.transport.zip'));
    }

    public function testOldCliWithoutConditionalUploadStillWorks(): void
    {
        $source = $this->sourceFile('a.transport.zip', 'one');
        $result = $this->withEnv('MXP_FAKE_S3_OLD_CLI', function () use ($source): array {
            return $this->mirror()->put($source, 'a.transport.zip', hash('sha256', 'one'));
        });

        self::assertTrue($result['success'], $result['message']);
        self::assertSame(hash('sha256', 'one'), file_get_contents($this->root . '/bucket/a.transport.zip.sha'));
    }

    public function testWrongLabelIsNotTrusted(): void
    {
        $sha = hash('sha256', 'payload');
        file_put_contents($this->root . '/bucket/a.transport.zip', 'other');
        file_put_contents($this->root . '/bucket/a.transport.zip.sha', $sha);
        $source = $this->sourceFile('a.transport.zip', 'payload');

        self::assertFalse($this->mirror()->publish($source, 'a.transport.zip', $sha)['success']);
        self::assertFalse($this->mirror()->put($source, 'a.transport.zip', $sha)['success']);
    }

    public function testUnwritableCacheUsesPrivateTemporaryDirectory(): void
    {
        file_put_contents($this->root . '/bucket/a-1.0.0-pl.transport.zip', 'payload');
        file_put_contents($this->root . '/not-a-dir', '');
        $mirror = new S3PackageMirror(
            'sleepandglow-packages',
            '',
            new LocalPackageMirror($this->root . '/not-a-dir'),
            new AwsCli(dirname(__DIR__) . '/Support/fake-aws.sh')
        );

        $path = (string) $mirror->fetch('a-1.0.0-pl.transport.zip', hash('sha256', 'payload'));

        self::assertFileExists($path);
        self::assertNotSame(sys_get_temp_dir(), dirname($path));
        self::assertSame(0700, fileperms(dirname($path)) & 0777);
        unset($mirror);
        self::assertFileDoesNotExist($path);
    }

    /**
     * Ради этого случая publish и появился: объект залит мимо драйвера, содержимое
     * верное, метки нет — и проверка CI считает архив чужим. Чиниться должно
     * перезаливкой того же файла, а не разбирательством руками (MR #77, 11.08.2026).
     */
    public function testPublishMarksObjectUploadedByHand(): void
    {
        file_put_contents($this->root . '/bucket/a.transport.zip', 'payload');
        $mirror = $this->mirror();
        $sha = hash('sha256', 'payload');

        $result = $mirror->publish($this->sourceFile('a.transport.zip', 'payload'), 'a.transport.zip', $sha);

        self::assertTrue($result['success'], $result['message']);
        self::assertTrue($result['changed']);
        self::assertSame($sha, file_get_contents($this->root . '/bucket/a.transport.zip.sha'));
        self::assertSame('payload', file_get_contents($this->root . '/bucket/a.transport.zip'));
    }

    public function testPublishUploadsMissingArchive(): void
    {
        $mirror = $this->mirror();
        $sha = hash('sha256', 'payload');

        $result = $mirror->publish($this->sourceFile('a.transport.zip', 'payload'), 'a.transport.zip', $sha);

        self::assertTrue($result['success'], $result['message']);
        self::assertTrue($result['changed']);
        self::assertTrue($mirror->has('a.transport.zip'));
    }

    public function testPublishLeavesMarkedObjectAlone(): void
    {
        $mirror = $this->mirror();
        $sha = hash('sha256', 'payload');
        $source = $this->sourceFile('a.transport.zip', 'payload');
        $mirror->put($source, 'a.transport.zip', $sha);

        $result = $mirror->publish($source, 'a.transport.zip', $sha);

        self::assertTrue($result['success'], $result['message']);
        self::assertFalse($result['changed']);
    }

    /**
     * Содержимое расходится с реестром — это не «поправить метку», а чужой архив
     * под тем же именем. Перезапись сломала бы установку у всех, кто на него
     * ссылается, поэтому publish отказывает и force-режима не имеет.
     */
    public function testPublishRefusesDifferentContent(): void
    {
        file_put_contents($this->root . '/bucket/a.transport.zip', 'tampered');
        $mirror = $this->mirror();

        $result = $mirror->publish(
            $this->sourceFile('a.transport.zip', 'payload'),
            'a.transport.zip',
            hash('sha256', 'payload')
        );

        self::assertFalse($result['success']);
        self::assertSame('tampered', file_get_contents($this->root . '/bucket/a.transport.zip'));
    }

    public function testPublishDryRunChangesNothing(): void
    {
        file_put_contents($this->root . '/bucket/a.transport.zip', 'payload');
        $mirror = $this->mirror();

        $result = $mirror->publish(
            $this->sourceFile('a.transport.zip', 'payload'),
            'a.transport.zip',
            hash('sha256', 'payload'),
            true
        );

        self::assertTrue($result['success'], $result['message']);
        self::assertTrue($result['changed']);
        self::assertFileDoesNotExist($this->root . '/bucket/a.transport.zip.sha');
    }

    public function testMissingBinaryGivesReadableError(): void
    {
        $mirror = new S3PackageMirror(
            'sleepandglow-packages',
            '',
            new LocalPackageMirror($this->root . '/cache'),
            new AwsCli($this->root . '/no-such-aws')
        );

        $result = $mirror->put($this->sourceFile('a.transport.zip', 'one'), 'a.transport.zip', hash('sha256', 'one'));

        self::assertFalse($result['success']);
        self::assertStringContainsString('aws-cli', $result['message']);
    }
}
