<?php

declare(strict_types=1);

namespace MxPackages\Http;

/**
 * Скачивание файла по HTTP(S) с проверкой кода ответа.
 *
 * Код ответа проверяется обязательно: страница ошибки 401/404 — тоже «непустой
 * ответ», и без проверки она легла бы на диск под именем архива.
 */
final class Downloader
{
    /** @var int Секунд на один файл. */
    private $timeout;

    public function __construct(int $timeout = 180)
    {
        $this->timeout = $timeout;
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

        $temporary = $target . '.part';
        $error = function_exists('curl_init')
            ? $this->viaCurl($url, $temporary, $auth)
            : $this->viaStream($url, $temporary, $auth);

        if ($error === null && (!is_file($temporary) || filesize($temporary) === 0)) {
            $error = 'пустой ответ';
        }
        if ($error !== null) {
            @unlink($temporary);

            return $error;
        }

        return @rename($temporary, $target) ? null : "не удалось записать {$target}";
    }

    private function viaCurl(string $url, string $temporary, string $auth): ?string
    {
        $handle = @fopen($temporary, 'wb');
        if ($handle === false) {
            return "не удалось открыть на запись {$temporary}";
        }

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_FILE, $handle);
        curl_setopt($ch, CURLOPT_TIMEOUT, $this->timeout);
        curl_setopt($ch, CURLOPT_FAILONERROR, false);
        if (!ini_get('open_basedir')) {
            curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        }
        if ($auth !== '') {
            curl_setopt($ch, CURLOPT_HTTPAUTH, CURLAUTH_BASIC);
            curl_setopt($ch, CURLOPT_USERPWD, $auth);
        }

        $ok = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);
        fclose($handle);

        if ($ok === false) {
            return 'ошибка соединения: ' . $curlError;
        }

        return self::codeError($code);
    }

    private function viaStream(string $url, string $temporary, string $auth): ?string
    {
        if (!ini_get('allow_url_fopen')) {
            return 'нет ни curl, ни allow_url_fopen — скачать нечем';
        }

        $headers = $auth !== '' ? 'Authorization: Basic ' . base64_encode($auth) . "\r\n" : '';
        $context = stream_context_create(['http' => [
            'timeout' => $this->timeout,
            'ignore_errors' => true,
            'header' => $headers,
        ]]);

        $body = @file_get_contents($url, false, $context);
        if ($body === false) {
            return 'ошибка соединения';
        }

        $code = 0;
        foreach ($http_response_header ?? [] as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
                $code = (int) $m[1]; // после редиректов остаётся последний статус
            }
        }
        if (($error = self::codeError($code)) !== null) {
            return $error;
        }

        return file_put_contents($temporary, $body) === false ? "не удалось записать {$temporary}" : null;
    }

    private static function codeError(int $code): ?string
    {
        if ($code >= 200 && $code < 300) {
            return null;
        }

        return $code === 0 ? 'сервер не вернул код ответа' : "HTTP {$code}";
    }
}
