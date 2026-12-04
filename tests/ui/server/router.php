<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */
declare(strict_types=1);

$root = dirname(__DIR__, 3);
if (getenv('SP_UI_UAT_HTTPS') === '1') {
    // The UAT backend has no host port. Its TLS proxy overwrites this header.
    if (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') !== 'https') {
        http_response_code(400);
        exit;
    }
    $_SERVER['HTTPS'] = 'on';
}
if (getenv('SP_UI_TOTP_AUTH') === '1') {
    if (($_SERVER['REQUEST_URI'] ?? '') === '/__totp_test_ready') {
        header('Content-Type: text/plain');
        echo 'synthetic test server ready';
        exit;
    }
    if (getenv('SP_UI_TOTP_PROVIDER') === 'browser') {
        $fixture = json_decode((string)file_get_contents($root . '/tests/ui/fixtures/e2e-fixture.json'), true, flags: JSON_THROW_ON_ERROR);
        $credentials = null;
        foreach ([
            $fixture['credentials']['admin'],
            $fixture['credentials']['demo'],
            $fixture['credentials']['restricted'],
            $fixture['trustedHttpLogout'],
            $fixture['trustedHttpActivation'],
        ] as $candidate) {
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
    // Simulate TLS termination for the auth and recovery settings on the loopback server.
    $route = $_GET['r'] ?? '';
    if (in_array($route, [
        'login/login', 'login/challenge', 'login/enrollment', 'login/recovery',
        'userSettingsManager/index', 'configManager/index', 'accessManager/index', 'user/search',
    ], true)) {
        $_SERVER['HTTPS'] = 'on';
    }
    if ($route === 'login/challenge' && $_SERVER['REQUEST_METHOD'] === 'POST'
        && getenv('SP_UI_TOTP_PROVIDER') === 'local' && ($runRoot = getenv('SP_UI_RUN_ROOT')) !== false
    ) {
        if (is_file($runRoot . '/totp-remove-payload') && unlink($runRoot . '/totp-remove-payload')) {
            foreach (glob('/run/syspass-uat-pending/*.payload') ?: [] as $payload) {
                unlink($payload);
            }
        }
        if (is_file($runRoot . '/totp-deny-session-rotation') && unlink($runRoot . '/totp-deny-session-rotation')) {
            $sessions = $runRoot . '/sessions';
            chmod($sessions, 0500);
            register_shutdown_function(static fn() => chmod($sessions, 0700));
        }
    }
    if ($route === 'login/enrollment' && $_SERVER['REQUEST_METHOD'] === 'POST'
        && ($runRoot = getenv('SP_UI_RUN_ROOT')) !== false
        && is_file($runRoot . '/totp-expire-pending-enrollment')
        && unlink($runRoot . '/totp-expire-pending-enrollment')
    ) {
        foreach (glob('/run/syspass-uat-pending/*.claim') ?: [] as $claim) {
            $record = json_decode((string)file_get_contents($claim), true, flags: JSON_THROW_ON_ERROR);
            $record['expires'] = time() - 1;
            file_put_contents($claim, json_encode($record, JSON_THROW_ON_ERROR));
        }
    }
    if ($route === 'login/enrollment' && $_SERVER['REQUEST_METHOD'] === 'POST'
        && getenv('SP_UI_TOTP_PROVIDER') === 'ldap' && ($runRoot = getenv('SP_UI_RUN_ROOT')) !== false
        && is_file($runRoot . '/totp-change-ldap-entry')
    ) {
        $marker = $runRoot . '/totp-change-ldap-entry';
        $change = file_get_contents($marker);
        if (!unlink($marker) || !in_array($change, ['hide', 'replace'], true)) {
            throw new RuntimeException('Invalid synthetic LDAP change');
        }
        $fixture = json_decode((string)file_get_contents($root . '/tests/ui/fixtures/e2e-fixture.json'), true, flags: JSON_THROW_ON_ERROR);
        $login = $fixture['credentials']['demo']['login'];
        $rdn = 'uid=' . ldap_escape($login, '', LDAP_ESCAPE_DN);
        $base = 'dc=example,dc=test';
        $ldap = ldap_connect('ldap://ldap:389');
        ldap_set_option($ldap, LDAP_OPT_PROTOCOL_VERSION, 3);
        if (!ldap_bind($ldap, 'cn=admin,' . $base, 'synthetic-only')
            || !ldap_rename($ldap, $rdn . ',' . $base, 'uid=temporarily-hidden', $base, true)
        ) {
            throw new RuntimeException('Unable to hide the synthetic LDAP entry');
        }
        $replacementAdded = false;
        register_shutdown_function(static function () use ($ldap, $rdn, $base, &$replacementAdded): void {
            if ($replacementAdded && !ldap_delete($ldap, $rdn . ',' . $base)) {
                throw new RuntimeException('Unable to remove the synthetic LDAP replacement');
            }
            if (!ldap_rename($ldap, 'uid=temporarily-hidden,' . $base, $rdn, $base, true)) {
                throw new RuntimeException('Unable to restore the synthetic LDAP entry');
            }
        });
        if ($change === 'replace') {
            $replacementAdded = ldap_add($ldap, $rdn . ',' . $base, [
                'objectClass' => ['inetOrgPerson'],
                'uid' => $login,
                'cn' => 'Synthetic replacement',
                'sn' => 'Replacement',
                'userPassword' => 'synthetic-replacement-only',
            ]);
            if (!$replacementAdded) {
                throw new RuntimeException('Unable to create the synthetic LDAP replacement');
            }
        }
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
