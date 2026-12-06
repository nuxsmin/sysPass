<?php
/* Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */
declare(strict_types=1);

namespace SP\Domain\Plugin\Ports;

use SP\Domain\Plugin\Dtos\AuthenticatorLegacyRecord;
use SP\Domain\Plugin\Exceptions\AuthenticatorLegacyReaderException;

/** The caller must hold the master-password request lock and stabilize the source inventory. */
interface AuthenticatorLegacyReader
{
    /**
     * @return list<AuthenticatorLegacyRecord>
     * @throws AuthenticatorLegacyReaderException
     */
    public function readBlob(string $name, #[\SensitiveParameter] ?string $blob): array;

    /** @throws AuthenticatorLegacyReaderException */
    public function readRow(
        string $name,
        int $itemId,
        #[\SensitiveParameter] string $data,
        #[\SensitiveParameter] string $key
    ): AuthenticatorLegacyRecord;
}
