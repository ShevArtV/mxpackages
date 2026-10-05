<?php

declare(strict_types=1);

namespace MxPackages\Registry;

/**
 * Снять пакет с сайта (`remove`): миграция удаления + запись из реестра.
 *
 * Удаление сносит таблицы и элементы пакета и повторного применения не
 * требует — его место в журнале миграций mxMigrations: так оно доедет до
 * каждого сервера ровно один раз, тем же путём, что и остальные изменения.
 */
class PackageRemover
{
    /** @var Workspace */
    private $ws;

    /** @var callable(string $slug, string $body): string Пишет миграцию, возвращает путь. */
    private $writer;

    /** @var string|null Каталог миграций; null — mxMigrations не подключён. */
    private $migrationsDir;

    /** @var string */
    private $modxRoot;

    /** @var int */
    private $userId;

    public function __construct(Workspace $ws, ?string $migrationsDir, string $modxRoot, int $userId, ?callable $writer = null)
    {
        $this->ws = $ws;
        $this->migrationsDir = $migrationsDir;
        $this->modxRoot = $modxRoot;
        $this->userId = $userId;
        $this->writer = $writer ?: static function (string $slug, string $body) use ($migrationsDir): string {
            return (new \MxMigrations\Core\MigrationWriter((string) $migrationsDir))->write($slug, $body);
        };
    }

    /**
     * @param bool $apply Снять пакет и на этом сайте, не дожидаясь прогона миграций.
     * @return array{success: bool, message: string, migration: string|null}
     */
    public function remove(string $name, bool $apply = false): array
    {
        if ($this->migrationsDir === null) {
            return self::fail('не задан migrations_config: удаление оформляется миграцией mxMigrations');
        }

        $lock = $this->ws->lock()->read();
        $key = LockFile::keyOf($lock, $name);
        if ($key === null) {
            return self::fail("пакета {$name} нет в реестре");
        }
        $entry = $lock[$key];
        $slug = 'uninstall_' . trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower($key)), '_');

        try {
            $migration = ($this->writer)($slug, $this->migrationBody($key));
        } catch (\Throwable $e) {
            return self::fail('миграция не записана: ' . $e->getMessage());
        }

        unset($lock[$key]);
        $this->ws->lock()->write($lock);
        $dropped = $this->ws->dropFromMirror((string) ($entry['archive'] ?? ''));

        $message = 'миграция создана, запись из реестра убрана' . ($dropped !== '' ? ', ' . $dropped : '');
        if ($apply) {
            $message .= ', пакет снят: ' . implode('; ', $this->ws->installer()->uninstall([$key]));
        } else {
            $message .= '; примени миграцию, чтобы снять пакет на этом сайте';
        }

        return ['success' => true, 'message' => $message, 'migration' => basename($migration)];
    }

    /**
     * Тело миграции — старой конвенции, с собственным подъёмом MODX.
     *
     * Процессору `workspace/packages/uninstall` нужны контекст `mgr` и
     * пользователь с правами, а раннер mxMigrations поднимает MODX в `web`, и
     * повторный `initialize()` в MODX 2 контекст не переключает. Файл с
     * `MODX_API_MODE` раннер запускает отдельным процессом — там бутстрап и
     * отрабатывает. Путь к `config.core.php` относительный: каталог сайта на
     * разных серверах разный.
     */
    public function migrationBody(string $packageName): string
    {
        $name = var_export($packageName, true);
        $config = var_export('/' . self::relativePath((string) $this->migrationsDir, $this->modxRoot) . 'config.core.php', true);
        $user = $this->userId;

        return <<<PHP
<?php

/**
 * Удаление пакета {$packageName}.
 *
 * Сгенерировано `mxpackages remove`: удаление сносит таблицы и элементы пакета и
 * повторного применения не требует, поэтому оформлено миграцией.
 */

if (PHP_SAPI !== 'cli') {
    die('CLI only');
}

define('MODX_API_MODE', true);
require_once __DIR__ . {$config};
require_once MODX_CORE_PATH . 'model/modx/modx.class.php';

\$modx = new modX();
\$modx->initialize('mgr');
\$modx->getService('error', 'error.modError');
\$modx->user = \$modx->getObject('modUser', {$user});
require_once MODX_CORE_PATH . 'components/mxpackages/autoload.php';

\$installer = new \\MxPackages\\Modx\\Installer(\$modx, new \\MxPackages\\Log\\Logger(\$modx));
\$failed = false;
foreach (\$installer->uninstall([{$name}]) as \$package => \$result) {
    echo \$package . ': ' . \$result . PHP_EOL;
    \$failed = \$failed || strpos(\$result, 'не удалось') === 0;
}
exit(\$failed ? 1 : 0);

PHP;
    }

    /**
     * Путь от каталога $from до каталога $to со слэшем на конце (`../../`).
     */
    public static function relativePath(string $from, string $to): string
    {
        $split = static function (string $path): array {
            $real = realpath($path);

            return array_values(array_filter(explode('/', $real !== false ? $real : $path), 'strlen'));
        };
        $fromParts = $split($from);
        $toParts = $split($to);

        while ($fromParts && $toParts && $fromParts[0] === $toParts[0]) {
            array_shift($fromParts);
            array_shift($toParts);
        }

        $relative = str_repeat('../', count($fromParts)) . implode('/', $toParts);

        return $relative === '' ? '' : rtrim($relative, '/') . '/';
    }

    /**
     * @return array{success: bool, message: string, migration: null}
     */
    private static function fail(string $message): array
    {
        return ['success' => false, 'message' => $message, 'migration' => null];
    }
}
