<?php

declare(strict_types=1);

namespace MxPackages\Tests\Cli;

use MxPackages\Cli\Arguments;
use PHPUnit\Framework\TestCase;

final class ArgumentsTest extends TestCase
{
    /** @dataProvider flags */
    public function testFlagValues(string $argument, bool $expected): void
    {
        self::assertSame($expected, (new Arguments(['install', $argument]))->flag('apply'));
    }

    public function flags(): array
    {
        return [
            ['--apply', true], ['--apply=true', true], ['--apply=1', true], ['--apply=yes', true], ['--apply=on', true],
            ['--apply=false', false], ['--apply=0', false], ['--apply=no', false], ['--apply=OFF', false],
        ];
    }

    /** @dataProvider rejected */
    public function testRejected(array $argv, string $expected): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($expected);
        new Arguments($argv);
    }

    public function rejected(): array
    {
        return [
            'опечатка' => [['install', '--aply'], '--downgrade'],
            'ключ другой команды' => [['install', '--keep=1'], '--keep'],
            'непонятный флаг' => [['install', '--apply=maybe'], '--apply'],
            'пустое значение' => [['add', 'foo', '--source='], '--source'],
            'значение не задано' => [['add', 'foo', '--file'], '--file'],
            'лишнее имя' => [['remove', 'foo', 'bar'], 'bar'],
            'имени нет' => [['remove'], 'имя'],
            'имя там, где его нет' => [['lock', 'foo'], 'foo'],
            'один дефис' => [['install', '-apply'], '-apply'],
            'отрицательное число' => [['prune', '--keep=-1'], '--keep'],
            'не число' => [['prune', '--keep=abc'], '--keep'],
            'неизвестная команда' => [['instal'], 'instal'],
        ];
    }

    public function testValues(): void
    {
        $args = new Arguments(['prune', '--keep=0', '--config=/a/b.php']);
        self::assertSame(0, $args->number('keep', 2));
        self::assertSame('/a/b.php', $args->value('config'));
        self::assertSame(2, (new Arguments(['prune']))->number('keep', 2));
        self::assertNull((new Arguments(['update', '--check']))->positional(1));
        self::assertSame('foo', (new Arguments(['update', 'foo']))->positional(1));
    }
}
