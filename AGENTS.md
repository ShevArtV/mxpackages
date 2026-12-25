# mxPackages — инструкция для агента

MODX 2-пакет: реестр `packages.lock.php` + зеркало архивов + CLI. PHP 7.4+, без composer-зависимостей в рантайме.

## Где что

- `core/components/mxpackages/src/` — код: `Registry` (команды реестра), `Mirror` (каталог, S3, HTTP),
  `Modx` (процессоры и провайдеры), `Http`, `Cli`, `Guard`, `Support`.
- `core/components/mxpackages/docs/` — readme, changelog, пример конфига, `agents.md` (для агента на сайте).
- `modxbuilder/mxpackages/build/` — сборка; `modxbuilder/tools/` в git не входит, берётся из соседнего пакета.
- Плагин заводит и обновляет `build/resolvers/plugin.resolver.php`, не архив: приоритет и `disabled` — настройки сайта.
- `tests/` — PHPUnit 9.6; MODX подменён `tests/stubs/modX.php`.

## Спецификации: OpenSpec

Требования — `openspec/specs/<capability>/spec.md`. Смена поведения: сначала требование и сценарий
(`openspec/changes/<id>/`: proposal, tasks, дельты), затем тест, затем код; перед мержем — archive.
Багфикс, возвращающий описанное поведение, — тест на сценарий. Требования постановщика исполнитель не меняет.
Проверка: `openspec validate --all --strict --no-interactive`.

## Правила

- Репозиторий публичный: подробности об уязвимостях не писать в код, коммиты, changelog и спеки.
- Команда, меняющая что-либо, без `--apply` только показывает план.
- Всё пришедшее извне имя — через `Support\Signature` до первого обращения к диску.
- Проверки не гонять на настоящем зеркале, S3 и провайдерах.
- До сдачи: `composer analyse` (PHPStan), Infection (`infection.json5`), `bin/impact-diff.py` из БЗ.
- Нужен PHP с `curl`, `dom`, `mbstring`: `vendor/bin/phpunit` на 7.4 и 8.1–8.4.

## Выпуск

Версия — `modxbuilder/mxpackages/build/config/config.inc.php` и `install.package.php`; changelog; сборка
`php modxbuilder/mxpackages/build/build.package.php` из корня MODX 2; проверка итогового архива; тег и релиз GitHub.
