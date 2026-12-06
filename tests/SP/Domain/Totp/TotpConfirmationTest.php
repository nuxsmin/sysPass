<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Tests\Domain\Totp;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use SP\Domain\Totp\Services\TotpConfirmation;

final class TotpConfirmationTest extends TestCase
{
    // The six-digit suffixes of the RFC 6238 Appendix B SHA-1 vectors.
    #[TestWith(['287082', 59, true])]
    #[TestWith(['287082', 89, true])]
    #[TestWith(['287082', 90, false])]
    #[TestWith(['005924', 1234567890, true])]
    #[TestWith(['05924', 1234567890, false])]
    public function testConfirmation(string $code, int $now, bool $expected): void
    {
        self::assertSame($expected, (new TotpConfirmation())->matchingStep('12345678901234567890', $code, $now) !== null);
    }
}
