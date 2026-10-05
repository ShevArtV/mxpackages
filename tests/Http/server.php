<?php

// Роутер для `php -S`: /pkg/<архив> за basic auth user:secret, /open/<архив> без неё.
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (strpos($path, '/pkg/') === 0 && (($_SERVER['PHP_AUTH_USER'] ?? '') !== 'user' || ($_SERVER['PHP_AUTH_PW'] ?? '') !== 'secret')) {
    http_response_code(401);
    echo 'auth required';
    return true;
}
$name = rawurldecode(basename($path));
if ($name === 'empty.transport.zip') {
    return true;
}
if (!preg_match('#^[\w.-]+\.transport\.zip$#', $name)) {
    http_response_code(404);
    echo 'not found';
    return true;
}
echo 'архив ' . $name;
return true;
