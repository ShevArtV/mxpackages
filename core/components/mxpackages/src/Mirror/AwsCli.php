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

    public function __construct(string $binary = 'aws')
    {
        $this->binary = $binary;
    }

    /**
     * @param array<int, string> $arguments
     * @return array{success: bool, output: string, error: string}
     */
    public function run(array $arguments): array
    {
        $command = escapeshellcmd($this->binary);
        foreach ($arguments as $argument) {
            $command .= ' ' . escapeshellarg($argument);
        }

        $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $process = @proc_open($command, $descriptors, $pipes);
        if (!is_resource($process)) {
            return ['success' => false, 'output' => '', 'error' => $this->missingBinaryMessage()];
        }

        $output = (string) stream_get_contents($pipes[1]);
        $error = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);

        // proc_open поднимает шелл и потому почти всегда успешен: отсутствие
        // самого aws-cli приходит сюда кодом 127 от шелла, а не ошибкой запуска.
        if ($code === 127) {
            return ['success' => false, 'output' => '', 'error' => $this->missingBinaryMessage()];
        }

        return [
            'success' => $code === 0,
            'output' => $output,
            'error' => trim($error) !== '' ? trim($error) : "код возврата {$code}",
        ];
    }

    private function missingBinaryMessage(): string
    {
        return "не удалось запустить {$this->binary}: зеркало в S3 требует установленный aws-cli"
            . ' (путь к нему задаётся ключом aws_cli конфига)';
    }
}
