<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Domain\User\Exceptions;

use SP\Domain\Core\Exceptions\SPException;

final class UserUpdateException extends SPException
{
    public const SECURITY_FIELDS_DENIED = 71501;
    public const EDIT_DENIED = 71502;

    public static function editDenied(): self
    {
        return self::error("You don't have permission to do this operation", null, self::EDIT_DENIED);
    }

    public static function securityFieldsDenied(): self
    {
        return self::error(
            'Only application administrators can change account security fields',
            null,
            self::SECURITY_FIELDS_DENIED,
        );
    }
}
