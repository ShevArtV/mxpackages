# mirror Specification

## Purpose
Зеркало архивов: каталог, S3 или HTTP (только чтение).

## Requirements

### Requirement: Shared mirror is append-only
The system SHALL NOT удалять архивы из зеркала командами `add`, `update`, `lock`, `remove`, а перезаписывать архив с другой суммой — только с `--force`. Исключение — архив, который положила эта же команда и который не установился: он SHALL быть убран, а перезаписанный — возвращён.

#### Scenario: Обновление пакета
- **WHEN** `update` поднял версию
- **THEN** архив прежней версии остаётся в зеркале

#### Scenario: Одновременная запись
- **WHEN** два процесса кладут под одним именем разные архивы без `--force`
- **THEN** один получает отказ, архив цел

#### Scenario: Архив не установился
- **WHEN** `add` положил архив в зеркало, а установка не удалась
- **THEN** архива в зеркале нет; архив, лежавший там раньше, цел

### Requirement: Explicit mirror cleanup
The system SHALL чистить только локальное зеркало командой `mirror-prune`: план по умолчанию, удаление с `--apply`; архивы своего реестра и реестров из `--also` SHALL сохраняться.

#### Scenario: Чистка общего зеркала
- **WHEN** `mirror-prune --keep=0 --also=/srv/other/packages.lock.php --apply`
- **THEN** удалены только архивы, которых нет ни в одном из реестров

### Requirement: Unknown state is an error
The system SHALL различать «объекта нет» и «узнать не удалось»; во втором случае запись SHALL прекращаться с ошибкой.

#### Scenario: S3 отказал в доступе
- **WHEN** проверка объекта завершилась не ответом 404
- **THEN** `add` и `publish` возвращают ошибку и ничего не заливают

#### Scenario: Метка суммы неверна
- **WHEN** содержимое объекта не соответствует его метке
- **THEN** `publish` сообщает об ошибке

### Requirement: Credentials stay out of output
The system SHALL NOT принимать логин и пароль в адресе зеркала и SHALL NOT выводить их.

#### Scenario: Пароль в адресе
- **WHEN** адрес зеркала вида `https://user:pass@host/`
- **THEN** отказ с подсказкой про `http_auth`, без пароля в тексте

### Requirement: Mirror accepts only the verified archive
The system SHALL класть в зеркало только файл, сумма которого равна сумме записи реестра.

#### Scenario: Файл сменился
- **WHEN** к моменту записи в зеркало сумма файла отличается от записи
- **THEN** отказ, зеркало прежнее
