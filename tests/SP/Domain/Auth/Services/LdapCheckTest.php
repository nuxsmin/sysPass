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

namespace SP\Tests\Domain\Auth\Services;

use ArrayIterator;
use Laminas\Ldap\Ldap;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use SP\Domain\Auth\Ports\LdapActionsService;
use SP\Domain\Auth\Ports\LdapConnectionHandler;
use SP\Domain\Auth\Exceptions\LdapException;
use SP\Domain\Auth\Dtos\LdapParams;
use SP\Domain\Auth\Dtos\LdapResults;
use SP\Domain\Auth\Enums\LdapTypeEnum;
use SP\Domain\Auth\Providers\Ldap\LdapActions;
use SP\Domain\Auth\Services\LdapCheck;
use SP\Tests\UnitaryTestCase;

/**
 * Class LdapCheckTest
 */
#[Group('unitary')]
class LdapCheckTest extends UnitaryTestCase
{

    private LdapCheck                        $ldapCheck;
    private LdapConnectionHandler|MockObject $ldapConnection;
    private MockObject|LdapActionsService    $ldapActionsService;

    /**
     * @throws LdapException
     */
    #[Test]
    public function testGetObjectsByFilterWithParams()
    {
        $ldapData = $this->getLdapData();

        $ldapResults = new LdapResults(new ArrayIterator($ldapData));

        $this->ldapActionsService
            ->expects($this->once())
            ->method('getObjects')
            ->with('a_filter', ['dn'])
            ->willReturn($ldapResults);

        $out = $this->ldapCheck->getObjectsByFilter($this->getLdapParams(), 'a_filter');

        $this->assertEquals(5, $out->count());

        $results = $out->getResults();

        foreach ($ldapData as $index => $data) {
            $this->assertEquals($data['dn'], $results[0]['items'][$index]);
        }
    }

    /**
     * @return array|array[]
     */
    private function getLdapData(): array
    {
        return array_map(
            static fn() => [
                'count' => self::$faker->randomNumber(2),
                'dn' => self::$faker->userName(),
                'email' => [self::$faker->email(), self::$faker->email()],
                'member' => self::$faker->userName(),
                'memberUid' => self::$faker->uuid(),
                'uniqueMember' => self::$faker->uuid()
            ],
            range(0, 4)
        );
    }

    /**
     * @return LdapParams
     */
    private function getLdapParams(): LdapParams
    {
        return new LdapParams('a_server', LdapTypeEnum::STD, 'a_dn', 'a_pass');
    }

    /**
     * @throws LdapException
     */
    #[Test]
    public function testGetObjectsByFilterWithConnectionException()
    {
        $this->ldapActionsService
            ->expects($this->never())
            ->method('getObjects');

        $this->ldapConnection
            ->expects($this->once())
            ->method('connect')
            ->willThrowException(LdapException::error('test'));

        $this->expectException(LdapException::class);
        $this->expectExceptionMessage('test');

        $this->ldapCheck->getObjectsByFilter($this->getLdapParams(), 'a_filter');
    }

    /**
     * @throws LdapException
     */
    #[Test]
    public function testGetObjectsByFilterWithObjectsException()
    {
        $this->ldapActionsService
            ->expects($this->once())
            ->method('getObjects')
            ->willThrowException(LdapException::error('test'));

        $this->expectException(LdapException::class);
        $this->expectExceptionMessage('test');

        $this->ldapCheck->getObjectsByFilter($this->getLdapParams(), 'a_filter');
    }

    /**
     * @throws LdapException
     */
    #[Test]
    public function testGetObjectsWithParams()
    {
        $ldapParams = $this->getLdapParams();
        $ldapParams->setFilterUserObject('a_user_filter');
        $ldapParams->setFilterGroupObject('a_group_filter');

        $ldapData = $this->getLdapData();

        $ldapResults = new LdapResults(new ArrayIterator($ldapData));

        $this->ldapActionsService
            ->expects($this->exactly(3))
            ->method('getObjects')
            ->with(
                ...
                self::withConsecutive(
                    ['a_user_filter', ['dn']],
                    ['a_user_filter', ['member', 'memberUid', 'uniqueMember']],
                    ['a_group_filter', ['dn']],
                )
            )
            ->willReturn($ldapResults);

        $out = $this->ldapCheck->getObjects($ldapParams);

        $this->assertEquals(10, $out->count());

        $results = $out->getResults();

        foreach ($ldapData as $index => $data) {
            $this->assertEquals($data['dn'], $results[0]['items'][$index]);
        }
    }

    /**
     * @throws LdapException
     */
    #[Test]
    #[DataProvider('shortGroupNames')]
    public function testGetObjectsResolvesShortGroupName(string $group, string $escapedGroup): void
    {
        $base = 'ou=application,dc=example,dc=test';
        $groupDn = "cn=$group,$base";
        $userDn = "uid=audit-user,$base";
        $params = $this->getLdapParams()->setGroup($group)->setSearchBase($base);
        $params->setFilterGroupObject('(objectClass=groupOfNames)');
        $params->setFilterUserObject('(objectClass=inetOrgPerson)');
        $params->setFilterGroupAttributes(['memberOf']);

        $this->ldapConnection->expects(self::once())->method('connect')->with($params);
        $client = $this->createMock(Ldap::class);
        $client->expects(self::exactly(3))->method('search')->with(
            ...self::withConsecutive(
                ["(&(cn=$escapedGroup)(objectClass=groupOfNames))", $base, Ldap::SEARCH_SCOPE_SUB, ['dn']],
                ["(&(|(memberOf=cn=$escapedGroup,$base))(objectClass=inetOrgPerson))", null, Ldap::SEARCH_SCOPE_SUB, ['dn']],
                ["(&(cn=$escapedGroup)(|(memberUid=*)(member=*)(uniqueMember=*))(objectClass=groupOfNames))",
                    null, Ldap::SEARCH_SCOPE_SUB, ['member', 'memberUid', 'uniqueMember']],
            )
        )->willReturn(
            new ArrayIterator([['dn' => $groupDn]]),
            new ArrayIterator([['dn' => $userDn]]),
            new ArrayIterator(),
        );

        $check = new LdapCheck(
            $this->ldapConnection,
            new LdapActions($client, $this->eventDispatcherStub),
            $this->eventDispatcherStub
        );
        $result = $check->getObjects($params, false);

        self::assertSame(1, $result->count());
        self::assertSame([$userDn], $result->getResults()[0]['items']);
    }

    public static function shortGroupNames(): array
    {
        return [
            'literal asterisk in CN' => ['audit*members', 'audit\\2amembers'],
            'name beginning with cn' => ['cn-audit-members', 'cn-audit-members'],
        ];
    }

    #[Test]
    public function testGetObjectsRejectsAmbiguousShortGroupName(): void
    {
        $base = 'dc=example,dc=test';
        $groupFilter = '(objectClass=groupOfNames)';
        $params = $this->getLdapParams()->setGroup('audit-members')->setSearchBase($base);
        $params->setFilterGroupObject($groupFilter);
        $this->ldapActionsService->expects(self::once())
            ->method('searchGroupsDn')
            ->with('audit-members', $groupFilter, $base)
            ->willReturn([
                "cn=audit-members,ou=first,$base",
                "cn=audit-members,ou=second,$base",
            ]);
        $this->ldapActionsService->expects(self::never())->method('getObjects');

        $this->expectException(LdapException::class);
        $this->expectExceptionMessage('LDAP group name is ambiguous. Use a search base or group filter that identifies one group.');
        $this->ldapCheck->getObjects($params, false);
    }

    /** @throws LdapException */
    #[Test]
    public function testGetObjectsWithNoParams()
    {
        $ldapDataUsers = $this->getLdapData();
        $ldapDataGroups = $this->getLdapData();

        $ldapResultsUsers = new LdapResults(new ArrayIterator($ldapDataUsers));
        $ldapResultsGroups = new LdapResults(new ArrayIterator($ldapDataGroups));

        $this->ldapActionsService
            ->expects($this->exactly(3))
            ->method('getObjects')
            ->with(
                ...
                self::withConsecutive(
                    ['(|(objectClass=inetOrgPerson)(objectClass=person)(objectClass=simpleSecurityObject))', ['dn']],
                    [
                        '(|(objectClass=inetOrgPerson)(objectClass=person)(objectClass=simpleSecurityObject))',
                        ['member', 'memberUid', 'uniqueMember']
                    ],
                    ['(|(objectClass=groupOfNames)(objectClass=groupOfUniqueNames)(objectClass=group))', ['dn']],
                )
            )
            ->willReturn($ldapResultsUsers, $ldapResultsUsers, $ldapResultsGroups);

        $out = $this->ldapCheck->getObjects($this->getLdapParams());

        $this->assertEquals(10, $out->count());

        $results = $out->getResults();

        foreach ($ldapDataUsers as $index => $data) {
            $this->assertEquals($data['dn'], $results[0]['items'][$index]);
        }

        foreach ($ldapResultsGroups as $index => $data) {
            $this->assertEquals($data['dn'], $results[1]['items'][$index]);
        }
    }

    /**
     * @throws LdapException
     */
    #[Test]
    public function testGetObjectsWitConnectionException()
    {
        $this->ldapActionsService
            ->expects($this->never())
            ->method('getObjects');

        $this->ldapConnection
            ->expects($this->once())
            ->method('connect')
            ->willThrowException(LdapException::error('test'));

        $this->expectException(LdapException::class);
        $this->expectExceptionMessage('test');

        $this->ldapCheck->getObjects($this->getLdapParams());
    }

    /**
     * @throws LdapException
     */
    #[Test]
    public function testGetObjectsWitObjectsException()
    {
        $this->ldapActionsService
            ->expects($this->once())
            ->method('getObjects')
            ->willThrowException(LdapException::error('test'));

        $this->expectException(LdapException::class);
        $this->expectExceptionMessage('test');

        $this->ldapCheck->getObjects($this->getLdapParams());
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->ldapConnection = $this->createMock(LdapConnectionHandler::class);
        $this->ldapActionsService = $this->createMock(LdapActionsService::class);

        $this->ldapCheck = new LdapCheck(
            $this->ldapConnection,
            $this->ldapActionsService,
            $this->eventDispatcherStub
        );
    }
}
