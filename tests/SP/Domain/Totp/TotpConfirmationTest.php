<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Tests\Domain\Totp;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use SP\Domain\Totp\Services\TotpConfirmation;

#[Group('unitary')]
final class TotpConfirmationTest extends TestCase
{
    // The six-digit suffixes of the RFC 6238 Appendix B SHA-1 vectors.
    #[Test]
    #[TestWith(['287082', 29, 1])]
    #[TestWith(['287082', 59, 1])]
    #[TestWith(['287082', 89, 1])]
    #[TestWith(['287082', 90, null])]
    #[TestWith(['005924', 1234567890, 41152263])]
    #[TestWith(['05924', 1234567890, null])]
    public function testConfirmation(string $code, int $now, ?int $expectedStep): void
    {
        self::assertSame($expectedStep, (new TotpConfirmation())->matchingStep('12345678901234567890', $code, $now));
    }
}
