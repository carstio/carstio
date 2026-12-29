<?php

declare(strict_types=1);

$path = $argv[1];
$mode = $argv[2];
$requestFile = $argv[3];
$server = stream_socket_server('unix://' . $path, $errorCode, $errorMessage);
if ($server === false) {
    fwrite(STDERR, $errorMessage);
    exit(1);
}
$connection = stream_socket_accept($server, 10);
if ($connection === false) {
    exit(2);
}
$request = fgets($connection);
file_put_contents($requestFile, $request);

$response = match ($mode) {
    'status' => ['ok' => true, 'configured' => true, 'units' => []],
    'setup' => ['ok' => true, 'qr_png' => base64_encode("\x89PNG\r\n\x1a\ntest")],
    'error' => ['ok' => false, 'error' => 'Denied by test'],
    'invalid' => null,
    'large' => ['ok' => true, 'data' => str_repeat('x', 3 * 1024 * 1024 + 1)],
};
$data = $mode === 'invalid' ? 'not-json' : json_encode($response, \JSON_THROW_ON_ERROR);
fwrite($connection, $data . "\n");
fclose($connection);
fclose($server);
