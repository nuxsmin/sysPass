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
 * sysPass is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with sysPass.  If not, see <http://www.gnu.org/licenses/>.
 */

namespace SP\Tests\Infrastructure\Database;

use Aura\SqlQuery\QueryFactory;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use SP\Infrastructure\Database\QueryData;

#[Group('unitary')]
final class QueryDataTest extends TestCase
{
    private QueryFactory $queryFactory;

    protected function setUp(): void
    {
        $this->queryFactory = new QueryFactory('mysql');
    }

    #[Test]
    public function getQueryCountResetsOrderAndPaginationOnSimpleSelect(): void
    {
        $select = $this->queryFactory
            ->newSelect()
            ->cols(['id', 'name'])
            ->from('Account')
            ->where('clientId = :clientId', ['clientId' => 1])
            ->orderBy(['name ASC'])
            ->limit(10)
            ->offset(20);

        $countQuery = QueryData::build($select)->getQueryCount();
        $sql = preg_replace('/\s+/', ' ', $countQuery->getStatement());

        self::assertSame(['clientId' => 1], $countQuery->getBindValues());
        self::assertStringStartsWith('SELECT COUNT(*) FROM `Account` WHERE clientId = :clientId', $sql);
        self::assertStringNotContainsString('ORDER BY', $sql);
        self::assertStringNotContainsString('LIMIT', $sql);
        self::assertStringNotContainsString('OFFSET', $sql);
    }

    #[Test]
    public function getQueryCountPreservesDistinctGroupByAndHavingInSubselect(): void
    {
        $select = $this->queryFactory
            ->newSelect()
            ->distinct()
            ->cols(['Account.id', 'Account.name'])
            ->from('Account')
            ->innerJoin('AccountToTag', 'AccountToTag.accountId = Account.id')
            ->where('AccountToTag.tagId IN (:tag0, :tag1)', ['tag0' => 10, 'tag1' => 11])
            ->groupBy(['Account.id'])
            ->having('COUNT(DISTINCT AccountToTag.tagId) = 2')
            ->orderBy(['Account.name ASC'])
            ->limit(10)
            ->offset(5);

        $countQuery = QueryData::build($select)->getQueryCount();
        $sql = preg_replace('/\s+/', ' ', $countQuery->getStatement());

        self::assertSame(['tag0' => 10, 'tag1' => 11], $countQuery->getBindValues());
        self::assertStringContainsString('SELECT COUNT(*) FROM (', $sql);
        self::assertStringContainsString('SELECT DISTINCT', $sql);
        self::assertStringContainsString('GROUP BY `Account`.`id`', $sql);
        self::assertStringContainsString('HAVING COUNT(DISTINCT `AccountToTag`.`tagId`) = 2', $sql);
        self::assertStringNotContainsString('ORDER BY', $sql);
        self::assertStringNotContainsString('LIMIT', $sql);
        self::assertStringNotContainsString('OFFSET', $sql);
    }
}
