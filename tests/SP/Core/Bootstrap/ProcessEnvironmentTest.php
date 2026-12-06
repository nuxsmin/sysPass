<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Tests\Core\Bootstrap;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\WithEnvironmentVariable;
use PHPUnit\Framework\TestCase;
use SP\Core\Bootstrap\ProcessEnvironment;

#[Group('unitary')]
#[WithEnvironmentVariable(self::VARIABLE)]
final class ProcessEnvironmentTest extends TestCase
{
    private const VARIABLE = 'SYSPASS_TEST_PROCESS_BOOLEAN';

    #[Test]
    #[TestWith([null])]
    #[TestWith([''])]
    #[TestWith(['   '])]
    #[TestWith(['unrecognized'])]
    public function missingOrInvalidValuesUseTheDefault(?string $value): void
    {
        if ($value !== null) {
            putenv(self::VARIABLE . '=' . $value);
        }

        self::assertTrue(ProcessEnvironment::boolean(self::VARIABLE, true));
        self::assertFalse(ProcessEnvironment::boolean(self::VARIABLE, false));
    }

    #[Test]
    #[TestWith(['1', true])]
    #[TestWith([' TRUE ', true])]
    #[TestWith(['on', true])]
    #[TestWith(['yes', true])]
    #[TestWith(['0', false])]
    #[TestWith([' FALSE ', false])]
    #[TestWith(['off', false])]
    #[TestWith(['no', false])]
    public function recognizedValuesOverrideEitherDefault(string $value, bool $expected): void
    {
        putenv(self::VARIABLE . '=' . $value);

        self::assertSame($expected, ProcessEnvironment::boolean(self::VARIABLE, true));
        self::assertSame($expected, ProcessEnvironment::boolean(self::VARIABLE, false));
    }
}
