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
    public function disableRequiresFreshPasswordAndAuthenticatorEvidence(): void
    {
        $version = TotpRecoveryVersion::initial(1);
        $action = TotpMutationPurpose::Disable;
        $proof = new TotpMutationProof(
            $version, 'current', TotpMutationPurpose::PasswordAndAuthenticator, 1000, 1001,
            TotpMutationProof::credentialRevision('synthetic verifier'),
        );
        self::assertTrue($proof->permits(1, 'current', $action, 1299));
        self::assertFalse($proof->permits(1, 'current', $action, 1300));
        self::assertFalse($proof->permits(1, 'other', $action, 1001));
        self::assertFalse($proof->permits(2, 'current', $action, 1001));
        self::assertTrue($proof->afterSessionRotation('current', 'rotated', 1002)?->matchesCredential('synthetic verifier'));
        self::assertFalse($proof->matchesCredential('different verifier'));
        foreach ([TotpMutationPurpose::Recovery, TotpMutationPurpose::Regenerate] as $purpose) {
            $other = new TotpMutationProof($version, 'current', $purpose, 1000, 1001);
            self::assertFalse($other->permits(1, 'current', $action, 1001));
        }
    }

    #[Test]
    public function legacySerializedProofRotatesWithoutGainingDisableAuthority(): void
    {
        // Frozen five-property PHP payload matching the pre-disable class at dcda6e977.
        // Base64 preserves the NUL bytes of the private property names.
        $payload = base64_decode(
               'TzozNzoiU1BcRG9tYWluXFRvdHBcRHRvc1xUb3RwTXV0YXRpb25Qcm9vZiI6NTp7czo3OiJ2ZXJz'
             . 'aW9uIjtPOjM5OiJTUFxEb21haW5cVG90cFxEdG9zXFRvdHBSZWNvdmVyeVZlcnNpb24iOjM6e3M6'
             . 'NjoidXNlcklkIjtpOjc7czoyMDoiZW5yb2xsbWVudEdlbmVyYXRpb24iO3M6MjM6ImdBQUFBQUFB'
             . 'QUFBQUFBQUFBQUFBQUFBIjtzOjEzOiJzZXRHZW5lcmF0aW9uIjtzOjIzOiJnQkJCQkJCQkJCQkJC'
             . 'QkJCQkJCQkJCQiI7fXM6NTM6IgBTUFxEb21haW5cVG90cFxEdG9zXFRvdHBNdXRhdGlvblByb29m'
             . 'AHNlc3Npb25CaW5kaW5nIjtzOjE0OiJsZWdhY3ktc2Vzc2lvbiI7czo0NjoiAFNQXERvbWFpblxU'
             . 'b3RwXER0b3NcVG90cE11dGF0aW9uUHJvb2YAcHVycG9zZSI7RTo1MDoiU1BcRG9tYWluXFRvdHBc'
             . 'RHRvc1xUb3RwTXV0YXRpb25QdXJwb3NlOlJlZ2VuZXJhdGUiO3M6NTY6IgBTUFxEb21haW5cVG90'
             . 'cFxEdG9zXFRvdHBNdXRhdGlvblByb29mAHByaW1hcnlWZXJpZmllZEF0IjtpOjEwMDA7czo1NToi'
             . 'AFNQXERvbWFpblxUb3RwXER0b3NcVG90cE11dGF0aW9uUHJvb2YAZmFjdG9yVmVyaWZpZWRBdCI7'
             . 'aToxMDAxO30=',
            true,
        );
        self::assertIsString($payload);
        $proof = unserialize($payload, ['allowed_classes' => [
            TotpMutationProof::class,
            TotpRecoveryVersion::class,
            TotpMutationPurpose::class,
        ]]);
        self::assertInstanceOf(TotpMutationProof::class, $proof);
        self::assertTrue($proof->permits(7, 'legacy-session', TotpMutationPurpose::Regenerate, 1002));
        self::assertFalse($proof->permits(7, 'legacy-session', TotpMutationPurpose::Disable, 1002));
        self::assertFalse($proof->matchesCredential('synthetic verifier'));

        $rotated = $proof->afterSessionRotation('legacy-session', 'rotated-session', 1100);
        self::assertNotNull($rotated);
        self::assertFalse($rotated->permits(7, 'legacy-session', TotpMutationPurpose::Regenerate, 1100));
        self::assertTrue($rotated->permits(7, 'rotated-session', TotpMutationPurpose::Regenerate, 1299));
        self::assertFalse($rotated->permits(7, 'rotated-session', TotpMutationPurpose::Disable, 1299));
        self::assertFalse($rotated->permits(7, 'rotated-session', TotpMutationPurpose::Regenerate, 1300));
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
