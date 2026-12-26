<?php

declare(strict_types=1);

namespace MxPackages\Modx;

/**
 * Замена $modx->pluginCache на время смены пакетов: строка плагина читается из
 * базы в момент вызова события.
 *
 * Прежний массив отдаёт код, загруженный до установки, и OnCacheUpdate записывает
 * его в core/cache/includes/. Пустой массив ещё хуже: ядро берёт плагин через
 * getObject(), а такой объект со статическим файлом сам себя сохраняет
 * (modElement::getContent()). Если плагин подписан на OnPluginSave или
 * OnPluginBeforeSave, сохранение вызывает его снова — и так без конца.
 * Из строки ядро создаёт новый объект, его оно не сохраняет.
 *
 * @implements \ArrayAccess<int|string, array<string, mixed>>
 */
class LivePlugins implements \ArrayAccess
{
    /** @var \modX */
    private $modx;

    public function __construct(\modX $modx)
    {
        $this->modx = $modx;
    }

    /** @param int|string $id */
    public function offsetExists($id): bool
    {
        return $this->offsetGet($id) !== [];
    }

    /**
     * @param int|string $id
     * @return array<string, mixed> пусто — плагина в базе нет
     */
    public function offsetGet($id): array
    {
        $this->modx->loadClass('modScript');
        $query = $this->modx->newQuery('modPlugin', ['id' => (int) $id]);
        $query->select($this->modx->getSelectColumns('modPlugin', 'modPlugin'));
        // @phpstan-ignore booleanNot.alwaysFalse (prepare() возвращает false при ошибке базы)
        if (!$query->prepare() || !$query->stmt->execute()) {
            return [];
        }

        return $query->stmt->fetch(\PDO::FETCH_ASSOC) ?: [];
    }

    /** Строки живут в базе: запись в кэш ничего не меняет. */
    public function offsetSet($id, $row): void
    {
    }

    public function offsetUnset($id): void
    {
    }
}
