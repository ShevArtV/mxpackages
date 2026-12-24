# commands Specification

## Purpose
Общее поведение команд CLI: план по умолчанию, строгий разбор ключей, владелец файлов.

## Requirements

### Requirement: Plan by default
The system SHALL без `--apply` не менять сайт, реестр, зеркало и миграции в командах `install`, `reinstall`, `add`, `update`, `remove`, `lock`, `publish`, `prune`, `mirror-prune`, `providers`. `warm` заполняет только кэш.

#### Scenario: Удаление без --apply
- **WHEN** `remove foo`
- **THEN** показан план; миграции, реестр и сайт прежние

#### Scenario: Удаление с --apply
- **WHEN** `remove foo --apply`
- **THEN** записана миграция, пакет убран из реестра и снят с сайта, архив в зеркале остаётся

### Requirement: Strict arguments
The system SHALL отклонять неизвестные ключи, пустые значения и непонятные значения флагов.

#### Scenario: Отрицательное значение флага
- **WHEN** `install --apply=false`
- **THEN** выполняется план; `--apply=maybe` — ошибка

#### Scenario: Опечатка
- **WHEN** `install --aply`
- **THEN** ошибка со списком ключей команды, код 1

### Requirement: File owner
The system SHALL при запуске от root на сайте другого владельца отказывать без `--allow-root`, при ином несовпадении — предупреждать.

#### Scenario: Запуск от root
- **WHEN** root запускает команду, `core/cache` принадлежит `www-data`
- **THEN** отказ до загрузки MODX

### Requirement: Safe pruning
The system SHALL в `prune` принимать целое `--keep` ≥ 0 и не удалять `core`, установленные версии и версии реестра.

#### Scenario: Установлена не самая новая
- **WHEN** установлена 1.0.0, рядом архивы 1.1.0 и 1.2.0, `prune --keep=0 --apply`
- **THEN** 1.0.0 остаётся
