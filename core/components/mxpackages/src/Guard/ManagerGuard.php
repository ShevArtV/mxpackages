<?php

declare(strict_types=1);

namespace MxPackages\Guard;

use MxPackages\Log\Logger;

/**
 * Защита от случайной установки пакетов из админки мимо реестра.
 *
 * Пакет, поставленный кликом в «Установщике», не попадает в реестр — и сайт с
 * ним больше не собрать заново. Запрос к процессору отбивается до его запуска,
 * на `OnMODXInit`, в том числе у пользователя с `sudo`.
 *
 * Это защита от ошибки, а не граница прав: кто может править плагины и файлы,
 * снимет и её. Запретить установку по-настоящему — политикой доступа MODX.
 *
 * Включается настройкой `mxpackages.block_manager_install`. CLI не трогается
 * никогда: `mxpackages` ходит теми же процессорами.
 */
final class ManagerGuard
{
    public const SETTING = 'mxpackages.block_manager_install';

    /** Процессоры ядра, где разрешено только чтение: пакеты, провайдеры и корень раздела. */
    private const SECTION = '#^workspace/([^/]*$|.*(packages|providers))#';

    /** Пространства имён: удаление своего унесло бы и настройку. */
    private const NAMESPACES = '#^workspace/namespace/(.*/)?(?!get)[^/]+$#';

    /** Чтение: списки и карточки. Всё остальное в разделе меняет сайт. */
    private const READ = [
        'workspace/getlist',
        'workspace/view',
        'workspace/packages/get',
        'workspace/packages/getlist',
        'workspace/packages/getattribute',
        'workspace/packages/getdependencies',
        'workspace/packages/view',
        'workspace/packages/version/getlist',
        'workspace/packages/rest/getinfo',
        'workspace/packages/rest/getlist',
        'workspace/packages/rest/getnodes',
        'workspace/providers/get',
        'workspace/providers/getlist',
    ];

    /** Разделы, через которые меняются настройки: системы, контекста, группы, пользователя. */
    private const SETTINGS = '#^(system/settings|context|security)/(.*/)?(?!get)[^/]+$#';

    /** @var \modX */
    private $modx;

    public function __construct(\modX $modx)
    {
        $this->modx = $modx;
    }

    public function guard(): void
    {
        if (PHP_SAPI === 'cli') {
            return;
        }

        $denied = null;
        foreach ([$_REQUEST, $_POST, $_GET] as $params) {
            $action = isset($params['action']) && is_string($params['action']) ? $params['action'] : '';
            $denied = $denied ?? self::denied((string) ($_SERVER['SCRIPT_FILENAME'] ?? ''), $action, $params + $_POST + $_GET);
        }
        if ($denied === null) {
            return;
        }

        $message = 'Пакеты на этом сайте ставятся только через реестр mxPackages (CLI), не из админки.'
            . " ({$denied})";
        $this->log($message);

        if (!headers_sent()) {
            header('Content-Type: application/json; charset=UTF-8');
        }
        echo json_encode(['success' => false, 'message' => $message, 'total' => 0, 'data' => [], 'object' => []], JSON_UNESCAPED_UNICODE);
        exit;
    }

    /**
     * Чистое решение: запрещённый процессор либо null.
     *
     * Скрипт в решении не участвует намеренно: каталог коннекторов переименовывают,
     * а законного запроса с таким action вне коннекторов не бывает.
     *
     * @param array<mixed> $params Параметры запроса.
     */
    public static function denied(string $script, string $action, array $params = []): ?string
    {
        $action = self::normalize($action);
        if (preg_match(self::SECTION, $action)) {
            return in_array($action, self::READ, true) ? null : $action;
        }

        $own = (preg_match(self::SETTINGS, $action) && self::mentions($params, '\.'))
            || (preg_match(self::NAMESPACES, $action) && self::mentions($params, '$'));

        return $own ? $action : null;
    }

    /** Привести action к одному написанию — так, как его в итоге прочтут ядро и файловая система. */
    private static function normalize(string $action): string
    {
        $action = (string) preg_replace('/\.{2,}/', '', str_replace('\\', '/', strtolower(trim($action))));

        return implode('/', array_filter(explode('/', $action), static function (string $part): bool {
            return trim($part) !== '' && $part !== '.';
        }));
    }

    /**
     * Есть ли среди имён и значений запроса имя пакета, за которым следует $tail.
     *
     * @param mixed $value
     */
    private static function mentions($value, string $tail, int $depth = 0): bool
    {
        if (is_array($value)) {
            foreach ($value as $key => $item) {
                if (self::isOwn((string) $key, $tail) || self::mentions($item, $tail, $depth)) {
                    return true;
                }
            }

            return false;
        }
        if (!is_string($value)) {
            return false;
        }
        foreach (explode(',', $value) as $item) {
            if (self::isOwn($item, $tail)) {
                return true;
            }
        }
        $decoded = $depth < 3 && preg_match('/^\s*[\[{"]/', $value) ? json_decode($value, true) : null;

        return $decoded !== null && self::mentions($decoded, $tail, $depth + 1);
    }

    /**
     * Прочтёт ли база строку как имя пакета: сравнение в ней не различает регистр
     * и диакритику и не видит управляющих символов.
     */
    private static function isOwn(string $value, string $tail): bool
    {
        $letters = array_map(static function (string $letter): string {
            return "(?:{$letter}|[^\\x00-\\x7f])";
        }, array_merge(str_split('mxpackages'), [$tail]));
        $skip = '[^\\x21-\\x7e]*';

        // Не UTF-8 — false: что прочтёт база, неизвестно, поэтому тоже отказ.
        return preg_match('/^' . $skip . implode($skip, $letters) . '/iu', $value) !== 0;
    }

    /** Анонимные запросы в журнал не пишутся: иначе его наполнит любой посетитель. */
    private function log(string $message): void
    {
        $user = isset($this->modx->user) && is_object($this->modx->user) ? $this->modx->user : null;
        if ($user === null || (int) $user->get('id') < 1) {
            return;
        }
        (new Logger($this->modx))->error('Отбито: ' . $message, ['user' => (string) $user->get('username')]);
    }
}
