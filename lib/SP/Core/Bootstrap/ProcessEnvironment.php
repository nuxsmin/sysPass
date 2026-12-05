<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Core\Bootstrap;

final class ProcessEnvironment
{
    public static function boolean(string $name, bool $default): bool
    {
        // Read the PHP process environment only. FastCGI parameters can shadow getenv() values.
        return match (strtolower(trim((string)getenv($name, true)))) {
            '1', 'true', 'on', 'yes' => true,
            '0', 'false', 'off', 'no' => false,
            default => $default,
        };
    }
}
