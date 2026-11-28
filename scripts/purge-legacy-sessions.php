<?php
declare(strict_types=1);
/**
 * sysPass
 * @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
 * This file is part of sysPass, distributed under the GNU General Public License v3 or later.
 */

use SP\Infrastructure\Session\LegacySessionPurge;

if (PHP_SAPI !== 'cli' || $argc !== 4 || $argv[1] !== '--confirm-exclusive-session-directory'
    || !ctype_digit($argv[3])) {
    fwrite(STDERR, "Usage: php scripts/purge-legacy-sessions.php --confirm-exclusive-session-directory /absolute/session/directory CUTOFF_UNIX_TIME\n");
    exit(2);
}

require dirname(__DIR__) . '/vendor/autoload.php';
try {
    $count = (new LegacySessionPurge())->purge($argv[2], (int)$argv[3]);
    fwrite(STDOUT, "Removed $count session files.\n");
} catch (Throwable $error) {
    fwrite(STDERR, "Session cleanup failed: " . $error->getMessage() . "\n");
    exit(1);
}
