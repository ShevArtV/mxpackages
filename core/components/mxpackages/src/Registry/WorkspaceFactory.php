<?php

declare(strict_types=1);

namespace MxPackages\Registry;

use MxPackages\Config\ProjectConfig;
use MxPackages\Http\Downloader;
use MxPackages\Log\Logger;
use MxPackages\Mirror\MirrorFactory;
use MxPackages\Modx\Installer;
use MxPackages\Modx\ProviderClient;

/**
 * Сборка рабочего окружения команд по конфигу проекта.
 */
final class WorkspaceFactory
{
    public static function create(\modX $modx, ProjectConfig $config): Workspace
    {
        $logger = new Logger($modx);
        $downloader = new Downloader(180, $config->allowHttp(), $config->maxDownloadBytes());
        $cachePath = $config->cachePath() ?? $modx->getOption('core_path') . 'packages-mirror/';

        return new Workspace(
            $modx,
            new LockFile($config->lockPath()),
            new Installer($modx, $logger, $config->afterInstall()),
            MirrorFactory::create($config->mirror(), $cachePath, $config->httpAuth(), $config->awsCli(), $downloader),
            new ProviderClient($modx, $logger, $downloader)
        );
    }

    /**
     * Каталог миграций mxMigrations по его конфигу; null — не подключён.
     */
    public static function migrationsDir(ProjectConfig $config, string $corePath): ?string
    {
        $file = $config->migrationsConfig();
        if ($file === null) {
            return null;
        }

        $autoload = $corePath . 'components/mxmigrations/autoload.php';
        if (!class_exists(\MxMigrations\Config\ProjectConfig::class) && is_file($autoload)) {
            require_once $autoload;
        }
        if (!class_exists(\MxMigrations\Config\ProjectConfig::class)) {
            throw new \RuntimeException('mxMigrations не установлен: нет ' . $autoload);
        }

        return \MxMigrations\Config\ProjectConfig::fromFile($file)->getMigrationsPath();
    }
}
