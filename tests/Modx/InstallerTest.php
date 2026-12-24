<?php

declare(strict_types=1);

namespace MxPackages\Tests\Modx;

use MxPackages\Log\Logger;
use MxPackages\Modx\Installer;
use MxPackages\Tests\Support\FakePackage;
use MxPackages\Tests\Support\Sandbox;
use PHPUnit\Framework\TestCase;

final class InstallerTest extends TestCase
{
    private const PACKAGE = 'transport.modTransportPackage';

    /** @var Sandbox */
    private $box;

    protected function setUp(): void
    {
        $this->box = new Sandbox();
    }

    protected function tearDown(): void
    {
        $this->box->cleanup();
    }

    private function installer(): Installer
    {
        return new Installer($this->box->modx, new Logger($this->box->modx));
    }

    public function testLeftoverUnpackedDirectoryIsNeverUsed(): void
    {
        $source = $this->box->archive('foo-1.0.0-pl', 'src');
        $this->box->archive('foo-1.0.0-pl', 'core/packages'); // тот же архив уже лежит
        $unpacked = $this->box->root . '/core/packages/foo-1.0.0-pl';
        mkdir($unpacked);
        file_put_contents($unpacked . '/manifest.php', 'чужое');
        $this->box->modx->objects[self::PACKAGE] = [new FakePackage('foo-1.0.0-pl')];

        $seen = null;
        $this->box->modx->onProcessor = static function (string $action) use ($unpacked, &$seen): ?string {
            if ($action === 'workspace/packages/install') {
                $seen = is_file($unpacked . '/manifest.php');
            }

            return null;
        };
        $result = $this->installer()->installArchive('foo-1.0.0-pl', $this->box->root . '/src/' . $source['archive'], 0, $source['sha256']);

        self::assertTrue($result['success'], $result['message']);
        self::assertFalse($seen);
    }

    public function testCopiedArchiveIsCheckedAgainstExpectedSum(): void
    {
        $source = $this->box->archive('foo-1.0.0-pl', 'src');
        $this->box->modx->objects[self::PACKAGE] = [new FakePackage('foo-1.0.0-pl')];

        $result = $this->installer()->installArchive('foo-1.0.0-pl', $this->box->root . '/src/' . $source['archive'], 0, str_repeat('0', 64));

        self::assertFalse($result['success']);
        self::assertSame([], $this->box->modx->processors);
        self::assertSame([], glob($this->box->root . '/core/packages/*'));
    }
}
