<?php
declare(strict_types=1);
/**
 * sysPass
 * @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
 * This file is part of sysPass, distributed under the GNU General Public License v3 or later.
 */

namespace SP\Tests\Infrastructure\Crypt;

use PDO;
use PDOStatement;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use SP\Domain\Common\Services\ServiceException;
use SP\Domain\Database\Ports\DbStorageHandler;
use SP\Infrastructure\Crypt\TemporaryKeyCleanup;

final class TemporaryKeyCleanupTest extends TestCase
{
    #[Test]
    public function refusesNonTransactionalConfigStorage(): void
    {
        $engine = $this->createStub(PDOStatement::class);
        $engine->method('fetchColumn')->willReturn('MyISAM');
        $pdo = $this->createMock(PDO::class);
        $pdo->method('inTransaction')->willReturn(false);
        $pdo->method('query')->willReturn($engine);
        $pdo->expects(self::never())->method('beginTransaction');
        $storage = $this->createStub(DbStorageHandler::class);
        $storage->method('getConnection')->willReturn($pdo);
        $this->expectException(ServiceException::class);
        (new TemporaryKeyCleanup($storage))->cleanup();
    }
}
