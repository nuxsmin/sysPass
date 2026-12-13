<?php

declare(strict_types=1);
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
 * This file is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <http://www.gnu.org/licenses/>.
 */

namespace SP\Tests\Domain\ItemPreset\Models;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use SP\Domain\Common\Providers\Address;
use SP\Domain\Core\Exceptions\InvalidArgumentException;
use SP\Domain\ItemPreset\Models\SessionTimeout;

#[Group('unitary')]
final class SessionTimeoutTest extends TestCase
{
    public static function validAddresses(): iterable
    {
        yield 'host' => ['192.0.2.10', '255.255.255.255'];
        yield 'dotted mask' => ['192.0.2.10/255.255.255.0', '255.255.255.0'];
        yield 'CIDR host' => ['192.0.2.10/32', '255.255.255.255'];
        yield 'CIDR subnet' => ['192.0.2.10/24', '255.255.255.0'];
        yield 'CIDR all IPv4' => ['192.0.2.10/0', '0.0.0.0'];
    }

    #[Test]
    #[DataProvider('validAddresses')]
    public function storesTheAddressAndDottedMask(string $input, string $mask): void
    {
        $preset = new SessionTimeout($input, 73);

        self::assertSame('192.0.2.10', $preset->getAddress());
        self::assertSame($mask, $preset->getMask());
        self::assertSame(73, $preset->getTimeout());
    }

    public static function invalidAddresses(): iterable
    {
        yield 'invalid octet' => ['192.0.2.256/24'];
        yield 'above maximum' => ['192.0.2.10/33'];
        yield 'negative prefix' => ['192.0.2.10/-1'];
        yield 'fractional prefix' => ['192.0.2.10/2.5'];
        yield 'missing prefix' => ['192.0.2.10/'];
        yield 'IPv6 CIDR' => ['2001:db8::1/32'];
    }

    #[Test]
    #[DataProvider('invalidAddresses')]
    public function rejectsInvalidCidrInput(string $input): void
    {
        $this->expectException(InvalidArgumentException::class);

        new SessionTimeout($input, 73);
    }

    #[Test]
    public function aZeroPrefixMatchesIpv4ClientsOnly(): void
    {
        $preset = new SessionTimeout('192.0.2.10/0', 73);

        self::assertTrue(Address::check('198.51.100.10', $preset->getAddress(), $preset->getMask()));
        self::assertFalse(Address::check('2001:db8::1', $preset->getAddress(), $preset->getMask()));
    }
}
