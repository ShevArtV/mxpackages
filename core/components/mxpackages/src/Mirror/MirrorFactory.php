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
     * @param Downloader|null $downloader Чем качать с HTTP-зеркала; null — только https.
     * @throws \InvalidArgumentException Адрес не годится.
     */
    public static function create(
        string $value,
        string $cachePath,
        string $httpAuth = '',
        string $awsCli = 'aws',
        ?Downloader $downloader = null
    ): PackageMirrorInterface {
        $value = trim($value);
        $cache = new LocalPackageMirror(rtrim($cachePath, '/') . '/');

        if ($value === '') {
            return $cache;
        }

        if (preg_match('#^s3://([^/]+)/?(.*)$#i', $value, $matches)) {
            return new S3PackageMirror($matches[1], $matches[2], $cache, new AwsCli($awsCli));
        }

        if (preg_match('#^https?://#i', $value)) {
            $downloader = $downloader ?? new Downloader();
            if (preg_match('#^[^/]*//[^/]*@#', $value)) {
                throw new \InvalidArgumentException('логин и пароль зеркала указываются в http_auth, а не в адресе');
            }
            if (($refusal = $downloader->refusal($value)) !== null) {
                throw new \InvalidArgumentException('зеркало: ' . $refusal);
            }

            return new HttpPackageMirror($value, $cache, $downloader, $httpAuth);
        }

        return new LocalPackageMirror($value);
    }
}
