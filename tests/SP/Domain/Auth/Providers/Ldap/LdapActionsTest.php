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

namespace SP\Tests\Domain\Auth\Providers\Ldap;

use ArrayIterator;
use Laminas\Ldap\Ldap;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\Exception;
use PHPUnit\Framework\MockObject\MockObject;
use SP\Domain\Core\Events\Event;
use SP\Domain\Auth\Models\AttributeCollection;
use SP\Domain\Auth\Providers\Ldap\LdapActions;
use SP\Domain\Auth\Providers\Ldap\LdapCodeEnum;
use SP\Domain\Auth\Exceptions\LdapException;
use SP\Domain\Auth\Dtos\LdapParams;
use SP\Domain\Auth\Dtos\LdapResults;
use SP\Domain\Auth\Enums\LdapTypeEnum;
use SP\Domain\Core\Events\EventDispatcherInterface;
use SP\Tests\UnitaryTestCase;

/**
 * Class LdapActionsTest
 *
 */
#[Group('unitary')]
class LdapActionsTest extends UnitaryTestCase
{

    private Ldap|MockObject                     $ldap;
    private EventDispatcherInterface|MockObject $eventDispatcher;
    private LdapActions                         $ldapActions;

    /**
     * @throws LdapException
     * @throws Exception
     */
    #[Test]
    public function testGetObjects(): void
    {
        $filter = 'test';
        $iterator = new ArrayIterator(range(0, 9));

        $attributes = array_map(fn() => self::$faker->colorName, range(0, 9));
        $searchBase = self::$faker->colorName;

        $this->ldap->expects(self::once())
                   ->method('search')
                   ->with(
                       $filter,
                       $searchBase,
                       Ldap::SEARCH_SCOPE_SUB,
                       $attributes,
                   )
            ->willReturn($iterator);

        $out = $this->ldapActions->getObjects($filter, $attributes, $searchBase);

        self::assertEquals(new LdapResults($iterator), $out);
    }

    /**
     * @throws LdapException
     */
    #[Test]
    public function testGetObjectsError(): void
    {
        $this->expectGetResultsError();

        $this->ldapActions->getObjects('test');
    }

    /**
     * @return void
     */
    private function expectGetResultsError(): void
    {
        $message = 'test';
        $code = self::$faker->randomNumber();
        $exception = new \Laminas\Ldap\Exception\LdapException(null, $message, $code);

        $this->ldap->expects(self::once())
                   ->method('search')
                   ->willThrowException($exception);

        $this->eventDispatcher->expects(self::once())
                              ->method('notify')
                              ->with('exception', new Event($exception));

        $this->expectException(LdapException::class);
        $this->expectExceptionMessage($message);
        $this->expectExceptionCode($code);
    }

    /**
     * @throws LdapException
     * @throws Exception
     */
    #[Test]
    public function testGetAttributes(): void
    {
        $attributes = $this->buildAttributes();
        $iterator = new ArrayIterator([$attributes]);

        $this->ldap->expects(self::once())
                   ->method('search')
                   ->with(
                       'a_filter',
                       null,
                       Ldap::SEARCH_SCOPE_SUB,
                       [
                           '*', 'entryUUID', 'objectGUID', 'userAccountControl', 'accountExpires', 'lockoutTime',
                           'msDS-User-Account-Control-Computed',
                       ],
                   )
            ->willReturn($iterator);

        $out = $this->ldapActions->getAttributes('a_filter');

        $expected = new AttributeCollection([
                                                'dn' => $attributes['dn'],
                                                'group' => array_filter(
                                                    $attributes['memberof'],
                                                    static fn($key) => $key !== 'count',
                                                    ARRAY_FILTER_USE_KEY
                                                ),
                                                'fullname' => $attributes['displayname'],
                                                'name' => $attributes['givenname'],
                                                'sn' => $attributes['sn'],
                                                'mail' => $attributes['mail'],
                                                'expire' => $attributes['lockouttime'],
                                            ]);

        self::assertEquals($expected, $out);
    }

    #[Test]
    public function getAttributesAcceptsLaminasListsWithoutCount(): void
    {
        $this->ldap->method('search')->willReturn(new ArrayIterator([[
            'dn' => 'uid=synthetic,dc=example,dc=test',
            'memberof' => ['cn=one', 'cn=two'],
            'mail' => ['synthetic@example.test'],
            'entryUUID' => ['167be348-cc78-4bc0-ab55-ba9f51bf650c'],
            'objectGUID' => ["\x00abcdefghijklmn\x20"],
            'userAccountControl' => ['512'],
            'accountExpires' => ['9223372036854775807'],
            'msDS-User-Account-Control-Computed' => ['0'],
        ]]));
        $out = $this->ldapActions->getAttributes('filter');
        self::assertSame(['cn=one', 'cn=two'], $out->get('group'));
        self::assertSame('synthetic@example.test', $out->get('mail'));
        self::assertSame('167be348-cc78-4bc0-ab55-ba9f51bf650c', $out->get('entryUuid'));
        self::assertSame('006162636465666768696a6b6c6d6e20', $out->get('objectGuid'));
        self::assertSame('512', $out->get('accountControl'));
        self::assertSame('9223372036854775807', $out->get('accountExpires'));
        self::assertSame('0', $out->get('computedAccountControl'));
    }

    #[Test]
    public function readsIdentityAtTheBoundDnUsingBaseScope(): void
    {
        $dn = 'uid=synthetic,dc=example,dc=test';
        $uuid = '167be348-cc78-4bc0-ab55-ba9f51bf650c';
        $this->ldap->expects(self::once())->method('search')
            ->with('(objectClass=*)', $dn, Ldap::SEARCH_SCOPE_BASE, ['entryUUID', 'objectGUID'])
            ->willReturn(new ArrayIterator([['dn' => $dn, 'entryUUID' => [$uuid]]]));

        $attributes = $this->ldapActions->getAttributesByDn($dn);

        self::assertSame($dn, $attributes->get('dn'));
        self::assertSame($uuid, $attributes->get('entryUuid'));
    }

    #[Test]
    public function searchesTheBoundDnWithTheLoginFilterAndEligibilityAttributes(): void
    {
        $dn = 'uid=verified,dc=example,dc=test';
        $filter = '(|(uid=shared-alias)(cn=shared-alias))';
        $this->ldap->expects(self::once())->method('search')
            ->with($filter, $dn, Ldap::SEARCH_SCOPE_BASE, [
                '*', 'entryUUID', 'objectGUID', 'userAccountControl', 'accountExpires', 'lockoutTime',
                'msDS-User-Account-Control-Computed',
            ])
            ->willReturn(new ArrayIterator([['dn' => $dn, 'accountExpires' => ['0']]]));

        self::assertSame('0', $this->ldapActions->getAttributes($filter, $dn)->get('accountExpires'));
    }

    /**
     * @return array
     */
    private function buildAttributes(): array
    {
        return [
            'dn' => self::$faker->userName(),
            'memberof' => [
                'count' => 3,
                self::$faker->company(),
                self::$faker->company(),
                self::$faker->company(),
            ],
            'displayname' => self::$faker->name(),
            'givenname' => self::$faker->firstName(),
            'sn' => self::$faker->lastName(),
            'mail' => self::$faker->email(),
            'lockouttime' => self::$faker->unixTime(),
        ];
    }

    /**
     * @throws LdapException
     */
    #[Test]
    public function testGetAttributesError(): void
    {
        $this->expectGetResultsError();

        $this->ldapActions->getAttributes('test');
    }

    /**
     * @throws LdapException
     * @throws Exception
     */
    #[Test]
    public function testSearchGroupsDn(): void
    {
        $expected = [
            [],
            [
                'dn' => self::$faker->name,
            ],
        ];
        $filter = 'test';
        $iterator = new ArrayIterator($expected);

        $this->ldap->expects(self::once())
                   ->method('search')
                   ->with(
                       '(&(cn=AuditGroup)test)',
                       null,
                       Ldap::SEARCH_SCOPE_SUB,
                       ['dn'],
                   )
            ->willReturn($iterator);

        $out = $this->ldapActions->searchGroupsDn('AuditGroup', $filter, null);

        self::assertEquals($expected[1]['dn'], $out[0]);
    }

    /**
     * @throws LdapException
     * @throws Exception
     */
    #[Test]
    public function testSearchGroupsDnNoGroups(): void
    {
        $filter = 'test';
        $iterator = new ArrayIterator();

        $this->ldap->expects(self::once())
                   ->method('search')
                   ->with(
                       '(&(cn=MissingGroup)test)',
                       null,
                       Ldap::SEARCH_SCOPE_SUB,
                       ['dn'],
                   )
            ->willReturn($iterator);

        $this->eventDispatcher->expects(self::once())
                              ->method('notify')
                              ->with('ldap.search.group');

        $this->expectException(LdapException::class);
        $this->expectExceptionMessage('Error while searching the group RDN');
        $this->expectExceptionCode(LdapCodeEnum::NO_SUCH_OBJECT->value);

        $this->ldapActions->searchGroupsDn('MissingGroup', $filter, null);
    }

    /**
     * @throws LdapException
     */
    #[Test]
    public function testSearchGroupsDnError(): void
    {
        $this->expectGetResultsError();

        $this->ldapActions->searchGroupsDn('AuditGroup', 'test', null);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->ldap = $this->createMock(Ldap::class);
        $this->eventDispatcher = $this->createMock(EventDispatcherInterface::class);

        $ldapParams =
            new LdapParams(self::$faker->domainName, LdapTypeEnum::STD, self::$faker->userName, self::$faker->password);

        $this->ldapActions = new LdapActions($this->ldap, $this->eventDispatcher);
    }

}
