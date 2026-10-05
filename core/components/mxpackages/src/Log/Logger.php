<?php

declare(strict_types=1);

namespace MxPackages\Log;

/**
 * Журнал пакета: mxLogger, если он стоит на сайте, иначе штатный `$modx->log`.
 *
 * Логгер не должен влиять на работу: любые сбои записи поглощаются.
 */
final class Logger
{
    private const TAG = 'mxpackages';

    /** @var \modX */
    private $modx;

    /** @var \mxLogger|null|false false — ещё не искали. */
    private $mxLogger = false;

    public function __construct(\modX $modx)
    {
        $this->modx = $modx;
    }

    /**
     * @param string               $level info | warning | error
     * @param array<string, mixed> $data
     */
    public function log(string $level, string $message, array $data = []): void
    {
        try {
            $mx = $this->mxLogger();
            if ($mx !== null) {
                $mx->log([self::TAG], $level, $message, $data, ['skip_classes' => [__CLASS__]]);

                return;
            }

            $modxLevel = $level === 'error' ? \modX::LOG_LEVEL_ERROR
                : ($level === 'warning' ? \modX::LOG_LEVEL_WARN : \modX::LOG_LEVEL_INFO);
            $suffix = $data ? ' ' . json_encode($data, JSON_UNESCAPED_UNICODE) : '';
            $this->modx->log($modxLevel, '[mxPackages] ' . $message . $suffix);
        } catch (\Throwable $e) {
            // журнал не должен ломать установку
        }
    }

    public function error(string $message, array $data = []): void
    {
        $this->log('error', $message, $data);
    }

    public function info(string $message, array $data = []): void
    {
        $this->log('info', $message, $data);
    }

    /**
     * mxLogger автозагружается через extension_packages; если нет — поднимаем
     * сервис сами, когда файлы пакета на месте.
     *
     * @return \mxLogger|null
     */
    private function mxLogger()
    {
        if ($this->mxLogger !== false) {
            return $this->mxLogger;
        }
        if (isset($this->modx->mxlogger) && is_object($this->modx->mxlogger)) {
            return $this->mxLogger = $this->modx->mxlogger;
        }

        $corePath = (string) $this->modx->getOption(
            'mxlogger.core_path',
            null,
            $this->modx->getOption('core_path') . 'components/mxlogger/'
        );
        if (is_file($corePath . 'model/mxlogger/mxlogger.class.php')) {
            $service = $this->modx->getService('mxlogger', 'mxLogger', $corePath . 'model/mxlogger/');
            if (is_object($service)) {
                return $this->mxLogger = $service;
            }
        }

        return $this->mxLogger = null;
    }
}
