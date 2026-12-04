<?php
/*
 * sysPass
 *
 * @author nuxsmin
 * @link https://syspass.org
 * @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
 *
 * This file is part of sysPass.
 *
 * sysPass is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * sysPass is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with sysPass.  If not, see <http://www.gnu.org/licenses/>.
 */

declare(strict_types=1);

namespace SP\Domain\Totp\Dtos;

final readonly class TotpCandidate
{
    public const TTL_SECONDS = 300;

    public function __construct(
        public TotpCandidateFlow $flow,
        public string $binding,
        public ?string $marker,
        public int $createdAt,
        #[\SensitiveParameter] public string $payload,
        #[\SensitiveParameter] public string $key,
        #[\SensitiveParameter] public ?string $credentialRevision = null,
    ) {
    }

    public function isCurrent(string $binding, int $now): bool
    {
        return $this->createdAt <= $now
            && $this->createdAt > $now - self::TTL_SECONDS
            && hash_equals($this->binding, $binding);
    }

    public function withBinding(string $binding): self
    {
        return new self(
            $this->flow,
            $binding,
            $this->marker,
            $this->createdAt,
            $this->payload,
            $this->key,
            $this->credentialRevision,
        );
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return [
            'flow' => $this->flow->value,
            'createdAt' => $this->createdAt,
            'hasMarker' => $this->marker !== null,
        ];
    }
}
