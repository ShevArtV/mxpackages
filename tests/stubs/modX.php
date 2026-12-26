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

    /** @var array<int, array{string, array}> вызовы процессоров по порядку */
    public $processors = [];

    /** @var callable|null function (string $action, array $properties, modX $modx): ?string — текст ошибки */
    public $onProcessor;

    /** @var array<int, array<string, mixed>> таблица modx_site_plugins: id => строка */
    public $pluginRows = [];

    /** @var bool */
    public $dbFails = false;

    /** @var array<int|string, array<string, mixed>>|ArrayAccess плагины, загруженные в начале процесса */
    public $pluginCache = [];

    /** @var array<string, string> */
    public $version = ['code_name' => 'revolution', 'full_version' => '2.8.8-pl'];

    /** @var string */
    public $uuid = 'uuid';

    /** @var mixed */
    public $logTarget = 'ECHO';

    public function __construct(array $config = [])
    {
        $this->config = $config;
    }

    public function getOption($key, $options = null, $default = null)
    {
        return array_key_exists($key, $this->config) ? $this->config[$key] : $default;
    }

    public function setOption($key, $value)
    {
        $this->config[$key] = $value;
    }

    public function getVersionData()
    {
        return $this->version;
    }

    public function setLogTarget($target)
    {
        $old = $this->logTarget;
        $this->logTarget = $target;

        return $old;
    }

    public function escape($name)
    {
        return $name;
    }

    public function quote($value)
    {
        return $value;
    }

    /** @var array<int, string> */
    public $loadedClasses = [];

    /** @var array<int, mixed> условия запросов newQuery() */
    public $queries = [];

    public function loadClass($class)
    {
        $this->loadedClasses[] = $class;

        return $class;
    }

    public function getSelectColumns($class)
    {
        return "{$class}.*";
    }

    public function newQuery($class, $criteria = null)
    {
        $this->queries[] = $criteria;
        $row = $class === 'modPlugin' ? ($this->pluginRows[$criteria['id'] ?? 0] ?? false) : false;

        return new class($row, $this->dbFails) {
            public $criteria = [];
            public $columns = '';
            public $stmt;

            public function __construct($row, $fails)
            {
                $this->stmt = new class($row, $fails) {
                    private $row;
                    private $fails;

                    public function __construct($row, $fails)
                    {
                        $this->row = $row;
                        $this->fails = $fails;
                    }

                    public function execute()
                    {
                        return !$this->fails;
                    }

                    public function fetch($mode)
                    {
                        if ($this->fails) {
                            throw new LogicException('чтение невыполненного запроса');
                        }

                        return $this->row;
                    }
                };
            }

            public function where($criteria)
            {
                $this->criteria = $criteria;
            }

            public function select($columns)
            {
                $this->columns = $columns;
            }

            public function prepare()
            {
                return $this->columns !== '';
            }
        };
    }

    public function runProcessor($action, $properties = [], $options = [])
    {
        $this->processors[] = [$action, $properties];
        $error = $this->onProcessor !== null ? ($this->onProcessor)($action, $properties, $this) : null;

        return new class($error) {
            private $error;

            public function __construct($error)
            {
                $this->error = $error;
            }

            public function isError()
            {
                return $this->error !== null;
            }

            public function getMessage()
            {
                return (string) $this->error;
            }
        };
    }

    public function log($level, $message)
    {
        if (is_array($this->logTarget) && isset($this->logTarget['options']['var'])) {
            $this->logTarget['options']['var'][] = ['level' => $level === self::LOG_LEVEL_ERROR ? 'ERROR' : 'INFO', 'msg' => $message];
        }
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
        $objects = $this->objects[$class] ?? [];
        $where = is_object($criteria) ? $criteria->criteria : [];
        $name = preg_match('/^UCASE\(package_name\) = UCASE\((.*)\)$/s', (string) ($where[0][0] ?? ''), $m) ? $m[1] : null;

        return new ArrayIterator(array_values(array_filter($objects, static function ($object) use ($where, $name): bool {
            return (!array_key_exists('installed:IS NOT', $where) || $object->get('installed') !== null)
                && ($name === null || strcasecmp((string) $object->get('package_name'), $name) === 0);
        })));
    }
}
