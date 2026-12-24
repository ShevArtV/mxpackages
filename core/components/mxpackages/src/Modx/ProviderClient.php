<?php

declare(strict_types=1);

namespace MxPackages\Modx;

use MxPackages\Http\Downloader;
use MxPackages\Log\Logger;
use MxPackages\Support\Signature;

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

    /** @var string */
    private $error = '';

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

    /** Почему последний find()/fetch() ничего не вернул. */
    public function lastError(): string
    {
        return $this->error;
    }

    /**
     * Найти пакет у провайдера.
     *
     * Подходит только пакет с точно этим идентификатором (часть signature до
     * первого дефиса, без учёта регистра): поиск у провайдера нечёткий и на `foo`
     * отдаёт и `foobar`.
     *
     * ⚠️ Версия, если задана, возвращается ровно она, а не «что провайдер считает
     * свежим». Иначе реестр декоративен — на разных серверах встанут разные версии.
     *
     * @param string|null $version    Сравнимая версия («2.8.5-pl»); null — самая свежая.
     * @param string|null $identifier Идентификатор, если он не равен имени пакета.
     * @return array{signature: string, version: string, location: string}|null
     */
    public function find(string $packageName, ?string $version, string $origin, ?string $identifier = null): ?array
    {
        $this->error = '';
        $provider = $this->resolve($origin);
        if (!$provider) {
            return $this->fail("провайдер {$origin} не заведён");
        }

        $found = $this->search($provider, $packageName, $origin);
        if ($found === null) {
            return null;
        }

        $expected = $identifier ?? $packageName;
        $serviceUrl = (string) $provider->get('service_url');
        $matches = [];
        $similar = [];
        foreach ($found as $item) {
            $signature = trim((string) $item->signature);
            if (!Signature::isValid($signature)) {
                continue;
            }
            if (strcasecmp(Signature::identifier($signature), $expected) !== 0) {
                $similar[$signature] = $signature;
                continue;
            }
            $candidate = Installer::versionFromSignature($signature);
            if ($version === null || $candidate === $version) {
                $matches[$candidate][] = [
                    'signature' => $signature,
                    'version' => $candidate,
                    'location' => self::sameHostHttps(trim((string) $item->location), $serviceUrl),
                ];
            }
        }

        if ($matches === []) {
            $message = "у провайдера {$origin} нет пакета {$expected}" . ($version !== null ? " версии {$version}" : '');
            if ($similar !== []) {
                $message .= '; похожие: ' . implode(', ', array_slice($similar, 0, 10))
                    . ' — если нужен один из них, укажите его идентификатор: --id=<часть до первого дефиса>';
            }

            return $this->fail($message);
        }

        return $this->newest($matches, $origin);
    }

    /**
     * Скачать пакет от провайдера в каталог.
     *
     * @return array{signature: string, version: string, path: string, location: string}|null
     */
    public function fetch(
        string $packageName,
        ?string $version,
        string $origin,
        string $destDir,
        ?string $identifier = null
    ): ?array {
        $package = $this->find($packageName, $version, $origin, $identifier);
        if (!$package) {
            return null;
        }

        $path = rtrim($destDir, '/') . '/' . Signature::archive($package['signature']);
        $error = $this->downloader->download($package['location'], $path);
        if ($error !== null) {
            return $this->fail("не удалось скачать {$package['signature']} с {$origin}: {$error}");
        }

        return [
            'signature' => $package['signature'],
            'version' => $package['version'],
            'path' => $path,
            'location' => Downloader::safeUrl($package['location']),
        ];
    }

    /**
     * Ответ провайдера на поиск; null — ошибка, причина в lastError().
     */
    private function search($provider, string $packageName, string $origin): ?\SimpleXMLElement
    {
        $response = $this->downloader->get(
            $provider->get('service_url') . 'package?' . http_build_query($this->query($provider, $packageName))
        );
        if ($response['error'] !== null) {
            return $this->fail("провайдер {$origin}: {$response['error']}");
        }

        $previous = libxml_use_internal_errors(true);
        $found = simplexml_load_string($response['body'], \SimpleXMLElement::class, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if ($found === false) {
            return $this->fail("провайдер {$origin} вернул не список пакетов");
        }
        if ($found->getName() === 'error') {
            return $this->fail("провайдер {$origin} отказал: " . Signature::printable(trim((string) $found->message)));
        }

        return $found;
    }

    /**
     * Параметры запроса — те же, что шлёт modTransportProvider::args(). Сам клиент
     * ядра не подходит: он не проверяет сертификат сервера.
     *
     * @return array<string, string>
     */
    private function query($provider, string $packageName): array
    {
        $this->modx->getVersionData();
        $product = $this->modx->version['code_name'] . '-' . $this->modx->version['full_version'];

        return [
            'api_key' => (string) $provider->get('api_key'),
            'username' => (string) $provider->get('username'),
            'uuid' => (string) $this->modx->uuid,
            'database' => (string) ($this->modx->config['dbtype'] ?? ''),
            'revolution_version' => $product,
            'supports' => $product,
            'http_host' => (string) $this->modx->getOption('http_host', null, ''),
            'php_version' => PHP_VERSION,
            'language' => (string) $this->modx->getOption('manager_language', null, 'en'),
            'query' => $packageName,
        ];
    }

    /**
     * @param array<string, array<int, array{signature: string, version: string, location: string}>> $matches
     * @return array{signature: string, version: string, location: string}|null
     */
    private function newest(array $matches, string $origin): ?array
    {
        uksort($matches, static function ($a, $b): int {
            return version_compare((string) $a, (string) $b);
        });
        $newest = end($matches);
        if (count(array_unique(array_column($newest, 'location'))) > 1
            || count(array_unique(array_column($newest, 'signature'))) > 1) {
            return $this->fail("провайдер {$origin} предлагает {$newest[0]['signature']} с разных адресов — выбрать нельзя;"
                . ' скачайте нужный архив и добавьте его через --source=file');
        }

        return $newest[0];
    }

    /** Провайдер на https иногда отдаёт ссылку на свой же хост с http:// — берём https. */
    private static function sameHostHttps(string $location, string $serviceUrl): string
    {
        $same = stripos($serviceUrl, 'https://') === 0
            && stripos($location, 'http://') === 0
            && strcasecmp((string) parse_url($location, PHP_URL_HOST), (string) parse_url($serviceUrl, PHP_URL_HOST)) === 0
            && parse_url($location, PHP_URL_PORT) === null;

        return $same ? 'https://' . substr($location, 7) : $location;
    }

    /** @return null */
    private function fail(string $message)
    {
        $this->error = $message;
        $this->logger->error($message);

        return null;
    }
}
