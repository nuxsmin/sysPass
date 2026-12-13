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

namespace SP\Domain\Common\Providers;

use SP\Domain\Core\Exceptions\InvalidArgumentException;
use SP\Domain\Core\Exceptions\SPException;

use function SP\__u;

/**
 * Class Address
 */
final class Address
{
    public const PATTERN_IP_ADDRESS = '#^(?<address>[\d]{1,3}\.[\d]{1,3}\.[\d]{1,3}\.[\d]{1,3})(?:/(?:(?<mask>[\d]{1,3}\.[\d]{1,3}\.[\d]{1,3}\.[\d]{1,3})|(?<cidr>[\d]{1,2})))?$#';

    /**
     * @throws InvalidArgumentException
     */
    public static function toBinary(string $address): string
    {
        if (!filter_var($address, FILTER_VALIDATE_IP)
            || ($binAddress = @inet_pton($address)) === false
        ) {
            throw new InvalidArgumentException(__u('Invalid IP'), SPException::ERROR, $address);
        }

        return $binAddress;
    }

    /**
     * @throws InvalidArgumentException
     */
    public static function fromBinary(string $address): string
    {
        $stringAddress = @inet_ntop($address);

        if ($stringAddress === false) {
            throw new InvalidArgumentException(__u('Invalid IP'), SPException::ERROR, $address);
        }

        return $stringAddress;
    }

    /**
     * Parses an IPv4 address from either "192.168.0.1", "192.168.0.0/255.255.255.0" or "192.168.0.0/24" formats
     *
     * @throws InvalidArgumentException
     */
    public static function parse4(string $address): array
    {
        if (preg_match(self::PATTERN_IP_ADDRESS, $address, $matches)
            && (!isset($matches['cidr'])
                || filter_var($matches['address'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false)
        ) {
            return $matches;
        }

        throw new InvalidArgumentException(__u('Invalid IP'), SPException::ERROR, $address);
    }

    /**
     * Checks whether an IPv4 address is included within the given IPv4 address and mask.
     *
     * @throws InvalidArgumentException
     */
    public static function check(
        string $address,
        string $inAddress,
        string $inMask
    ): bool {
        if (!filter_var($address, FILTER_VALIDATE_IP)
            || !filter_var($inAddress, FILTER_VALIDATE_IP)
            || !filter_var($inMask, FILTER_VALIDATE_IP)
        ) {
            throw new InvalidArgumentException(__u('Invalid IP'), SPException::ERROR, $address);
        }

        $client = ip2long($address);
        $network = ip2long($inAddress);
        $mask = ip2long($inMask);

        return $client !== false && $network !== false && $mask !== false
            && ($client & $mask) === ($network & $mask);
    }

    /**
     * Converts an IPv4 CIDR prefix length into a dotted-decimal mask.
     *
     * @throws InvalidArgumentException
     */
    public static function cidrToDec(int $bits): string
    {
        if ($bits < 0 || $bits > 32) {
            throw new InvalidArgumentException(__u('Invalid IP'), SPException::ERROR);
        }

        return $bits === 0 ? '0.0.0.0' : long2ip(-1 << (32 - $bits));
    }
}
