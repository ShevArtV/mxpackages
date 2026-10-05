<?php

declare(strict_types=1);

namespace MxPackages\Registry;

/**
 * Файл реестра `packages.lock.php`: что и какой версии должно стоять на сайте.
 *
 * Порядок записей значим — это порядок установки.
 */
class LockFile
{
    /** Порядок полей записи в файле. */
    private const FIELDS = ['version', 'signature', 'origin', 'archive', 'sha256', 'size'];

    /** @var string */
    private $path;

    public function __construct(string $path)
    {
        $this->path = $path;
    }

    public function path(): string
    {
        return $this->path;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function read(): array
    {
        if (!is_readable($this->path)) {
            return [];
        }
        $data = include $this->path;

        return is_array($data) ? $data : [];
    }

    /**
     * @param array<string, array<string, mixed>> $entries
     */
    public function write(array $entries): void
    {
        $dir = dirname($this->path);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new \RuntimeException("Не удалось создать каталог {$dir}");
        }

        $lines = [
            '<?php',
            '',
            '/**',
            ' * Реестр пакетов сайта — что и какой версии должно стоять (mxPackages).',
            ' *',
            ' * ⚠️ Файл генерируется командами `mxpackages add|update|remove|lock`, руками не правится.',
            ' * Семантика composer.lock: это «нужная версия», а не снимок сервера.',
            ' *',
            ' * Порядок записей — порядок установки: исторический порядок первой установки,',
            ' * поверх которого подняты объявленные зависимости (поле requires). Гарантией он',
            ' * не является — зависимости объявляют не все пакеты, поэтому install идёт',
            ' * проходами и повторяет неудачные установки, пока есть прогресс.',
            ' *',
            ' * origin — откуда архив пришёл (имя провайдера или file): туда идёт update.',
            ' * На установку не влияет: ставится всегда архив из зеркала со сверкой sha256.',
            ' */',
            '',
            'return [',
        ];

        foreach ($entries as $name => $entry) {
            $lines[] = '    ' . var_export((string) $name, true) . ' => [';
            foreach (self::FIELDS as $key) {
                if (!array_key_exists($key, $entry)) {
                    continue;
                }
                $lines[] = '        ' . str_pad("'{$key}'", 12) . ' => ' . var_export($entry[$key], true) . ',';
            }
            if (!empty($entry['requires'])) {
                $requires = array_map(static function (string $item): string {
                    return var_export($item, true);
                }, $entry['requires']);
                $lines[] = '        ' . str_pad("'requires'", 12) . ' => [' . implode(', ', $requires) . '],';
            }
            $lines[] = '    ],';
        }

        $lines[] = '];';
        $lines[] = '';

        if (file_put_contents($this->path, implode("\n", $lines)) === false) {
            throw new \RuntimeException('Не удалось записать ' . $this->path);
        }
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($this->path, true);
        }
    }

    /**
     * Ключ записи по имени пакета без учёта регистра.
     *
     * @param array<string, array<string, mixed>> $lock
     */
    public static function keyOf(array $lock, string $name): ?string
    {
        if (isset($lock[$name])) {
            return $name;
        }
        foreach (array_keys($lock) as $key) {
            if (strcasecmp((string) $key, $name) === 0) {
                return (string) $key;
            }
        }

        return null;
    }

    /**
     * Поднять объявленные зависимости выше зависимых, сохранив в остальном
     * исходный (исторический) порядок.
     *
     * @param array<string, array<string, mixed>> $entries
     * @return array<string, array<string, mixed>>
     */
    public static function sortByDependencies(array $entries): array
    {
        $byKey = [];
        foreach ($entries as $name => $entry) {
            $byKey[strtolower((string) $name)] = (string) $name;
        }

        $sorted = [];
        $visiting = [];

        $visit = static function (string $name) use (&$visit, &$sorted, &$visiting, $entries, $byKey): void {
            if (isset($sorted[$name]) || isset($visiting[$name])) {
                return; // уже разложен либо цикл — второй раз не заходим
            }
            $visiting[$name] = true;
            foreach ($entries[$name]['requires'] ?? [] as $dependency) {
                $dependencyName = $byKey[strtolower((string) $dependency)] ?? null;
                if ($dependencyName !== null && $dependencyName !== $name) {
                    $visit($dependencyName);
                }
            }
            unset($visiting[$name]);
            $sorted[$name] = $entries[$name];
        };

        foreach (array_keys($entries) as $name) {
            $visit((string) $name);
        }

        return $sorted;
    }
}
