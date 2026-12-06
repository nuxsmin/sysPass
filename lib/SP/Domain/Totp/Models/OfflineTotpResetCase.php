<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Domain\Totp\Models;

use LogicException;
use SP\Domain\Crypt\Ports\HashService;

/** A confirmation candidate whose source continuity check stays in the current CLI invocation. */
final readonly class OfflineTotpResetCase
{
    public string $operationId;
    public string $revision;
    private string $continuityKey;
    private string $continuityTag;

    /** @param array<string, mixed> $source */
    public function __construct(
        public int $userId,
        public string $login,
        #[\SensitiveParameter] array $source,
        private HashService $hash
    ) {
        $this->operationId = bin2hex(random_bytes(16));
        $this->revision = bin2hex(random_bytes(16));
        $this->continuityKey = random_bytes(32);
        $this->continuityTag = $this->hash->signMessage(serialize($source), $this->continuityKey);
    }

    /** @param array<string, mixed> $source */
    public function matches(#[\SensitiveParameter] array $source): bool
    {
        return $this->hash->checkMessage(serialize($source), $this->continuityKey, $this->continuityTag);
    }

    /** @return array{userId: int, operationId: string, revision: string} */
    public function __debugInfo(): array
    {
        return ['userId' => $this->userId, 'operationId' => $this->operationId, 'revision' => $this->revision];
    }

    /** @return never */
    public function __serialize(): array
    {
        throw new LogicException('Offline reset cases are scoped to one invocation');
    }
}
