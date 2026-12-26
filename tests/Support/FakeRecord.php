<?php

declare(strict_types=1);

namespace MxPackages\Tests\Support;

/** Запись базы: до save() в таблице её нет. */
final class FakeRecord
{
    /** @var array<string, mixed> */
    public $fields;

    /** @var bool fromArray вызван с записью ключевых полей */
    public $keysSet = false;

    /** @var array<string, bool> изменённые поля, как в xPDO */
    public $dirty = [];

    /** @var bool */
    public $removed = false;

    /** @var bool */
    public $removable = true;

    /** @var callable|null function (self $record): bool */
    public $onSave;

    public function __construct(array $fields = [], ?callable $onSave = null)
    {
        $this->fields = $fields;
        $this->onSave = $onSave;
    }

    public function get(string $field)
    {
        return $this->fields[$field] ?? null;
    }

    public function set(string $field, $value): void
    {
        if ($this->get($field) !== $value) {
            $this->dirty[$field] = true;
        }
        $this->fields[$field] = $value;
    }

    public function isDirty(string $field): bool
    {
        return isset($this->dirty[$field]);
    }

    public function fromArray(array $fields, string $prefix = '', bool $setPrimaryKeys = false, bool $rawValues = false): void
    {
        $this->fields = $fields + $this->fields;
        $this->keysSet = $setPrimaryKeys;
    }

    public function remove(): bool
    {
        return $this->removed = $this->removable;
    }

    public function save(): bool
    {
        return $this->onSave === null || ($this->onSave)($this);
    }
}
