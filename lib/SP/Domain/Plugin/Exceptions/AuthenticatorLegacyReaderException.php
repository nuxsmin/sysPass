<?php
/* Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */
declare(strict_types=1);

namespace SP\Domain\Plugin\Exceptions;

use SP\Domain\Core\Exceptions\SPException;
use Throwable;

final class AuthenticatorLegacyReaderException extends SPException
{
    // Plugin context: 2001–2008 are reserved for these failures.
    public const MALFORMED = 2001;
    public const UNSUPPORTED = 2002;
    public const LIMIT = 2003;
    public const NULL_BLOB = 2004;
    public const KEY_CONTEXT = 2005;
    public const DECRYPT = 2006;
    public const USER_LOOKUP = 2007;
    public const IDENTITY = 2008;

    public readonly string $category;

    public function __construct(
        string $message,
        int $type = self::ERROR,
        ?string $hint = null,
        int $code = 0,
        ?Throwable $previous = null
    ) {
        $this->category = match ($code) {
            self::MALFORMED => 'malformed', self::UNSUPPORTED => 'unsupported', self::LIMIT => 'limit',
            self::NULL_BLOB => 'null', self::KEY_CONTEXT => 'key_context', self::DECRYPT => 'decrypt',
            self::USER_LOOKUP => 'user_lookup', self::IDENTITY => 'identity', default => 'unknown',
        };
        parent::__construct($message, $type, $hint, $code, $previous);
    }

    public static function malformed(): self
    {
        return self::warning('Malformed legacy Authenticator data', null, self::MALFORMED);
    }

    public static function unsupported(): self
    {
        return self::warning('Unsupported legacy Authenticator data', null, self::UNSUPPORTED);
    }

    public static function limit(): self
    {
        return self::warning('Legacy Authenticator data exceeds a limit', null, self::LIMIT);
    }

    public static function nullBlob(): self
    {
        return self::warning('Legacy Authenticator data is null', null, self::NULL_BLOB);
    }

    public static function keyContext(): self
    {
        return self::warning('Legacy Authenticator key context is unavailable', null, self::KEY_CONTEXT);
    }

    public static function decryptFailed(): self
    {
        return self::warning('Unable to decrypt legacy Authenticator data', null, self::DECRYPT);
    }

    public static function userLookupFailed(): self
    {
        return self::warning('Unable to look up legacy Authenticator user', null, self::USER_LOOKUP);
    }

    public static function identityMismatch(): self
    {
        return self::warning('Legacy Authenticator user identity mismatch', null, self::IDENTITY);
    }
}
