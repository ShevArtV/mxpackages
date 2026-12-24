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
     * Пакет не записывается (refused), если архив в core/packages/ не тот, из
     * которого он поставлен, если его установка прервана или архив не лёг в
     * зеркало; прежняя запись остаётся. $force снимает только первое.
     *
     * Архив каждого пакета уходит в зеркало до записи в реестр. Из зеркала
     * ничего не удаляется: на прежние архивы могут ссылаться другие реестры.
     *
     * @return array{written: bool, entries: array<string, array<string, mixed>>, missing: array<int, string>, blocked: array<int, string>, refused: array<int, string>, warnings: array<int, string>, notices: array<int, string>}
     */
    public function rebuild(bool $apply = false, bool $force = false): array
    {
        $state = $this->state->packages();
        $current = $this->ws->lock()->readOrEmpty();
        $result = ['written' => false, 'entries' => [], 'missing' => [], 'blocked' => [], 'refused' => [], 'warnings' => [], 'notices' => []];
        $marks = $this->ws->installer()->pending()->all();
        $unknown = [];
        $retained = [];

        foreach (array_keys($current) as $name) {
            if (!isset($state[strtolower((string) $name)])) {
                $result['missing'][] = (string) $name;
            }
        }

        foreach ($state as $item) {
            $key = LockFile::keyOf($current, $item['name']);
            $previous = $key !== null ? $current[$key] : [];
            $sameSignature = ($previous['signature'] ?? '') === $item['signature'];
            $refusal = $this->refusal($item, $marks, $force);
            if ($refusal !== null) {
                $result['refused'][] = Signature::printable($item['name']) . ": {$refusal}";
                if ($key !== null) {
                    $result['entries'][$key] = $previous;
                    $retained[$key] = true;
                }
                continue;
            }
            $entry = $this->entry($item, $sameSignature ? $previous : [], $result['warnings']);
            if ($entry === null) {
                continue;
            }
            if ($sameSignature && !empty($previous['sha256']) && $previous['sha256'] !== $entry['sha256']) {
                $result['blocked'][] = "{$item['name']}: у {$item['signature']} сменится сумма архива"
                    . " ({$previous['sha256']} → {$entry['sha256']})";
            }
            if ($item['sha256'] === null) {
                $unknown[] = $item['name'];
            }
            $result['entries'][$item['name']] = $entry;
        }
        if ($unknown) {
            $result['notices'][] = 'сумма при установке не записана, принят архив из core/packages/: ' . implode(', ', $unknown);
        }
        $result['entries'] = LockFile::sortByDependencies($result['entries']);

        if (!$apply || (!$force && ($result['missing'] || $result['blocked']))) {
            return $result;
        }

        $stored = 0;
        foreach ($result['entries'] as $name => $entry) {
            $source = $this->ws->installer()->packagesPath() . $entry['archive'];
            if (isset($retained[$name]) || !is_readable($source)) {
                continue; // прежняя запись: о ней уже сказано
            }
            $put = $this->ws->mirror()->put($source, (string) $entry['archive'], (string) $entry['sha256'], false);
            if ($put['success']) {
                $stored++;
                continue;
            }
            $result['refused'][] = "{$name}: {$put['message']}";
            $key = LockFile::keyOf($current, (string) $name);
            unset($result['entries'][$name]);
            if ($key !== null) {
                $result['entries'][$key] = $current[$key];
            }
        }
        // Писать нечего: ни один пакет не зафиксирован, и причина уже названа.
        if ($stored === 0 && ($result['refused'] || $result['warnings'])) {
            return $result;
        }
        $this->ws->lock()->write(LockFile::sortByDependencies($result['entries']));
        $result['written'] = true;

        return $result;
    }

    /**
     * Почему пакет нельзя фиксировать; null — можно.
     *
     * @param array<string, mixed>  $item  Строка InstalledState.
     * @param array<string, string> $marks Прерванные установки.
     */
    private function refusal(array $item, array $marks, bool $force): ?string
    {
        if (!Signature::isValid($item['signature'])) {
            return null; // пропустит entry()
        }
        $interrupted = $marks[strtolower(Signature::identifier($item['signature']))] ?? null;
        if ($interrupted !== null) {
            return "установка или удаление {$interrupted} прервано — сначала почини: install --apply или add --apply";
        }
        $source = $this->ws->installer()->packagesPath() . Signature::archive($item['signature']);
        if ($force || $item['sha256'] === null || !is_readable($source)) {
            return null;
        }
        $actual = (string) hash_file('sha256', $source);

        return $actual === $item['sha256'] ? null : "архив {$item['signature']} в core/packages/ не тот, из которого пакет поставлен"
            . " (при установке {$item['sha256']}, сейчас {$actual}). Верни его: reinstall --apply; если замена намеренная — --force";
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
