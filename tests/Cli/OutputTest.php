<?php

declare(strict_types=1);

namespace MxPackages\Tests\Cli;

use MxPackages\Cli\Output;
use PHPUnit\Framework\TestCase;

final class OutputTest extends TestCase
{
    public function testCredentialsInAddressesAreMasked(): void
    {
        ob_start();
        (new Output())->line('Зеркало: https://user:secret@example.com/m/ и http://token@example.com/');
        (new Output())->table([['a' => 'https://user:secret@example.com/']], ['a' => 'адрес']);
        $text = (string) ob_get_clean();

        self::assertStringNotContainsString('secret', $text);
        self::assertStringNotContainsString('token', $text);
        self::assertStringContainsString('https://***@example.com/m/', $text);
    }
}
