<?php

declare(strict_types=1);

namespace MxPackages\Mirror;

/**
 * Вызов aws-cli отдельным процессом.
 */
final class AwsCli
{
    /** @var string Исполняемый файл aws-cli. */
    private $binary;

    /** @var int Предел на один вызов, секунд. */
    private $timeout;

    public function __construct(string $binary = 'aws', int $timeout = 600)
    {
        $this->binary = $binary;
        $this->timeout = $timeout;
    }

    /**
     * @param array<int, string> $arguments
     * @return array{success: bool, output: string, error: string}
     */
    public function run(array $arguments): array
    {
        // exec — чтобы по тайм-ауту сигнал получил сам aws-cli, а не шелл над ним.
        $command = 'exec ' . escapeshellcmd($this->binary);
        foreach ($arguments as $argument) {
            $command .= ' ' . escapeshellarg($argument);
        }

        $process = @proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            return ['success' => false, 'output' => '', 'error' => $this->missingBinaryMessage()];
        }

        $read = $this->readPipes([1 => $pipes[1], 2 => $pipes[2]]);
        if ($read === null) {
            proc_terminate($process, 9);
        }
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);

        if ($read === null) {
            return ['success' => false, 'output' => '', 'error' => "aws-cli не ответил за {$this->timeout} с"];
        }
        // proc_open поднимает шелл и потому почти всегда успешен: отсутствие
        // самого aws-cli приходит сюда кодом 127 от шелла, а не ошибкой запуска.
        if ($code === 127) {
            return ['success' => false, 'output' => '', 'error' => $this->missingBinaryMessage()];
        }

        return [
            'success' => $code === 0,
            'output' => $read[1],
            'error' => trim($read[2]) !== '' ? trim($read[2]) : "код возврата {$code}",
        ];
    }

    /**
     * Читать обе трубы сразу: при чтении по очереди процесс, заполнивший вторую,
     * ждал бы нас, а мы — его.
     *
     * @param array<int, resource> $pipes
     * @return array<int, string>|null null — вышло время.
     */
    private function readPipes(array $pipes): ?array
    {
        $deadline = microtime(true) + $this->timeout;
        $read = array_fill_keys(array_keys($pipes), '');
        foreach ($pipes as $pipe) {
            stream_set_blocking($pipe, false);
        }
        while ($pipes) {
            $left = $deadline - microtime(true);
            if ($left <= 0) {
                return null;
            }
            $ready = $pipes;
            $write = $except = null;
            @stream_select($ready, $write, $except, (int) min(1, ceil($left)));
            foreach ($ready as $id => $pipe) {
                $read[$id] .= (string) stream_get_contents($pipe);
                if (feof($pipe)) {
                    unset($pipes[$id]);
                }
            }
        }

        return $read;
    }

    private function missingBinaryMessage(): string
    {
        return "не удалось запустить {$this->binary}: зеркало в S3 требует установленный aws-cli"
            . ' (путь к нему задаётся ключом aws_cli конфига)';
    }
}
