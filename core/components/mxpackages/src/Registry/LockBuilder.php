<?php

declare(strict_types=1);

namespace MxPackages\Registry;

use MxPackages\Support\Signature;

/**
 * Пересборка реестра по тому, что стоит на сайте (`lock`): baseline при
 * подключении сайта и аварийный инструмент.
 */
class LockBuilder
{
    /** @var Workspace */
    private $ws;

    /** @var InstalledState */
    private $state;

    public function __construct(Workspace $ws, InstalledState $state)
    {
        $this->ws = $ws;
        $this->state = $state;
    }

    /**
     * Без $apply — только план: ни реестр, ни зеркало не меняются.
     *
     * Без $force запись отклоняется, если реестр потерял бы пакет, которого на
     * сайте нет (его мог добавить коллега), или сменил бы сумму архива той же
     * версии (на других сайтах стоит прежняя сборка).
     *
     * Архив каждого пакета уходит в зеркало до записи в реестр. Из зеркала
     * ничего не удаляется: на прежние архивы могут ссылаться другие реестры.
     *
     * @return array{written: bool, entries: array<string, array<string, mixed>>, missing: array<int, string>, blocked: array<int, string>, warnings: array<int, string>}
     */
    public function rebuild(bool $apply = false, bool $force = false): array
    {
        $state = $this->state->packages();
        $current = $this->ws->lock()->readOrEmpty();
        $result = ['written' => false, 'entries' => [], 'missing' => [], 'blocked' => [], 'warnings' => []];

        foreach (array_keys($current) as $name) {
            if (!isset($state[strtolower((string) $name)])) {
                $result['missing'][] = (string) $name;
            }
        }

        foreach ($state as $item) {
            $key = LockFile::keyOf($current, $item['name']);
            $previous = $key !== null ? $current[$key] : [];
            $sameSignature = ($previous['signature'] ?? '') === $item['signature'];
            $entry = $this->entry($item, $sameSignature ? $previous : [], $result['warnings']);
            if ($entry === null) {
                continue;
            }
            if ($sameSignature && !empty($previous['sha256']) && $previous['sha256'] !== $entry['sha256']) {
                $result['blocked'][] = "{$item['name']}: у {$item['signature']} сменится сумма архива"
                    . " ({$previous['sha256']} → {$entry['sha256']})";
            }
            $result['entries'][$item['name']] = $entry;
        }
        $result['entries'] = LockFile::sortByDependencies($result['entries']);

        if (!$apply || (!$force && ($result['missing'] || $result['blocked']))) {
            return $result;
        }

        foreach ($result['entries'] as $name => $entry) {
            $source = $this->ws->installer()->packagesPath() . $entry['archive'];
            if (!is_readable($source)) {
                continue; // прежняя запись: архив уже в зеркале, о нём предупредили
            }
            $stored = $this->ws->putToMirror($source, $entry['archive']);
            if (!$stored['success']) {
                $result['warnings'][] = "{$name}: {$stored['message']}";
                $key = LockFile::keyOf($current, (string) $name);
                if ($key === null) {
                    unset($result['entries'][$name]);
                } else {
                    $result['entries'][$name] = $current[$key];
                }
            }
        }
        $this->ws->lock()->write($result['entries']);
        $result['written'] = true;

        return $result;
    }

    /**
     * Запись реестра по установленному пакету; null — зафиксировать нечего.
     *
     * @param array<string, mixed> $item     Строка InstalledState.
     * @param array<string, mixed> $previous Прежняя запись той же signature либо [].
     * @param array<int, string>   $warnings
     * @return array<string, mixed>|null
     */
    private function entry(array $item, array $previous, array &$warnings): ?array
    {
        if (!Signature::isValid($item['signature'])) {
            $warnings[] = Signature::printable($item['name']) . ': недопустимая signature, пакет пропущен';

            return null;
        }
        $archive = Signature::archive($item['signature']);
        $source = $this->ws->installer()->packagesPath() . $archive;
        if (!is_readable($source)) {
            $warnings[] = "{$item['name']}: архив {$archive} не найден в core/packages/, "
                . ($previous ? 'прежняя запись оставлена как есть' : 'пакет пропущен');

            return $previous ?: null;
        }

        $sha256 = (string) hash_file('sha256', $source);
        if ($item['sha256'] !== null && $item['sha256'] !== $sha256) {
            $warnings[] = "{$item['name']}: архив в core/packages/ не тот, из которого пакет поставлен";
        }

        return [
            'version' => $item['version'],
            'signature' => $item['signature'],
            // Ручная правка origin (например, выбор одного из двух провайдеров
            // modstore) переживает пересборку, если версия не сменилась.
            'origin' => !empty($previous['origin'])
                ? (string) $previous['origin']
                : $this->ws->providers()->originOf($item['provider']),
            'archive' => $archive,
            'sha256' => $sha256,
            'size' => filesize($source),
            'requires' => $item['requires'],
        ];
    }
}
