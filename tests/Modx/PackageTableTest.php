<?php

declare(strict_types=1);

namespace MxPackages\Tests\Modx;

use MxPackages\Modx\PackageTable;
use MxPackages\Tests\Support\FakePackage;
use PHPUnit\Framework\TestCase;

final class PackageTableTest extends TestCase
{
    /**
     * @dataProvider clocks
     * @param string $other Время, записанное у другой версии.
     */
    public function testRecordedVersionIsAlwaysTheLatest(string $signature, string $otherSignature, string $other): void
    {
        $modx = new \modX();
        $modx->objects['transport.modTransportPackage'] = [
            new FakePackage($otherSignature, $other),
            new FakePackage($signature, '2026-12-24 12:00:00'),
            new FakePackage('bar-1.0.0-pl', '2030-01-01 00:00:00'),
        ];
        $table = new PackageTable($modx);

        $table->record($signature, str_repeat('a', 64));

        $current = $table->current('foo');
        self::assertSame($signature, $current->get('signature'));
        self::assertSame(str_repeat('a', 64), PackageTable::sumOf($current));
        self::assertLessThan('2026-12-24 15:00:02', $current->get('installed'));
    }

    public function clocks(): array
    {
        return [
            'пояс +3' => ['foo-2.0.0-pl', 'foo-1.0.0-pl', '2026-12-24 15:00:00'],
            'пояс -3' => ['foo-2.0.0-pl', 'foo-1.0.0-pl', '2026-12-24 09:00:00'],
            'откат в ту же секунду' => ['foo-1.0.0-pl', 'foo-2.0.0-pl', '2026-12-24 12:00:00'],
            'откат, пояс +3' => ['foo-1.0.0-pl', 'foo-2.0.0-pl', '2026-12-24 15:00:00'],
        ];
    }

    public function testMissingRowIsAnError(): void
    {
        $this->expectException(\RuntimeException::class);
        (new PackageTable(new \modX()))->record('foo-1.0.0-pl', str_repeat('a', 64));
    }
}
