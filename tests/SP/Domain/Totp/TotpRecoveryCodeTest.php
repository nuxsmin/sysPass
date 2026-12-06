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

namespace SP\Tests\Domain\Totp;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use SP\Domain\Totp\Dtos\TotpRecoveryVersion;
use SP\Domain\Totp\Services\TotpRecoveryCode;

#[Group('unitary')]
final class TotpRecoveryCodeTest extends TestCase
{
    #[Test]
    public function issuedCodesUseTheCanonicalFormatAndOneCodePerSlot(): void
    {
        $codes = TotpRecoveryCode::generateSet();
        self::assertSame(range(1, 10), array_keys($codes));
        foreach ($codes as $slot => $code) {
            self::assertMatchesRegularExpression('/\Av1-(?:0[1-9]|10)-[0-9a-f]{32}\z/', $code);
            self::assertSame($slot, TotpRecoveryCode::slot($code));
        }
    }

    #[Test]
    public function scopedHashInputPreservesTheExistingVerifierFormat(): void
    {
        $version = new TotpRecoveryVersion(65535, 'g' . str_repeat('a', 22), 'g' . str_repeat('b', 22));
        $code = 'v1-10-00112233445566778899aabbccddeeff';
        self::assertSame(
            '65535:gbbbbbbbbbbbbbbbbbbbbbbv1-10-00112233445566778899aabbccddeeff',
            TotpRecoveryCode::hashInput($version, $code)
        );
    }
}
