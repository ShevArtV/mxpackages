<?php

declare(strict_types=1);

namespace MxPackages\Modx;

use MxPackages\Http\Downloader;
use MxPackages\Log\Logger;

/**
 * Провайдеры пакетов (`transport.modTransportProvider`): найти и скачать архив.
 *
 * Источник в реестре (origin) — имя провайдера, как оно записано в MODX. По
 * имени, а не по id и не по адресу: на одном сайте бывает два провайдера
 * modstore.pro с разными ключами (у каждого свой набор купленных пакетов), и
 * адрес их не различает. Для старых реестров, где origin — фрагмент адреса,
 * оставлен поиск по `service_url`.
 */
class ProviderClient
{
    public const ORIGIN_FILE = 'file';

    /** @var \modX */
    private $modx;

    /** @var Logger */
    private $logger;

    /** @var Downloader */
    private $downloader;

    /** @var array<int, string>|null id → имя */
    private $names;

    public function __construct(\modX $modx, Logger $logger, Downloader $downloader)
    {
        $this->modx = $modx;
        $this->logger = $logger;
        $this->downloader = $downloader;
    }

    /**
     * origin для реестра по колонке `provider` пакета: имя провайдера либо
     * `file`, если пакет ставили из файла или провайдер уже удалён.
     */
    public function originOf(int $providerId): string
    {
        if ($this->names === null) {
            $this->names = [];
            foreach ($this->modx->getIterator('transport.modTransportProvider') as $provider) {
                $this->names[(int) $provider->get('id')] = (string) $provider->get('name');
            }
        }

        return $this->names[$providerId] ?? self::ORIGIN_FILE;
    }

    /**
     * id провайдера для origin реестра; 0 — file или провайдер не заведён.
     */
    public function idOf(string $origin): int
    {
        if ($origin === '' || $origin === self::ORIGIN_FILE) {
            return 0;
        }
        $provider = $this->resolve($origin);

        return $provider ? (int) $provider->get('id') : 0;
    }

    /**
     * @return object|null modTransportProvider
     */
    public function resolve(string $origin)
    {
        $provider = $this->modx->getObject('transport.modTransportProvider', ['name' => $origin]);
        if (!$provider) {
            $provider = $this->modx->getObject('transport.modTransportProvider', [
                'service_url:LIKE' => '%' . $origin . '%',
            ]);
        }

        return $provider ?: null;
    }

    /**
     * Найти пакет у провайдера.
     *
     * ⚠️ Версия, если задана, возвращается ровно она, а не «что провайдер считает
     * свежим». Иначе реестр декоративен — на разных серверах встанут разные версии.
     *
     * @param string|null $version Сравнимая версия («2.8.5-pl»); null — самая свежая.
     * @return array{signature: string, version: string, location: string}|null
     */
    public function find(string $packageName, ?string $version, string $origin): ?array
    {
        $provider = $this->resolve($origin);
        if (!$provider) {
            $this->logger->error("Провайдер {$origin} не заведён");

            return null;
        }

        $this->modx->getVersionData();
        $productVersion = $this->modx->version['code_name'] . '-' . $this->modx->version['full_version'];

        $response = $provider->request('package', 'GET', [
            'supports' => $productVersion,
            'query' => $packageName,
        ]);
        if (empty($response)) {
            return null;
        }

        $found = @simplexml_load_string($response->response);
        if (!$found) {
            return null;
        }

        $best = null;
        foreach ($found as $item) {
            $name = (string) $item->name;
            $signature = (string) $item->signature;
            if (!preg_match('#^' . preg_quote($packageName, '#') . '\b#i', $name)
                && stripos($signature, strtolower($packageName) . '-') !== 0) {
                continue;
            }
            $candidate = [
                'signature' => $signature,
                'version' => Installer::versionFromSignature($signature),
                'location' => (string) $item->location,
            ];
            if ($version !== null) {
                if ($candidate['version'] === $version) {
                    return $candidate;
                }
                continue;
            }
            if ($best === null || version_compare($candidate['version'], $best['version'], '>')) {
                $best = $candidate;
            }
        }

        return $best;
    }

    /**
     * Скачать пакет от провайдера в каталог.
     *
     * @return array{signature: string, version: string, path: string}|null
     */
    public function fetch(string $packageName, ?string $version, string $origin, string $destDir): ?array
    {
        $package = $this->find($packageName, $version, $origin);
        if (!$package) {
            return null;
        }

        $path = rtrim($destDir, '/') . '/' . $package['signature'] . '.transport.zip';
        $error = $this->downloader->download($package['location'], $path);
        if ($error !== null) {
            $this->logger->error("Не удалось скачать {$package['signature']} с {$origin}: {$error}");

            return null;
        }

        return ['signature' => $package['signature'], 'version' => $package['version'], 'path' => $path];
    }
}
