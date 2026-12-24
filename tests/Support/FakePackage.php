<?php

declare(strict_types=1);

namespace MxPackages\Tests\Support;

/**
 * Запись `transport.modTransportPackage` в памяти.
 */
final class FakePackage
{
    /** @var array<string, mixed> */
    public $fields;

    /** @var array<string, string> неудовлетворённые зависимости */
    public $unsatisfied = [];

    /** @var bool Что возвращает save(). */
    public $saves = true;

    public function __construct(string $signature, ?string $installed = null, array $fields = [])
    {
        $this->fields = $fields + [
            'signature' => $signature,
            'package_name' => explode('-', $signature)[0],
            'installed' => $installed,
            'provider' => 0,
            'attributes' => [],
        ];
    }

    public function get($field)
    {
        return $this->fields[$field] ?? null;
    }

    public function set($field, $value)
    {
        $this->fields[$field] = $value;
    }

    public function save()
    {
        return $this->saves;
    }

    public function getComparableVersion()
    {
        return implode('-', array_slice(explode('-', $this->fields['signature']), 1));
    }

    public function getTransport()
    {
        return new \stdClass();
    }

    public function checkDependencies(array $requires)
    {
        return $this->unsatisfied;
    }
}
