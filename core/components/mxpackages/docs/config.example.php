<?php

/**
 * Конфиг mxPackages. Положите его в репозиторий проекта рядом с реестром и
 * передавайте команде: mxpackages status --config=<путь>
 * (или задайте путь переменной окружения MXPACKAGES_CONFIG).
 *
 * Относительные пути считаются от каталога этого файла.
 */

return [
    // Каталог MODX, где лежит config.core.php.
    'modx_root' => '../',

    // Реестр и список провайдеров (по умолчанию — рядом с конфигом).
    'lock' => 'packages.lock.php',
    'providers' => 'providers.php',

    // Зеркало архивов; разово переопределяется переменной MXPACKAGES_MIRROR.
    //   ''                          — локальный кэш core/packages-mirror/;
    //   '/srv/packages-mirror/'     — локальный каталог;
    //   's3://bucket/packages/'     — бакет S3, нужен aws-cli с правом чтения;
    //   'https://host/packages/'    — HTTP(S), только чтение.
    'mirror' => '',

    // 'логин:пароль' для HTTP-зеркала за basic auth. Не храните пароль в git:
    // читайте его из окружения сервера.
    'http_auth' => (string) getenv('MXPACKAGES_HTTP_AUTH'),

    // Разрешить http:// для зеркала и провайдеров. По умолчанию — только https:
    // по http пароль зеркала и ключ провайдера идут открытым текстом.
    'allow_http' => false,

    // Ставить от провайдера только архив, сумма которого подтверждена ключом
    // --sha256: add/update без --apply показывает её в плане.
    'confirm_sha256' => true,

    // Предел размера одного скачиваемого архива в байтах; 0 — 256 МБ.
    'max_download_bytes' => 0,

    // Локальный кэш удалённого зеркала (по умолчанию core/packages-mirror/).
    'cache_path' => '',

    // Путь к aws-cli, если его нет в PATH.
    'aws_cli' => 'aws',

    // Конфиг mxMigrations: туда команда remove пишет миграцию удаления.
    'migrations_config' => '',

    // Пользователь для процессоров установки: нужно право packages.
    'user' => 1,

    // Обработчики после установки пакета: function (modX $modx, string $signature): string.
    // Возвращённая строка дописывается к сообщению об установке.
    'after_install' => [],
];
