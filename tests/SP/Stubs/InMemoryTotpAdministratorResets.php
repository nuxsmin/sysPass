<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Tests\Stubs;

use SP\Domain\Totp\Models\OfflineTotpResetCase;
use SP\Domain\Totp\Ports\OfflineTotpAdministratorReset;
use SP\Domain\Totp\Ports\TotpAdministratorReset;

final class InMemoryTotpAdministratorResets implements OfflineTotpAdministratorReset, TotpAdministratorReset
{
    /** @var list<array<mixed>> */
    public array $committed = [];

    public function __construct(public ?int $eligibleTarget)
    {
    }

    public function resetByAdministrator(
        int $actorId,
        int $targetId,
        string $verifiedLogin,
        string $ipAddress,
        ?string $actorSessionGeneration,
    ): bool {
        if ($targetId !== $this->eligibleTarget) {
            return false;
        }
        $this->committed[] = [$actorId, $targetId, $verifiedLogin, $ipAddress, $actorSessionGeneration];

        return true;
    }

    public function inspectOfflineReset(int $targetId): ?OfflineTotpResetCase
    {
        return null;
    }

    public function resetLastAdministrator(OfflineTotpResetCase $case, ?int $uid, ?string $userNamespace): bool
    {
        if ($case->userId !== $this->eligibleTarget) {
            return false;
        }
        $this->committed[] = [$case, $uid, $userNamespace];

        return true;
    }

    public function offlineResetWasCommitted(int $targetId, string $operationId): bool
    {
        return false;
    }
}
