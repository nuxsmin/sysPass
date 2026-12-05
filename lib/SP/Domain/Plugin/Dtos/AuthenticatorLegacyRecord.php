<?php
/* Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */
declare(strict_types=1);

namespace SP\Domain\Plugin\Dtos;

final readonly class AuthenticatorLegacyRecord
{
    /** @param array<int, string> $recoveryCodes */
    public function __construct(
        public string $source,
        public int $userId,
        public int $enabled,
        public ?int $date,
        public ?int $expireDays,
        #[\SensitiveParameter] public ?string $secret,
        #[\SensitiveParameter] public array $recoveryCodes,
        public int $lastRecoveryTime
    ) {
    }
}
