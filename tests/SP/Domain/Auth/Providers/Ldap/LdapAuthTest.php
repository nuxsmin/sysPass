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

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Constraint\Callback;
use PHPUnit\Framework\MockObject\Exception;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Rule\InvokedCount;
use SP\Domain\Auth\Dtos\UserLoginDto;
use SP\Domain\Auth\Enums\LdapTypeEnum;
use SP\Domain\Auth\Ports\LdapActionsService;
use SP\Domain\Auth\Ports\LdapService;
use SP\Domain\Auth\Models\AttributeCollection;
use SP\Domain\Auth\Providers\Ldap\LdapAuth;
use SP\Domain\Auth\Exceptions\LdapException;
use SP\Domain\Config\Ports\ConfigDataInterface;
use SP\Domain\Core\Events\EventDispatcherInterface;
use SP\Domain\Core\Exceptions\SPException;
use SP\Tests\UnitaryTestCase;

/**
 * Class LdapAuthTest
 *
 */
#[Group('unitary')]
class LdapAuthTest extends UnitaryTestCase
{

    private LdapService|MockObject $ldap;
    private EventDispatcherInterface|MockObject $eventDispatcher;
    private ConfigDataInterface|MockObject      $configData;
    private LdapAuth                            $ldapAuth;

    #[Test]
    public function malformedAccountStatusIsDenied(): void
    {
        $user = new UserLoginDto();
        $user->setLoginUser('synthetic-user');
        $user->setLoginPass('synthetic-password');
        $actions = $this->createStub(LdapActionsService::class);
        $attributes = $this->buildAttributes();
        $attributes->set('expire', 'invalid');
        $actions->method('getAttributes')->willReturn($attributes);
        $this->ldap->method('getUserDnFilter')->willReturn('filter');
        $this->ldap->method('actions')->willReturn($actions);
        $this->ldap->expects(self::once())->method('connect');
        $result = $this->ldapAuth->authenticate($user);
        self::assertFalse($result->isOk());
        self::assertSame(703, $result->getStatusCode());
    }

    #[Test]
    #[TestWith([true, 512, true, '0', true])]
    #[TestWith([true, 512, true, '9223372036854775807', true])]
    #[TestWith([true, 512, true, '200000000000000000', true])]
    #[TestWith([true, 512, true, '133000000000000000', false])]
    #[TestWith([true, 512, true, '9223372036854775808', false])]
    #[TestWith([true, 512, true, 'invalid', false])]
    #[TestWith([true, 512, true, null, false])]
    #[TestWith([true, null, true, '0', false])]
    #[TestWith([true, 514, true, '0', false])]
    #[TestWith([false, 512, true, '0', false])]
    #[TestWith([true, 512, false, '0', false])]
    #[TestWith([true, 512, true, '0', false, '00112233445566778899aabbccddeeff'])]
    #[TestWith([true, 512, true, '0', false, null])]
    #[TestWith([true, 512, true, '0', false, '102132435465768798a9bacbdcedfe0f', null])]
    #[TestWith([true, 512, true, '0', true, '102132435465768798a9bacbdcedfe0f', null, 0])]
    #[TestWith([true, 512, true, '0', false, '102132435465768798a9bacbdcedfe0f', 0, 16])]
    #[TestWith([true, 512, true, '0', true, '102132435465768798a9bacbdcedfe0f', 133000000000000000, 0])]
    #[TestWith([true, 512, true, '0', false, '102132435465768798a9bacbdcedfe0f', 133000000000000000])]
    #[TestWith([true, 514, true, '0', false, '102132435465768798a9bacbdcedfe0f', 133000000000000000, 0])]
    public function eligibilityUsesOnlyTheServiceBind(
        bool $inGroup,
        ?int $accountControl,
        bool $sameDn,
        ?string $accountExpires,
        bool $expected,
        ?string $objectGuid = '102132435465768798a9bacbdcedfe0f',
        ?int $lockoutTime = 0,
        ?int $computedControl = null,
    ): void
    {
        $actions = $this->createStub(LdapActionsService::class);
        $attributes = $this->buildAttributes();
        unset($attributes['expire']);
        if ($lockoutTime !== null) {
            $attributes->set('expire', $lockoutTime);
        }
        $attributes->set('computedAccountControl', $computedControl);
        if ($accountControl !== null) {
            $attributes->set('accountControl', $accountControl);
        }
        if ($accountExpires !== null) {
            $attributes->set('accountExpires', $accountExpires);
        }
        if ($objectGuid !== null) {
            $attributes->set('objectGuid', $objectGuid);
        }
        $this->configData->method('getLdapType')->willReturn(LdapTypeEnum::ADS->value);
        $actions->method('getAttributes')->willReturn($attributes);
        $this->ldap->method('getUserDnFilter')->willReturn('filter');
        $this->ldap->method('actions')->willReturn($actions);
        $this->ldap->method('isUserInGroup')->willReturn($inGroup);
        $this->ldap->expects(self::once())->method('connect')->with(null, null);

        self::assertSame($expected, $this->ldapAuth->isEligible(
            'synthetic-alias', $sameDn ? $attributes->get('dn') : 'different-dn', '102132435465768798a9bacbdcedfe0f',
        ));
    }

    #[Test]
    #[TestWith([LdapTypeEnum::STD, 'entryUuid', '167be348-cc78-4bc0-ab55-ba9f51bf650c', 'd3725354-9438-40fb-b6d0-bb86fa9b5319'])]
    #[TestWith([LdapTypeEnum::ADS, 'objectGuid', '102132435465768798a9bacbdcedfe0f', '00112233445566778899aabbccddeeff'])]
    #[TestWith([LdapTypeEnum::ADS, 'objectGuid', '102132435465768798a9bacbdcedfe0f', null])]
    #[TestWith([LdapTypeEnum::STD, 'entryUuid', '167be348-cc78-4bc0-ab55-ba9f51bf650c', '167BE348-CC78-4BC0-AB55-BA9F51BF650C', true])]
    public function primaryAuthenticationRechecksDirectoryIdentity(
        LdapTypeEnum $type,
        string $attribute,
        string $originalId,
        ?string $idAfterBind,
        bool $expected = false,
    ): void {
        $user = new UserLoginDto();
        $user->setLoginUser('synthetic-user');
        $user->setLoginPass('synthetic-password');
        $original = new AttributeCollection(['dn' => 'cn=synthetic,dc=example,dc=test', $attribute => $originalId]);
        $afterBind = new AttributeCollection(['dn' => $original->get('dn'), $attribute => $idAfterBind]);
        $bound = false;
        $this->ldap->expects(self::exactly(3))->method('connect')->willReturnCallback(
            static function (?string $dn = null) use (&$bound): void {
                $bound = $bound || $dn !== null;
            }
        );
        $actions = $this->createMock(LdapActionsService::class);
        $otherAliasMatch = new AttributeCollection(['dn' => 'cn=another,dc=example,dc=test', $attribute => $originalId]);
        $actions->method('getAttributes')->willReturnCallback(
            static function () use (&$bound, $original, $otherAliasMatch): AttributeCollection {
                return $bound ? $otherAliasMatch : $original;
            }
        );
        $actions->expects(self::once())->method('getAttributesByDn')->with($original->get('dn'))
            ->willReturnCallback(static function () use (&$bound, $afterBind): AttributeCollection {
                self::assertTrue($bound);

                return $afterBind;
            });
        $this->configData->method('getLdapType')->willReturn($type->value);
        $this->ldap->method('getUserDnFilter')->willReturn('filter');
        $this->ldap->method('actions')->willReturn($actions);
        $this->ldap->method('isUserInGroup')->willReturn(true);

        $result = $this->ldapAuth->authenticate($user);
        self::assertSame($expected, $result->isOk());
        self::assertSame($expected ? 0 : 704, $result->getStatusCode());
        if ($expected) {
            self::assertSame($originalId, $result->getDirectoryId());
        }
    }

    #[Test]
    public function enrollmentEligibilityUsesTheAuthenticatedDnWhenAliasesOverlap(): void
    {
        $dn = 'uid=verified,dc=example,dc=test';
        $uuid = '167be348-cc78-4bc0-ab55-ba9f51bf650c';
        $other = new AttributeCollection([
            'dn' => 'uid=other,dc=example,dc=test',
            'entryUuid' => 'd3725354-9438-40fb-b6d0-bb86fa9b5319',
        ]);
        $verified = new AttributeCollection(['dn' => $dn, 'entryUuid' => $uuid]);
        $actions = $this->createStub(LdapActionsService::class);
        $actions->method('getAttributes')->willReturnCallback(
            static fn(string $filter, ?string $baseDn = null): AttributeCollection =>
                $filter === 'alias-filter' && $baseDn === $dn ? $verified : $other
        );
        $this->ldap->method('getUserDnFilter')->with('shared-alias')->willReturn('alias-filter');
        $this->ldap->method('actions')->willReturn($actions);
        $this->ldap->method('isUserInGroup')->willReturn(true);
        $this->ldap->expects(self::once())->method('connect')->with(null, null);

        self::assertTrue($this->ldapAuth->isEligible('shared-alias', $dn, $uuid));
    }

    /**
     * @throws Exception
     */
    #[Test]
    public function testAuthenticate()
    {
        $userLoginData = new UserLoginDto();
        $userLoginData->setLoginUser(self::$faker->userName);
        $userLoginData->setLoginPass(self::$faker->password);

        $ldapActions = $this->createMock(LdapActionsService::class);

        $connectCounter = new InvokedCount(2);

        $this->ldap
            ->expects($connectCounter)
            ->method('connect')
            ->with(
                new Callback(static fn($user) => match ($connectCounter->numberOfInvocations()) {
                    1 => $user === null,
                    2 => !empty($user),
                    default => false
                }),
                new Callback(static fn($pass) => match ($connectCounter->numberOfInvocations()) {
                    1 => $pass === null,
                    2 => !empty($pass),
                    default => false
                })
            );

        $filter = 'test';

        $this->ldap
            ->expects(self::once())
            ->method('getUserDnFilter')
            ->with($userLoginData->getLoginUser())
            ->willReturn($filter);

        $this->ldap
            ->expects(self::once())
            ->method('actions')
            ->willReturn($ldapActions);

        $attributes = $this->buildAttributes();
        $attributes->set('expire', 0);

        $ldapActions
            ->expects(self::once())
            ->method('getAttributes')
            ->with($filter)
            ->willReturn($attributes);

        $this->ldap
            ->expects(self::once())
            ->method('isUserInGroup')
            ->with($attributes->get('dn'), $userLoginData->getLoginUser(), $attributes->get('group'))
            ->willReturn(true);

        $out = $this->ldapAuth->authenticate($userLoginData);

        self::assertTrue($out->isOk());
    }

    /**
     * @return AttributeCollection
     */
    private function buildAttributes(): AttributeCollection
    {
        return new AttributeCollection([
                                           'dn' => self::$faker->userName,
                                           'group' => [
                                               self::$faker->company,
                                               self::$faker->company,
                                               self::$faker->company,
                                           ],
                                           'fullname' => self::$faker->name,
                                           'name' => self::$faker->firstName,
                                           'sn' => self::$faker->lastName,
                                           'mail' => self::$faker->email,
                                           'expire' => self::$faker->unixTime,
                                       ]);
    }

    /**
     * @throws Exception
     */
    #[Test]
    public function testAuthenticateWithExpireFail()
    {
        $userLoginData = new UserLoginDto();
        $userLoginData->setLoginUser(self::$faker->userName);
        $userLoginData->setLoginPass(self::$faker->password);

        $ldapActions = $this->createMock(LdapActionsService::class);

        $this->ldap
            ->expects(self::once())
            ->method('connect')
            ->with(null, null);

        $filter = 'test';

        $this->ldap
            ->expects(self::once())
            ->method('getUserDnFilter')
            ->with($userLoginData->getLoginUser())
            ->willReturn($filter);

        $this->ldap
            ->expects(self::once())
            ->method('actions')
            ->willReturn($ldapActions);

        $attributes = $this->buildAttributes();

        $ldapActions
            ->expects(self::once())
            ->method('getAttributes')
            ->with($filter)
            ->willReturn($attributes);

        $this->ldap
            ->expects(self::once())
            ->method('isUserInGroup')
            ->with($attributes->get('dn'), $userLoginData->getLoginUser(), $attributes->get('group'))
            ->willReturn(true);

        $out = $this->ldapAuth->authenticate($userLoginData);

        self::assertFalse($out->isOk());
    }

    /**
     * @throws Exception
     */
    #[Test]
    public function testAuthenticateWithGroupFail()
    {
        $userLoginData = new UserLoginDto();
        $userLoginData->setLoginUser(self::$faker->userName);
        $userLoginData->setLoginPass(self::$faker->password);

        $ldapActions = $this->createMock(LdapActionsService::class);

        $this->ldap
            ->expects(self::once())
            ->method('connect')
            ->with(null, null);

        $filter = 'test';

        $this->ldap
            ->expects(self::once())
            ->method('getUserDnFilter')
            ->with($userLoginData->getLoginUser())
            ->willReturn($filter);

        $this->ldap
            ->expects(self::once())
            ->method('actions')
            ->willReturn($ldapActions);

        $attributes = $this->buildAttributes();

        $ldapActions
            ->expects(self::once())
            ->method('getAttributes')
            ->with($filter)
            ->willReturn($attributes);

        $this->ldap
            ->expects(self::once())
            ->method('isUserInGroup')
            ->with($attributes->get('dn'), $userLoginData->getLoginUser(), $attributes->get('group'))
            ->willReturn(false);

        $out = $this->ldapAuth->authenticate($userLoginData);

        self::assertFalse($out->isOk());
    }

    /**
     * @throws Exception
     */
    #[Test]
    public function testAuthenticateFailConnect()
    {
        $userLoginData = new UserLoginDto();
        $userLoginData->setLoginUser(self::$faker->userName);
        $userLoginData->setLoginPass(self::$faker->password);

        $ldapActions = $this->createMock(LdapActionsService::class);

        $this->ldap
            ->expects(self::once())
            ->method('connect')
            ->willThrowException(new LdapException('Exception', SPException::ERROR, null, 1));

        $filter = 'test';

        $this->ldap
            ->expects(self::never())
            ->method('getUserDnFilter');

        $this->ldap
            ->expects(self::never())
            ->method('actions');

        $ldapActions
            ->expects(self::never())
            ->method('getAttributes');

        $out = $this->ldapAuth->authenticate($userLoginData);

        self::assertFalse($out->isOk());
        self::assertEquals(1, $out->getStatusCode());
    }

    #[Test]
    public function testIsAuthGrantedFalseWhenDatabaseEnabled()
    {
        $this->configData
            ->expects(self::once())
            ->method('isLdapDatabaseEnabled')
            ->willReturn(true);

        self::assertFalse($this->ldapAuth->isAuthGranted());
    }

    #[Test]
    public function testIsAuthGrantedTrueWhenDatabaseDisabled()
    {
        $this->configData
            ->expects(self::once())
            ->method('isLdapDatabaseEnabled')
            ->willReturn(false);

        self::assertTrue($this->ldapAuth->isAuthGranted());
    }


    protected function setUp(): void
    {
        parent::setUp();

        $this->ldap = $this->createMock(LdapService::class);
        $this->eventDispatcher = $this->createMock(EventDispatcherInterface::class);
        $this->configData = $this->createMock(ConfigDataInterface::class);

        $this->ldapAuth = new LdapAuth($this->ldap, $this->eventDispatcher, $this->configData);
    }
}
