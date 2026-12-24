# mxPackages

Пакетный менеджер MODX Revolution 2 по реестру, по образцу `composer.lock`.

Что и какой версии должно стоять на сайте, записано в `packages.lock.php` в репозитории
проекта. Команда `mxpackages` приводит сайт к реестру и сверяет каждый архив по sha256.
Архивы берутся из зеркала (локальный каталог, S3 или HTTP), а не у провайдера: новая
версия на modstore не меняет того, что встанет на сервере.

- MODX 2.8+, PHP 7.4+ с расширением curl;
- удаление пакетов оформляется миграцией [mxMigrations](https://github.com/ShevArtV/mxmigrations);
- настройка `mxpackages.block_manager_install` запрещает установку пакетов из админки.

Документация — [`core/components/mxpackages/docs/readme.txt`](core/components/mxpackages/docs/readme.txt),
пример конфига — [`docs/config.example.php`](core/components/mxpackages/docs/config.example.php),
инструкция для агента — [`docs/agents.md`](core/components/mxpackages/docs/agents.md).

## Важно при настройке

- Провайдер или зеркало по `http` работает только с `allow_http => true` в конфиге.
- `add` и `update` от провайдера требуют `--sha256`; сумму показывает план команды.
- Зеркалу S3 нужны права `s3:GetObject`, `s3:PutObject`, `s3:DeleteObject` и `s3:ListBucket`.
- После обновления с 1.0.x удалять пакет не раньше `opcache.revalidate_freq` или после перезагрузки PHP-FPM.

## Разработка

```bash
composer install
php7.4 vendor/bin/phpunit
```

Transport собирается штатным modxbuilder на стенде MODX 2:
`php modxbuilder/mxpackages/build/build.package.php` из корня стенда.
