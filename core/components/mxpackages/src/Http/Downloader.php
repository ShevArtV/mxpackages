<?php

declare(strict_types=1);

namespace MxPackages\Http;

/**
 * Запросы по HTTPS: файл на диск или короткий ответ в память.
 *
 * Сертификат сервера проверяется всегда. Обычный http разрешается только явно
 * (`allow_http` в конфиге). Код ответа проверяется обязательно: страница ошибки
 * 401/404 — тоже «непустой ответ», и без проверки она легла бы под именем архива.
 */
final class Downloader
{
    public const MAX_BYTES = 268435456; // 256 МБ
    private const MAX_RESPONSE = 16777216; // ответ в память

    /** @var int Секунд на один запрос. */
    private $timeout;

    /** @var bool */
    private $allowHttp;

    /** @var int */
    private $maxBytes;

    public function __construct(int $timeout = 180, bool $allowHttp = false, int $maxBytes = self::MAX_BYTES)
    {
        $this->timeout = $timeout;
        $this->allowHttp = $allowHttp;
        $this->maxBytes = $maxBytes;
    }

    /**
     * @param string $auth `логин:пароль` для basic auth; пусто — без авторизации.
     * @return string|null null — успех, иначе текст ошибки.
     */
    public function download(string $url, string $target, string $auth = ''): ?string
    {
        $dir = dirname($target);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            return "не удалось создать каталог {$dir}";
        }

        $temporary = $dir . '/.mxp-' . bin2hex(random_bytes(8)) . '.tmp';
        $handle = @fopen($temporary, 'xb');
        if ($handle === false) {
            return "не удалось открыть на запись {$temporary}";
        }
        $error = $this->request($url, $auth, $this->maxBytes, static function (string $chunk) use ($handle): int {
            return (int) @fwrite($handle, $chunk);
        });
        if (!fclose($handle) && $error === null) {
            $error = "не удалось записать {$temporary}";
        }
        clearstatcache(true, $temporary);
        if ($error === null && !filesize($temporary)) {
            $error = 'пустой ответ';
        }
        if ($error === null && !@rename($temporary, $target)) {
            $error = "не удалось записать {$target}";
        }
        if ($error !== null) {
            @unlink($temporary);
        }

        return $error;
    }

    /**
     * @return array{body: string, error: string|null}
     */
    public function get(string $url): array
    {
        $body = '';
        $limit = min($this->maxBytes, self::MAX_RESPONSE);
        $error = $this->request($url, '', $limit, static function (string $chunk) use (&$body): int {
            $body .= $chunk;

            return strlen($chunk);
        });

        return ['body' => $error === null ? $body : '', 'error' => $error];
    }

    /** Адрес для вывода: без логина, пароля и параметров — в них бывают ключи. */
    public static function safeUrl(string $url): string
    {
        $url = (string) preg_replace('/[?#].*$/s', '', $url);

        return (string) preg_replace('#^([a-z][a-z0-9+.\-]*://)[^/]*@#i', '$1', $url);
    }

    /** Почему адрес не годится для запроса; null — годится. */
    public function refusal(string $url): ?string
    {
        if (preg_match('#^https://[^/]#i', $url)) {
            return null;
        }
        if (preg_match('#^http://[^/]#i', $url)) {
            return $this->allowHttp
                ? null
                : 'адрес без шифрования (' . self::safeUrl($url) . '): нужен https либо allow_http => true в конфиге';
        }

        return 'адрес должен начинаться с https://';
    }

    private function request(string $url, string $auth, int $limit, callable $sink): ?string
    {
        if (!function_exists('curl_init')) {
            return 'нет расширения PHP curl — установите его (php-curl)';
        }
        if (($refusal = $this->refusal($url)) !== null) {
            return $refusal;
        }

        $received = 0;
        $tooBig = false;
        $protocols = $this->allowHttp ? CURLPROTO_HTTPS | CURLPROTO_HTTP : CURLPROTO_HTTPS;
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_PROTOCOLS => $protocols,
            CURLOPT_REDIR_PROTOCOLS => $protocols,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use ($sink, $limit, &$received, &$tooBig): int {
                $received += strlen($chunk);
                if ($received > $limit) {
                    $tooBig = true;

                    return 0; // curl прерывает передачу
                }

                return $sink($chunk);
            },
        ]);
        if ($auth !== '') {
            curl_setopt($ch, CURLOPT_HTTPAUTH, CURLAUTH_BASIC);
            curl_setopt($ch, CURLOPT_USERPWD, $auth);
        }

        $ok = curl_exec($ch);
        if ($tooBig) {
            return "ответ больше допустимого ({$limit} байт), предел — max_download_bytes в конфиге";
        }
        if ($ok === false) {
            return 'ошибка соединения: ' . curl_error($ch);
        }

        return self::codeError((int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE));
    }

    private static function codeError(int $code): ?string
    {
        if ($code >= 200 && $code < 300) {
            return null;
        }

        return $code === 0 ? 'сервер не вернул код ответа' : "HTTP {$code}";
    }
}
