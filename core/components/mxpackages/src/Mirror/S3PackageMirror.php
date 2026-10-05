<?php

declare(strict_types=1);

namespace MxPackages\Mirror;

/**
 * Зеркало transport-архивов в S3.
 *
 * ## Почему через aws-cli, а не через SDK
 *
 * Зеркало нужно РАНЬШЕ пакетов: на чистом сервере `install` — первое, что
 * запускается, и тянуть ради него `aws-sdk-php` значит поставить установку
 * пакетов в зависимость от composer. aws-cli умеет всю цепочку учётных данных
 * (роль инстанса, профиль, SSO) и не требует ключей в конфигурации проекта.
 *
 * ## Кэш
 *
 * Скачанные архивы остаются в локальном каталоге и переиспользуются, если сумма
 * совпала с реестром: иначе каждый прогон `install` заново тянул бы всё зеркало.
 *
 * ## Чего этот класс намеренно не делает
 *
 * Не удаляет объекты. Зеркало общее, и архив, снятый с учёта в одном реестре,
 * может быть нужен другому. Ненужные объекты становятся сиротами (их показывает
 * `status`) и убираются владельцем бакета.
 */
final class S3PackageMirror implements PackageMirrorInterface
{
    /** Ключ метаданных объекта, куда кладётся сумма архива. */
    private const SHA_META = 'sha256';

    /** @var string */
    private $bucket;

    /** @var string Префикс ключа: пустой либо оканчивается на слэш. */
    private $prefix;

    /** @var LocalPackageMirror Кэш скачанного. */
    private $cache;

    /** @var AwsCli */
    private $cli;

    public function __construct(string $bucket, string $prefix, LocalPackageMirror $cache, AwsCli $cli)
    {
        $this->bucket = $bucket;
        $this->prefix = $prefix === '' ? '' : rtrim($prefix, '/') . '/';
        $this->cache = $cache;
        $this->cli = $cli;
    }

    public function describe(): string
    {
        return 's3://' . $this->bucket . '/' . $this->prefix;
    }

    public function has(string $archive): bool
    {
        return $this->headObject($archive) !== null;
    }

    public function fetch(string $archive, string $expectedSha256): ?string
    {
        $cached = $this->cache->fetch($archive, $expectedSha256);
        if ($cached !== null && $expectedSha256 !== '' && hash_file('sha256', $cached) === $expectedSha256) {
            return $cached;
        }

        // Кэш недоступен на запись (чужие права на каталог, read-only ФС) —
        // качаем во временный файл: установка важнее переиспользования.
        $target = $this->cache->ensureWritable()
            ? $this->cache->path() . $archive
            : sys_get_temp_dir() . '/' . $archive;

        return $this->download($archive, $target) ? $target : null;
    }

    public function localPath(string $archive): ?string
    {
        return $this->cache->localPath($archive);
    }

    public function put(string $source, string $archive, string $sha256, bool $force = false): array
    {
        if (!is_readable($source)) {
            return ['success' => false, 'message' => "архив недоступен: {$source}", 'changed' => false];
        }

        $existing = $this->headObject($archive);
        if ($existing !== null && !$force) {
            $remoteSha = $this->remoteSha($archive, $existing);
            if ($remoteSha === $sha256) {
                $this->cache->put($source, $archive, $sha256, true);

                return ['success' => true, 'message' => 'архив уже в зеркале, сумма совпала', 'changed' => false];
            }

            $was = $remoteSha === null ? 'сумму объекта определить не удалось' : "у объекта сумма {$remoteSha}";

            return [
                'success' => false,
                'message' => "в зеркале уже лежит {$archive}, {$was}; перезапись ломает установку у всех, чей реестр"
                    . ' ссылается на этот архив — поднимите версию пакета или перезалейте с --force',
                'changed' => false,
            ];
        }

        $result = $this->cli->run([
            's3', 'cp', $source, $this->key($archive),
            '--only-show-errors',
            '--metadata', self::SHA_META . '=' . $sha256,
        ]);
        if (!$result['success']) {
            return ['success' => false, 'message' => 'не удалось положить архив в зеркало: ' . $result['error'], 'changed' => false];
        }

        // Кэш пополняется тем же файлом: сразу после add/update идёт установка,
        // и повторно качать только что залитое незачем.
        $this->cache->put($source, $archive, $sha256, true);

        return ['success' => true, 'message' => 'архив залит в зеркало', 'changed' => true];
    }

    /**
     * Довести объект до состояния «архив на месте и помечен своей суммой».
     *
     * Три исхода вместо двух у `put`: объекта нет — залить; объект есть с верной
     * меткой — не трогать; объект есть без метки — перезалить тот же файл ради
     * метки. Последнее и есть смысл метода: `aws s3 cp` без `--metadata` кладёт
     * верный байт в байт архив, который проверка CI считает чужим, потому что
     * сверяет она метаданные, а не содержимое (ETag не годится: у multipart он
     * не равен md5).
     */
    public function publish(string $source, string $archive, string $sha256, bool $dryRun = false): array
    {
        $head = $this->headObject($archive);
        if ($head === null) {
            return $dryRun
                ? ['success' => true, 'message' => 'план: залить архив в зеркало', 'changed' => true]
                : $this->put($source, $archive, $sha256);
        }

        $marked = $this->metaSha($head);
        if ($marked !== null) {
            return $marked === $sha256
                ? ['success' => true, 'message' => 'архив в зеркале, метка на месте', 'changed' => false]
                : [
                    'success' => false,
                    'message' => "в зеркале другой архив под тем же именем: метка {$marked}, в реестре {$sha256}."
                        . ' Перезапись сломает установку всем, чей реестр ссылается на этот архив, —'
                        . ' поднимите версию пакета',
                    'changed' => false,
                ];
        }

        // Метки нет — объект заливали мимо драйвера. Верное ли там содержимое,
        // видно только из самого объекта, поэтому его приходится скачать.
        $remote = $this->remoteSha($archive, $head);
        if ($remote === null) {
            return ['success' => false, 'message' => 'объект без метки суммы, и скачать его для сверки не удалось', 'changed' => false];
        }
        if ($remote !== $sha256) {
            return [
                'success' => false,
                'message' => "в зеркале другой архив под тем же именем: у объекта {$remote}, в реестре {$sha256}",
                'changed' => false,
            ];
        }
        if ($dryRun) {
            return ['success' => true, 'message' => 'план: проставить метку суммы (содержимое верное)', 'changed' => true];
        }

        $result = $this->put($source, $archive, $sha256, true);

        return $result['success']
            ? ['success' => true, 'message' => 'метка суммы проставлена, содержимое прежнее', 'changed' => true]
            : $result;
    }

    public function drop(string $archive): string
    {
        $local = $this->cache->drop($archive);

        return $this->has($archive)
            ? $local . '; в S3 объект остался — зеркало общее, чистка сирот отдельной командой'
            : $local;
    }

    public function listArchives(): array
    {
        $result = $this->cli->run([
            's3api', 'list-objects-v2',
            '--bucket', $this->bucket,
            '--prefix', $this->prefix,
            '--output', 'json',
        ]);
        if (!$result['success']) {
            return [];
        }

        $data = json_decode($result['output'], true);
        if (!is_array($data) || empty($data['Contents'])) {
            return [];
        }

        $found = [];
        foreach ($data['Contents'] as $object) {
            $name = basename((string) ($object['Key'] ?? ''));
            if (substr($name, -14) === '.transport.zip') {
                $found[$name] = (int) ($object['Size'] ?? 0);
            }
        }

        return $found;
    }

    /**
     * Метаданные объекта либо null, если его нет.
     *
     * @return array<string, mixed>|null
     */
    private function headObject(string $archive): ?array
    {
        $result = $this->cli->run([
            's3api', 'head-object',
            '--bucket', $this->bucket,
            '--key', $this->prefix . $archive,
            '--output', 'json',
        ]);
        if (!$result['success']) {
            return null;
        }

        $data = json_decode($result['output'], true);

        return is_array($data) ? $data : null;
    }

    /**
     * Сумма объекта в зеркале.
     *
     * Штатно она лежит в метаданных — их пишет этот же класс при заливке. Объект
     * без метаданных (залитый руками) приходится скачивать: ETag не годится,
     * у multipart-загрузки он не равен md5 содержимого, а размер о содержимом
     * не говорит ничего.
     *
     * @param array<string, mixed> $head
     */
    private function remoteSha(string $archive, array $head): ?string
    {
        $marked = $this->metaSha($head);
        if ($marked !== null) {
            return $marked;
        }

        $temporary = tempnam(sys_get_temp_dir(), 'mxpackages');
        if ($temporary === false) {
            return null;
        }

        try {
            if (!$this->download($archive, $temporary)) {
                return null;
            }

            return hash_file('sha256', $temporary) ?: null;
        } finally {
            @unlink($temporary);
        }
    }

    /**
     * Метка суммы из метаданных объекта; null — метки нет.
     *
     * Отделено от `remoteSha` затем, что «метки нет» и «сумма неизвестна» — разные
     * вещи: `publish` по первому чинит объект, а по второму отказывает.
     *
     * @param array<string, mixed> $head
     */
    private function metaSha(array $head): ?string
    {
        $meta = isset($head['Metadata']) && is_array($head['Metadata']) ? $head['Metadata'] : [];
        foreach ($meta as $key => $value) {
            if (strcasecmp((string) $key, self::SHA_META) === 0 && (string) $value !== '') {
                return (string) $value;
            }
        }

        return null;
    }

    private function download(string $archive, string $target): bool
    {
        $result = $this->cli->run(['s3', 'cp', $this->key($archive), $target, '--only-show-errors']);

        return $result['success'] && is_file($target) && filesize($target) > 0;
    }

    private function key(string $archive): string
    {
        return 's3://' . $this->bucket . '/' . $this->prefix . $archive;
    }
}
