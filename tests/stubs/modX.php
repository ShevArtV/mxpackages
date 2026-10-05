<?php

/**
 * Минимальная подмена modX для юнит-тестов: настройки и журнал.
 * Всё, что ходит в базу, тесты подменяют своими наследниками.
 */
class modX
{
    public const LOG_LEVEL_ERROR = 1;
    public const LOG_LEVEL_WARN = 2;
    public const LOG_LEVEL_INFO = 3;

    /** @var array<string, mixed> */
    public $config;

    /** @var array<int, array{int, string}> */
    public $logged = [];

    /** @var array<string, array<int, object>> */
    public $objects = [];

    public function __construct(array $config = [])
    {
        $this->config = $config;
    }

    public function getOption($key, $options = null, $default = null)
    {
        return array_key_exists($key, $this->config) ? $this->config[$key] : $default;
    }

    public function log($level, $message)
    {
        $this->logged[] = [$level, $message];
    }

    public function getService($name, $class = '', $path = '')
    {
        return null;
    }

    public function getObject($class, $criteria = null)
    {
        foreach ($this->objects[$class] ?? [] as $object) {
            $match = true;
            foreach ((array) $criteria as $field => $value) {
                if ($object->get($field) !== $value) {
                    $match = false;
                }
            }
            if ($match) {
                return $object;
            }
        }

        return null;
    }

    public function getIterator($class, $criteria = null)
    {
        return new ArrayIterator($this->objects[$class] ?? []);
    }
}
