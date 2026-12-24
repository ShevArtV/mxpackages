<?php

declare(strict_types=1);

namespace MxPackages\Modx;

use MxPackages\Support\Files;
use MxPackages\Support\Signature;

/**
 * Отметки о начатых и не законченных установках: пакет => signature.
 *
 * Файл лежит рядом с блокировкой в `core/packages/`, а не в базе: отметка
 * описывает файлы и элементы этой площадки и не должна ездить с копией базы.
 */
final class PendingInstalls
{
    private const FILE = '.mxpackages.pending.php';

    /** Первая строка файла: открытый из веба, он ничего не покажет. */
    private const HEADER = "<?php exit; ?>\n";

    /** @var string */
    private $path;

    public function __construct(string $packagesPath)
    {
        $this->path = $packagesPath . self::FILE;
    }

    public function path(): string
    {
        return $this->path;
    }

    /**
     * @return array<string, string> идентификатор пакета в нижнем регистре => signature
     * @throws \RuntimeException Файл не читается.
     */
    public function all(): array
    {
        clearstatcache(true, $this->path);
        if (!file_exists($this->path)) {
            return [];
        }
        $content = (string) @file_get_contents($this->path);
        $marks = strpos($content, self::HEADER) === 0 ? json_decode(substr($content, strlen(self::HEADER)), true) : null;
        $valid = is_array($marks) && $marks !== [];
        foreach ($valid ? $marks : [] as $signature) {
            $valid = $valid && is_string($signature) && Signature::isValid($signature);
        }
        if (!$valid) {
            throw new \RuntimeException("файл отметок о прерванных установках повреждён или недоступен: {$this->path}."
                . ' Проверьте права; если файл испорчен — удалите его и поставьте последние менявшиеся пакеты заново: reinstall <пакет> --apply');
        }

        return $marks;
    }

    /** Signature, установка которой не закончена; null — отметки нет. */
    public function of(string $identifier): ?string
    {
        return $this->all()[strtolower($identifier)] ?? null;
    }

    /** Отметить начало установки. Возвращает прежнюю отметку пакета — для restore(). */
    public function begin(string $signature): ?string
    {
        $before = $this->of(Signature::identifier($signature));
        $this->restore($signature, $signature);

        return $before;
    }

    /** Установка закончена. */
    public function finish(string $signature): void
    {
        $this->restore($signature, null);
    }

    /** Вернуть пакету прежнюю отметку; null — снять. */
    public function restore(string $signature, ?string $mark): void
    {
        $marks = $this->all();
        $key = strtolower(Signature::identifier($signature));
        if (($marks[$key] ?? null) === $mark) {
            return;
        }
        if ($mark === null) {
            unset($marks[$key]);
        } else {
            $marks[$key] = $mark;
        }

        if ($marks !== []) {
            Files::replace($this->path, self::HEADER . json_encode($marks, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
        } elseif (!@unlink($this->path)) {
            throw new \RuntimeException("не удалось удалить {$this->path} — проверьте права");
        }
    }
}
