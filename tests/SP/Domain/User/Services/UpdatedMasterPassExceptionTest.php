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

namespace SP\Tests\Domain\User\Services;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use SP\Domain\Core\Exceptions\SPException;
use SP\Domain\User\Services\UpdatedMasterPassException;

/**
 * Class UpdatedMasterPassExceptionTest
 */
#[Group('unitary')]
final class UpdatedMasterPassExceptionTest extends TestCase
{
    #[Test]
    public function infoFactoryConstructsExceptionWithExpectedFields(): void
    {
        $exception = UpdatedMasterPassException::info('The master password needs to be updated');

        self::assertInstanceOf(SPException::class, $exception);
        self::assertSame('The master password needs to be updated', $exception->getMessage());
        self::assertSame(SPException::INFO, $exception->getType());
        self::assertSame('Please, restart the session for update it', $exception->getHint());
        self::assertSame(0, $exception->getCode());
    }

    #[Test]
    public function defaultConstructorUsesUpdatedMasterPassDefaults(): void
    {
        $previous = new RuntimeException('Previous');
        $exception = new UpdatedMasterPassException(
            type: SPException::WARNING,
            hint: 'Custom hint',
            code: 42,
            previous: $previous
        );

        self::assertSame('Master password updated', $exception->getMessage());
        self::assertSame(SPException::WARNING, $exception->getType());
        self::assertSame('Custom hint', $exception->getHint());
        self::assertSame(42, $exception->getCode());
        self::assertSame($previous, $exception->getPrevious());
    }

    #[Test]
    public function factoryHelpersSupportAllSeverities(): void
    {
        $error = UpdatedMasterPassException::error('Error message', 'Error hint', 10);
        $warning = UpdatedMasterPassException::warning('Warning message', 'Warning hint', 20);

        self::assertSame('Error message', $error->getMessage());
        self::assertSame(SPException::ERROR, $error->getType());
        self::assertSame('Error hint', $error->getHint());
        self::assertSame(10, $error->getCode());

        self::assertSame('Warning message', $warning->getMessage());
        self::assertSame(SPException::WARNING, $warning->getType());
        self::assertSame('Warning hint', $warning->getHint());
        self::assertSame(20, $warning->getCode());
    }
}
