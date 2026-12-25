<?php

declare(strict_types=1);

namespace MxPackages\Tests\Support;

/** MODX для резолверов: новая запись попадает в таблицу при save(). */
final class ResolverModx extends \modX
{
    /** @var string класс, запись которого база не принимает */
    public $refuse = '';

    public function newObject(string $class): FakeRecord
    {
        return new FakeRecord([], function (FakeRecord $record) use ($class): bool {
            if ($class === $this->refuse) {
                return false;
            }
            if ($class === 'modPlugin') {
                $record->set('id', 11);
            }
            $this->objects[$class][] = $record;

            return true;
        });
    }
}
