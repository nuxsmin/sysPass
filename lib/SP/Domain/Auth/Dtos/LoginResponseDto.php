<?php
declare(strict_types=1);
/**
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

namespace SP\Domain\Auth\Dtos;

use SP\Domain\Auth\Services\LoginStatus;

/**
 * Class LoginResponseDto
 */
final readonly class LoginResponseDto
{
    public function __construct(private LoginStatus $status, private ?string $redirect = null)
    {
    }

    public function getStatus(): LoginStatus
    {
        return $this->status;
    }

    public static function pending(string $redirect): self
    {
        return new self(LoginStatus::PENDING, $redirect);
    }

    public function isPending(): bool
    {
        return $this->status === LoginStatus::PENDING;
    }

    public function getRedirect(): ?string
    {
        return $this->redirect;
    }
}
