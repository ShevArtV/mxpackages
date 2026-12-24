<?php

declare(strict_types=1);

namespace MxPackages\Mirror;

use MxPackages\Support\TempDir;

if (!interface_exists(PackageMirrorInterface::class)) {
    exit; // файл открыт напрямую, мимо автозагрузки
}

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
 * Не удаляет объекты. Зеркало общее, и архив, не нужный одному реестру, может
 * быть нужен другому. Сирот показывает `status`, убирает их владелец бакета.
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
        $cached = $this->cache->localPath($archive);
        if ($cached !== null && $expectedSha256 !== '' && hash_file('sha256', $cached) === $expectedSha256) {
            return $cached;
        }

        return $this->cache->receive($archive, function (string $target) use ($archive): bool {
            return $this->download($archive, $target);
        });
    }

    public function localPath(string $archive): ?string
    {
        return $this->cache->localPath($archive);
    }

    public function put(string $source, string $archive, string $sha256, bool $force = false): array
    {
        if (!is_readable($source)) {
            return self::result(false, "архив недоступен: {$source}");
        }
        if (hash_file('sha256', $source) !== $sha256) {
            return self::result(false, 'сумма архива не та, что у записи, — в зеркало не кладу');
        }

        if (!$force) {
            try {
                $existing = $this->headObject($archive);
            } catch (\RuntimeException $e) {
                return self::result(false, $e->getMessage());
            }
            if ($existing !== null) {
                return $this->compare($source, $archive, $sha256);
            }
        }

        $uploaded = $this->upload($source, $archive, $sha256, !$force);
        if ($uploaded !== '') {
            return self::result(false, 'не удалось положить архив в зеркало: ' . $uploaded);
        }

        // Кэш пополняется тем же файлом: сразу после add/update идёт установка,
        // и повторно качать только что залитое незачем.
        $this->cache->put($source, $archive, $sha256, true);

        return self::result(true, 'архив залит в зеркало', true);
    }

    /**
     * Довести объект до состояния «архив на месте и помечен своей суммой».
     *
     * Три исхода вместо двух у `put`: объекта нет — залить; содержимое верное и
     * метка на месте — не трогать; метки нет или она чужая — перезалить тот же
     * файл ради метки. Последнее и есть смысл метода: `aws s3 cp` без
     * `--metadata` кладёт верный архив, который проверка CI считает чужим, потому
     * что сверяет метаданные (ETag не годится: у multipart он не равен md5).
     *
     * Верность содержимого видна только из самого объекта, метке одной верить
     * нельзя — поэтому объект скачивается.
     */
    public function publish(string $source, string $archive, string $sha256, bool $dryRun = false): array
    {
        try {
            $head = $this->headObject($archive);
        } catch (\RuntimeException $e) {
            return self::result(false, $e->getMessage());
        }
        if ($head === null) {
            return $dryRun
                ? self::result(true, 'план: залить архив в зеркало', true)
                : $this->put($source, $archive, $sha256);
        }

        $remote = $this->contentSha($archive);
        if ($remote === null) {
            return self::result(false, 'скачать объект для сверки не удалось');
        }
        if ($remote !== $sha256) {
            return self::result(false, "в зеркале другой архив под тем же именем: у объекта {$remote}, в реестре {$sha256}."
                . ' Перезапись сломает установку всем, чей реестр ссылается на этот архив, — поднимите версию пакета');
        }
        if ($this->metaSha($head) === $sha256) {
            return self::result(true, 'архив в зеркале, метка на месте');
        }
        if ($dryRun) {
            return self::result(true, 'план: проставить метку суммы (содержимое верное)', true);
        }

        $result = $this->put($source, $archive, $sha256, true);

        return $result['success'] ? self::result(true, 'метка суммы проставлена, содержимое прежнее', true) : $result;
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
            throw new \RuntimeException('не удалось перечислить архивы зеркала: ' . $result['error']);
        }

        $found = [];
        $data = json_decode($result['output'], true);
        foreach (is_array($data) ? (array) ($data['Contents'] ?? []) : [] as $object) {
            $name = basename((string) ($object['Key'] ?? ''));
            if (substr($name, -14) === '.transport.zip') {
                $found[$name] = (int) ($object['Size'] ?? 0);
            }
        }

        return $found;
    }

    /**
     * Объект уже лежит: тот же архив или другой.
     *
     * @return array{success: bool, message: string, changed: bool}
     */
    private function compare(string $source, string $archive, string $sha256): array
    {
        $remote = $this->contentSha($archive);
        if ($remote === $sha256) {
            $this->cache->put($source, $archive, $sha256, true);

            return self::result(true, 'архив уже в зеркале, сумма совпала');
        }
        $was = $remote === null ? 'сумму объекта определить не удалось' : "у объекта сумма {$remote}";

        return self::result(false, "в зеркале уже лежит {$archive}, {$was}; перезапись ломает установку у всех, чей реестр"
            . ' ссылается на этот архив — поднимите версию пакета или перезалейте с --force');
    }

    /**
     * Залить объект; пустая строка — успех.
     *
     * @param bool $onlyNew Отказать, если объект появился после проверки. Старый
     *                      aws-cli такого условия не знает — тогда обычная заливка.
     */
    private function upload(string $source, string $archive, string $sha256, bool $onlyNew): string
    {
        $arguments = [
            's3api', 'put-object',
            '--bucket', $this->bucket,
            '--key', $this->prefix . $archive,
            '--body', $source,
            '--metadata', self::SHA_META . '=' . $sha256,
            '--output', 'json',
        ];
        $result = $this->cli->run($onlyNew ? array_merge($arguments, ['--if-none-match', '*']) : $arguments);
        if ($onlyNew && !$result['success'] && stripos($result['error'], 'unknown options') !== false) {
            $result = $this->cli->run($arguments);
        }

        return $result['success'] ? '' : $result['error'];
    }

    /**
     * Метаданные объекта либо null, если его нет.
     *
     * @return array<string, mixed>|null
     * @throws \RuntimeException Узнать не удалось: нет прав, сети, самого aws-cli.
     */
    private function headObject(string $archive): ?array
    {
        $result = $this->cli->run([
            's3api', 'head-object',
            '--bucket', $this->bucket,
            '--key', $this->prefix . $archive,
            '--output', 'json',
        ]);
        if ($result['success']) {
            $data = json_decode($result['output'], true);

            return is_array($data) ? $data : [];
        }
        if (preg_match('/\((404|NoSuchKey|NotFound)\)/', $result['error'])) {
            return null;
        }

        throw new \RuntimeException("не удалось проверить {$archive} в зеркале: {$result['error']}");
    }

    /** Сумма содержимого объекта; null — скачать не удалось. */
    private function contentSha(string $archive): ?string
    {
        $temporary = new TempDir();
        $path = $temporary->path('object');

        return $this->download($archive, $path) ? (hash_file('sha256', $path) ?: null) : null;
    }

    /**
     * Метка суммы из метаданных объекта; null — метки нет.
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
        $result = $this->cli->run(['s3', 'cp', $this->describe() . $archive, $target, '--only-show-errors']);

        return $result['success'] && is_file($target) && filesize($target) > 0;
    }

    /**
     * @return array{success: bool, message: string, changed: bool}
     */
    private static function result(bool $success, string $message, bool $changed = false): array
    {
        return ['success' => $success, 'message' => $message, 'changed' => $changed];
    }

    public function withdraw(string $archive, string $sha256): bool
    {
        $head = $this->headObject($archive);
        if ($head === null || $this->metaSha($head) !== $sha256) {
            return false;
        }
        $this->cache->withdraw($archive, $sha256);

        return $this->cli->run([
            's3api', 'delete-object',
            '--bucket', $this->bucket,
            '--key', $this->prefix . $archive,
        ])['success'];
    }
}
