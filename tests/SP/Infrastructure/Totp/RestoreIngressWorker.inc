<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

$phaseFile = $argv[1];
$operator = trim((string)fgets(STDIN));
$tls = stream_context_create(['ssl' => ['local_cert' => $phaseFile . '.pem']]);
$listener = stream_socket_server('tls://127.0.0.1:0', context: $tls);
if ($listener === false || $operator === '') {
    throw new RuntimeException('Cannot start the isolated restore ingress');
}
fwrite(STDOUT, stream_socket_get_name($listener, false) . "\n");

while (($client = @stream_socket_accept($listener, 30)) !== false) {
    try {
        stream_set_timeout($client, 5);
        $request = fgets($client);
        $headers = [];
        while (($line = fgets($client)) !== false && rtrim($line, "\r\n") !== '') {
            [$name, $value] = explode(':', $line, 2) + [1 => ''];
            $headers[strtolower($name)] = trim($value);
        }
        $phase = @file_get_contents($phaseFile);
        $allowed = $phase === 'open'
            || ($phase === 'restricted' && hash_equals($operator, $headers['x-test-operator'] ?? ''));
        $length = (int)($headers['content-length'] ?? 0);
        $status = 503;
        if ($allowed && $request === "POST /dispatch HTTP/1.0\r\n" && $length > 0 && $length < 8192) {
            $packet = stream_get_contents($client, $length);
            fwrite(STDOUT, $packet . "\n");
            $status = (int)fgets(STDIN);
        }
        fwrite($client, "HTTP/1.0 $status Test\r\nContent-Length: 0\r\n\r\n");
    } finally {
        fclose($client);
    }
}
