<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Domain\Totp\Exceptions;

use SP\Domain\Core\Exceptions\SPException;

final class TotpDisableException extends SPException
{
    public const DENIED = 71408;
    public const ACTOR_PROOF_INVALID = 71409;

    public static function denied(): self
    {
        return self::error('Authenticator disable unavailable', null, self::DENIED);
    }

    public static function actorProofInvalid(): self
    {
        return self::error('Authenticator disable proof is no longer valid', null, self::ACTOR_PROOF_INVALID);
    }
}
