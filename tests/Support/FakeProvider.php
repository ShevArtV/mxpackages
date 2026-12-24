<?php

declare(strict_types=1);

namespace MxPackages\Tests\Support;

/**
 * Запись `transport.modTransportProvider`; `request()` — клиент ядра, пакет к нему обращаться не должен.
 */
final class FakeProvider
{
    /** @var array<string, mixed> */
    public $fields;

    /** @var int */
    public $coreRequests = 0;

    public function __construct(string $serviceUrl, string $name = 'store')
    {
        $this->fields = ['id' => 3, 'name' => $name, 'service_url' => $serviceUrl, 'api_key' => 'key', 'username' => 'u'];
    }

    public function get($field)
    {
        return $this->fields[$field] ?? null;
    }

    public function request($path, $method = 'GET', $params = [])
    {
        $this->coreRequests++;

        return (object) ['response' => (string) @file_get_contents($this->fields['service_url'] . $path . '?' . http_build_query($params))];
    }

    public function set($field, $value)
    {
        $this->fields[$field] = $value;
    }

    public function save()
    {
        return true;
    }
}
