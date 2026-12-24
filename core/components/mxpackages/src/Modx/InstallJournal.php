<?php

declare(strict_types=1);

namespace MxPackages\Modx;

/**
 * Что MODX записал в журнал за время установки.
 *
 * Процессор сообщает об успехе, даже если резолвер вернул `false`: узнать об этом
 * можно только по записи в журнале.
 */
final class InstallJournal
{
    /** Записи xPDO о резолвере и скрипте пакета, завершившихся неуспешно. */
    private const FAILED = '#xPDOVehicle resolver failed|xPDOScriptVehicle execution failed#';

    /** @var array<int, string> */
    private $errors = [];

    /**
     * Выполнить $action, перехватив журнал MODX.
     *
     * @return mixed Результат $action.
     */
    public function capture(\modX $modx, callable $action)
    {
        $records = [];
        $target = $modx->setLogTarget(['target' => 'ARRAY_EXTENDED', 'options' => ['var' => &$records]]);
        try {
            return $action();
        } finally {
            $modx->setLogTarget($target);
            foreach ($records as $record) {
                if (($record['level'] ?? '') === 'ERROR') {
                    $this->errors[] = trim(strip_tags((string) ($record['msg'] ?? '')));
                }
            }
        }
    }

    /** @return array<int, string> */
    public function errors(): array
    {
        return $this->errors;
    }

    public function resolverFailed(): bool
    {
        return preg_grep(self::FAILED, $this->errors) !== [];
    }

    /** Хвост сообщения для человека; пустая строка — ошибок не было. */
    public function summary(): string
    {
        return $this->errors === [] ? '' : '; ⚠️ ошибок в журнале MODX за установку: ' . count($this->errors)
            . ' (' . implode(' | ', array_slice(array_unique($this->errors), 0, 3)) . ')';
    }
}
