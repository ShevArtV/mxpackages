<?php

declare(strict_types=1);

namespace MxPackages\Tests\Support;

use PHPUnit\Framework\TestCase;

final class UnfinishedTest extends TestCase
{
    /** @dataProvider endings */
    public function testUnfinishedStepMakesTheProcessFail(string $code, bool $fails): void
    {
        $file = tempnam(sys_get_temp_dir(), 'mxp');
        file_put_contents($file, '<?php require ' . var_export(dirname(__DIR__, 2) . '/core/components/mxpackages/autoload.php', true) . ';'
            . 'use MxPackages\Support\Unfinished; $id = Unfinished::begin(static function (): string { return "оборвалось"; });' . $code);
        exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=0 ' . escapeshellarg($file) . ' 2>&1', $output, $status);
        unlink($file);

        self::assertSame($fails, $status !== 0);
        self::assertSame($fails, strpos(implode("\n", $output), 'оборвалось') !== false);
    }

    public function endings(): array
    {
        return [
            'exit с кодом 0' => ['exit;', true],
            'ошибка PHP' => ['undefined_function();', true],
            'закончено' => ['Unfinished::end($id); exit;', false],
        ];
    }
}
