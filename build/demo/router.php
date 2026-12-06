<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

$entrypoint = getenv('SYSPASS_DEMO_ENTRYPOINT');
if (!in_array($entrypoint, ['index.php', 'api.php'], true)
    || parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) !== '/' . $entrypoint
) {
    http_response_code(404);
    return;
}

// Only the demo TLS proxy is published on the host. It overwrites this header.
if (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') !== 'https') {
    http_response_code(400);
    return;
}

$_SERVER['HTTPS'] = 'on';
require dirname(__DIR__, 2) . '/' . $entrypoint;
