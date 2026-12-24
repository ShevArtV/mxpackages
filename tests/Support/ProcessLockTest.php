<?php

declare(strict_types=1);

namespace MxPackages\Tests\Support;

use MxPackages\Support\ProcessLock;
use PHPUnit\Framework\TestCase;

final class ProcessLockTest extends TestCase
{
    public function testSecondCommandWaitsAndGivesUp(): void
    {
        $file = sys_get_temp_dir() . '/mxp-lock-' . bin2hex(random_bytes(4));
        $first = ProcessLock::acquire($file, 0);
        try {
            ProcessLock::acquire($file, 1);
            self::fail('блокировка не сработала');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('другая команда', $e->getMessage());
        }

        $first->release();
        ProcessLock::acquire($file, 0)->release();
        unlink($file);
        self::assertFileDoesNotExist($file);
    }
}
