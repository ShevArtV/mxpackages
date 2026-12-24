<?php

// Роутер для `php -S`: /pkg/<архив> за basic auth user:secret, /open/<архив> без неё.
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (strpos($path, '/pkg/') === 0 && (($_SERVER['PHP_AUTH_USER'] ?? '') !== 'user' || ($_SERVER['PHP_AUTH_PW'] ?? '') !== 'secret')) {
    http_response_code(401);
    echo 'auth required';
    return true;
}
// Подставной провайдер: /extras/package?query=<имя> — список, /extras/dl/<архив> — файл.
if ($path === '/extras/package') {
    $self = 'http://' . $_SERVER['HTTP_HOST'] . '/extras/dl/';
    $catalog = [
        'foo' => [['Foo', 'foo-1.0.0-pl'], ['Foo', 'foo-1.1.0-pl'], ['foo Bar', 'foobar-9.0.0-pl']],
        'near' => [['near miss', 'nearmiss-2.0.0-pl']],
        'twin' => [['Twin', 'twin-1.0.0-pl', $self . 'a/'], ['Twin', 'twin-1.0.0-pl', $self . 'b/']],
        'bad' => [['bad', ''], ['bad', '../../bad-1.0.0-pl'], ['bad', 'bad-..']],
        'Rich Editor' => [['Rich Editor', 'richeditor-2.0.0-pl']],
    ][$_GET['query'] ?? ''] ?? [];
    header('Content-Type: application/xml');
    echo '<packages>';
    foreach ($catalog as $row) {
        echo '<package><name>' . $row[0] . '</name><signature>' . $row[1] . '</signature><location>'
            . ($row[2] ?? $self) . $row[1] . '.transport.zip?key=secret</location></package>';
    }
    echo '</packages>';
    return true;
}
if (strpos($path, '/redirect/') === 0) {
    header('Location: ' . rawurldecode(substr($path, 10)), true, 302);
    return true;
}
if ($path === '/open/truncated.transport.zip') {
    header('Content-Length: 1000');
    echo 'обрыв';
    return true;
}
if ($path === '/open/big.transport.zip') {
    echo str_repeat('x', 200000);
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
