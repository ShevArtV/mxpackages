# registry Specification

## Purpose
Реестр `packages.lock.php`: чтение, запись, согласованность с зеркалом и сайтом.

## Requirements

### Requirement: Strict reading
The system SHALL отказывать при отсутствующем, повреждённом или содержащем недопустимые имена реестре; пустой список SHALL приниматься только у `lock` и первого `add`.

#### Scenario: Файла нет
- **WHEN** `install` выполнен с неверным путём реестра
- **THEN** ошибка и ненулевой код выхода

#### Scenario: Запись без суммы
- **WHEN** у записи нет `sha256`
- **THEN** этот пакет не ставится, ошибка называет его

### Requirement: Atomic writing
The system SHALL записывать реестр заменой файла целиком с сохранением прав и цели ссылки, а изменяющие команды SHALL выполняться по одной.

#### Scenario: Вторая команда
- **WHEN** идёт `install --apply`, запущен `add --apply`
- **THEN** вторая ждёт до 30 секунд и затем сообщает, что занято

### Requirement: Mirror before site, registry last
The system SHALL при `add`/`update` класть архив в зеркало до установки, а реестр записывать последним.

#### Scenario: Зеркало недоступно
- **WHEN** архив не удалось положить в зеркало
- **THEN** пакет не ставится, реестр прежний

### Requirement: Changed build needs consent
The system SHALL при смене суммы архива той же версии требовать `--force` в `add`, `update` и `lock`.

#### Scenario: Пересборка под тем же номером
- **WHEN** архив `foo-1.0.0-pl` отличается от записанного
- **THEN** отказ с двумя суммами
