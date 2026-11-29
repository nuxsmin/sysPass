<?php
/* Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */
declare(strict_types=1);

$root = dirname(__DIR__, 3);
if (getenv('SP_UI_TOTP_AUTH') === '1') {
    if (($_SERVER['REQUEST_URI'] ?? '') === '/__totp_test_ready') {
        header('Content-Type: text/plain');
        echo 'synthetic test server ready';
        exit;
    }
    if (getenv('SP_UI_TOTP_PROVIDER') === 'browser') {
        $fixture = json_decode((string)file_get_contents($root . '/tests/ui/fixtures/e2e-fixture.json'), true, flags: JSON_THROW_ON_ERROR);
        $credentials = null;
        foreach (['admin', 'demo', 'restricted'] as $account) {
            $candidate = $fixture['credentials'][$account];
            $expected = 'Basic ' . base64_encode($candidate['login'] . ':' . $candidate['password']);
            if (hash_equals($expected, (string)($_SERVER['HTTP_AUTHORIZATION'] ?? ''))) {
                $credentials = $candidate;
                break;
            }
        }
        if ($credentials === null) {
            header('WWW-Authenticate: Basic realm="synthetic test"');
            http_response_code(401);
            exit;
        }
        $_SERVER['PHP_AUTH_USER'] = $credentials['login'];
        $_SERVER['PHP_AUTH_PW'] = $credentials['password'];
        $_SERVER['REMOTE_USER'] = $credentials['login'];
    }
    // Only recovery endpoints simulate TLS termination; the test server serves
    // login assets over loopback HTTP. This does not test HTTPS or CSP.
    if (in_array($_GET['r'] ?? '', ['login/challenge', 'login/enrollment', 'login/recovery'], true)) {
        $_SERVER['HTTPS'] = 'on';
    }
}
$requestPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$candidate = realpath($root . $requestPath);
$staticRoots = [
    $root . DIRECTORY_SEPARATOR . 'public',
    $root . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'modules' . DIRECTORY_SEPARATOR . 'web'
        . DIRECTORY_SEPARATOR . 'themes',
];

$isStaticFile = false;

if ($candidate !== false && is_file($candidate)) {
    foreach ($staticRoots as $staticRoot) {
        if ($candidate === $staticRoot || str_starts_with($candidate, $staticRoot . DIRECTORY_SEPARATOR)) {
            $isStaticFile = true;
            break;
        }
    }
}

if ($requestPath !== '/' && $isStaticFile) {
    return false;
}

$_SERVER['SCRIPT_FILENAME'] = $root . '/index.php';
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['PHP_SELF'] = '/index.php';

require $root . '/index.php';
