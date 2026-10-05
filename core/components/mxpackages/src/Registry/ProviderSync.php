<?php

declare(strict_types=1);

namespace MxPackages\Registry;

/**
 * Привести `transport_providers` к файлу `providers.php` проекта (`providers`).
 *
 * Формат файла — список провайдеров:
 *   ['name' => 'modstore.pro', 'service_url' => 'https://modstore.pro/extras/',
 *    'username' => '...', 'api_key_env' => 'MODSTORE_KEY']
 *
 * Ключи в git не кладутся: в файле имя переменной окружения, значение берётся
 * с сервера. Пустая переменная существующий ключ не затирает. Провайдер ищется
 * по имени: двух провайдеров с одним адресом и разными ключами по адресу не
 * различить.
 */
class ProviderSync
{
    /** @var \modX */
    private $modx;

    /** @var string */
    private $path;

    public function __construct(\modX $modx, string $path)
    {
        $this->modx = $modx;
        $this->path = $path;
    }

    /**
     * @return array<int, array{provider: string, action: string, note: string}>
     */
    public function sync(bool $apply = false): array
    {
        if (!is_readable($this->path)) {
            return [['provider' => '—', 'action' => 'error', 'note' => "нет файла {$this->path}"]];
        }
        $config = include $this->path;
        if (!is_array($config)) {
            return [['provider' => '—', 'action' => 'error', 'note' => "{$this->path} не вернул массив"]];
        }

        $rows = [];
        foreach ($config as $item) {
            $serviceUrl = (string) ($item['service_url'] ?? '');
            if ($serviceUrl === '') {
                continue;
            }
            $name = (string) ($item['name'] ?? $serviceUrl);
            $rows[] = $this->syncOne($name, $serviceUrl, $item, $apply);
        }

        return $rows;
    }

    /**
     * @param array<string, mixed> $item
     * @return array{provider: string, action: string, note: string}
     */
    private function syncOne(string $name, string $serviceUrl, array $item, bool $apply): array
    {
        $apiKey = !empty($item['api_key_env']) ? (string) getenv((string) $item['api_key_env']) : '';

        $provider = $this->modx->getObject('transport.modTransportProvider', ['name' => $name]);
        $changes = [];

        if (!$provider) {
            if (!$apply) {
                return ['provider' => $name, 'action' => 'создать', 'note' => $serviceUrl];
            }
            $provider = $this->modx->newObject('transport.modTransportProvider');
            $provider->fromArray(['name' => $name, 'service_url' => $serviceUrl, 'active' => 1, 'created' => date('Y-m-d H:i:s')]);
            $changes[] = 'создан';
        }

        $fields = ['service_url' => $serviceUrl, 'username' => (string) ($item['username'] ?? '')];
        foreach ($fields as $field => $value) {
            if ($value !== '' && $provider->get($field) !== $value) {
                $provider->set($field, $value);
                $changes[] = $field;
            }
        }
        if ($apiKey !== '' && $provider->get('api_key') !== $apiKey) {
            $provider->set('api_key', $apiKey);
            $changes[] = 'api_key';
        }
        if (!$provider->get('active')) {
            $provider->set('active', 1);
            $changes[] = 'active';
        }

        if (!$changes) {
            return ['provider' => $name, 'action' => 'ok', 'note' => ''];
        }
        if (!$apply) {
            return ['provider' => $name, 'action' => 'обновить', 'note' => implode(', ', $changes)];
        }

        return ['provider' => $name, 'action' => $provider->save() ? 'применено' : 'error', 'note' => implode(', ', $changes)];
    }
}
