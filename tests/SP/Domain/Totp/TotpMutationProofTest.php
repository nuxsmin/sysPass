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
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use SP\Domain\Totp\Dtos\TotpMutationProof;
use SP\Domain\Totp\Dtos\TotpMutationPurpose;
use SP\Domain\Totp\Dtos\TotpRecoveryVersion;

#[Group('unitary')]
final class TotpMutationProofTest extends TestCase
{
    #[Test]
    #[TestWith([1000, 1001, 1299, true])]
    #[TestWith([1000, 1001, 1300, false])]
    #[TestWith([1001, 1000, 1300, false])]
    #[TestWith([1000, 1001, 1000, false])]
    public function testBothVerificationTimesMustBeWithinTheWindow(
        int $primary,
        int $factor,
        int $now,
        bool $allowed
    ): void {
        $version = TotpRecoveryVersion::initial(1);
        $proof = new TotpMutationProof($version, 'current-session', TotpMutationPurpose::Recovery, $primary, $factor);

        self::assertSame($allowed, $proof->permits(1, 'current-session', TotpMutationPurpose::Regenerate, $now));
    }

    #[Test]
    public function testRecoveryProofIsLimitedToItsUserSessionAndActions(): void
    {
        $version = TotpRecoveryVersion::initial(1);
        $proof = new TotpMutationProof($version, 'current-session', TotpMutationPurpose::Recovery, 1000, 1001);

        self::assertTrue($proof->permits(1, 'current-session', TotpMutationPurpose::Regenerate, 1001));
        self::assertTrue($proof->permits(1, 'current-session', TotpMutationPurpose::Replace, 1001));
        self::assertFalse($proof->permits(2, 'current-session', TotpMutationPurpose::Regenerate, 1001));
        self::assertFalse($proof->permits(1, 'other-session', TotpMutationPurpose::Replace, 1001));
    }

    #[Test]
    public function testActionSpecificProofCannotAuthorizeAnotherAction(): void
    {
        $version = TotpRecoveryVersion::initial(1);
        $proof = new TotpMutationProof($version, 'current-session', TotpMutationPurpose::Replace, 1000, 1001);

        self::assertTrue($proof->permits(1, 'current-session', TotpMutationPurpose::Replace, 1001));
        self::assertFalse($proof->permits(1, 'current-session', TotpMutationPurpose::Regenerate, 1001));
    }

    #[Test]
    public function testRotationPreservesFreshnessAndRequiresTheOriginalBinding(): void
    {
        $proof = new TotpMutationProof(TotpRecoveryVersion::initial(1), 'before', TotpMutationPurpose::Recovery, 1000, 1001);

        self::assertNull($proof->afterSessionRotation('wrong', 'after', 1121));
        self::assertNull($proof->afterSessionRotation('before', 'after', 1300));
        $rotated = $proof->afterSessionRotation('before', 'after', 1121);
        self::assertNotNull($rotated);
        self::assertFalse($rotated->permits(1, 'before', TotpMutationPurpose::Replace, 1121));
        self::assertTrue($rotated->permits(1, 'after', TotpMutationPurpose::Replace, 1299));
        self::assertFalse($rotated->permits(1, 'after', TotpMutationPurpose::Replace, 1300));
    }
}
