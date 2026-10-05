<?php

declare(strict_types=1);

namespace MxPackages\Mirror;

use MxPackages\Http\Downloader;

/**
 * Разбор адреса зеркала в реализацию.
 *
 *   (пусто)                        локальный каталог-кэш
 *   /srv/packages-mirror           локальный каталог
 *   s3://bucket/ или s3://bucket/mirror/   бакет через aws-cli
 *   https://example.com/mirror/    HTTP-раздача, только чтение
 */
final class MirrorFactory
{
    /**
     * @param string $value     Адрес зеркала.
     * @param string $cachePath Каталог по умолчанию, он же кэш для S3 и HTTP.
     * @param string $httpAuth  `логин:пароль` для HTTP-зеркала.
     * @param string $awsCli    Исполняемый файл aws-cli.
     */
    public static function create(string $value, string $cachePath, string $httpAuth = '', string $awsCli = 'aws'): PackageMirrorInterface
    {
        $value = trim($value);
        $cache = new LocalPackageMirror(rtrim($cachePath, '/') . '/');

        if ($value === '') {
            return $cache;
        }

        if (preg_match('#^s3://([^/]+)/?(.*)$#i', $value, $matches)) {
            return new S3PackageMirror($matches[1], $matches[2], $cache, new AwsCli($awsCli));
        }

        if (preg_match('#^https?://#i', $value)) {
            return new HttpPackageMirror($value, $cache, new Downloader(), $httpAuth);
        }

        return new LocalPackageMirror($value);
    }
}
