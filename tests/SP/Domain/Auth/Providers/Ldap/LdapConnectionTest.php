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

use Laminas\Ldap\Ldap;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\MockObject\Exception;
use PHPUnit\Framework\MockObject\MockObject;
use SP\Domain\Core\Context\ContextException;
use SP\Domain\Auth\Providers\Ldap\LdapConnection;
use SP\Domain\Auth\Exceptions\LdapException;
use SP\Domain\Auth\Dtos\LdapParams;
use SP\Domain\Auth\Enums\LdapTypeEnum;
use SP\Domain\Core\Events\EventDispatcherInterface;
use SP\Domain\Core\Exceptions\SPException;
use SP\Tests\UnitaryTestCase;

use function PHPUnit\Framework\once;

/**
 * Class LdapConnectionTest
 *
 */
#[Group('unitary')]
class LdapConnectionTest extends UnitaryTestCase
{
    private LdapConnection                      $ldapConnection;
    private EventDispatcherInterface|MockObject $eventDispatcher;
    private Ldap|MockObject                     $ldap;
    private LdapParams                          $ldapParams;

    #[TestWith(['ldap://directory.example:1389', 'ldap://directory.example:1389', 1389])]
    #[TestWith(['ldaps://directory.example:1636', 'ldaps://directory.example:1636', 1636])]
    #[TestWith(['directory.example:1389', 'directory.example', 1389])]
    #[TestWith(['ldaps://directory.example', 'ldaps://directory.example:636', 636])]
    #[TestWith(['ldap://directory.example', 'ldap://directory.example:389', 389])]
    #[TestWith(['LDAPS://directory.example:1636', 'ldaps://directory.example:1636', 1636])]
    #[TestWith(['LDAP://directory.example', 'ldap://directory.example:389', 389])]
    #[TestWith(['directory.example', 'directory.example', 389])]
    public function testConfiguredUrlPreservesPort(string $server, string $expectedHost, int $port): void
    {
        $params = LdapParams::fromArray([
            'server' => $server, 'type' => LdapTypeEnum::STD->value,
            'bindUser' => 'cn=synthetic', 'bindPass' => 'synthetic',
            'searchBase' => null, 'group' => null, 'tlsEnabled' => false,
            'filterUserObject' => null, 'filterGroupObject' => null,
            'filterUserAttributes' => null, 'filterGroupAttributes' => null,
        ]);
        $this->ldap->expects(self::once())->method('setOptions')->with(self::callback(
            static fn(array $options): bool => $options['host'] === $expectedHost && $options['port'] === $port
        ));
        $this->ldapConnection->connect($params);
    }

    #[Test]
    public function configuredHostAndPortArePassedToLdap(): void
    {
        $this->ldap->expects(self::once())->method('setOptions')->with(self::callback(
            fn(array $options): bool => $options['host'] === $this->ldapParams->getServer()
                && $options['port'] === $this->ldapParams->getPort()
        ));
        $this->ldapConnection->connect($this->ldapParams);
    }

    #[Test]
    public function configuredSearchBaseIsPassedToTheConnection(): void
    {
        $this->ldapParams->setSearchBase('ou=synthetic,dc=example,dc=test');
        $this->ldap->expects(self::once())->method('setOptions')->with(self::callback(
            static fn(array $options): bool => ($options['baseDn'] ?? null) === 'ou=synthetic,dc=example,dc=test'
        ));
        $this->ldapConnection->connect($this->ldapParams);
    }

    /**
     * @throws LdapException
     */
    #[Test]
    public function testCheckConnection(): void
    {
        $this->ldap
            ->expects(self::once())
            ->method('bind')
            ->with($this->ldapParams->getBindDn(), $this->ldapParams->getBindPass());

        $this->eventDispatcher
            ->expects(once())
            ->method('notify')
            ->with('ldap.check.connection');

        $this->ldapConnection->connect($this->ldapParams);
    }

    /**
     * @throws LdapException
     */
    #[Test]
    public function testCheckConnectionError(): void
    {
        $this->expectConnectError();

        $this->ldapConnection->connect($this->ldapParams);
    }

    #[Test]
    public function failedBindPreservesTheExceptionCodeAfterUnbind(): void
    {
        $this->ldap->method('bind')->willThrowException(
            new \Laminas\Ldap\Exception\LdapException(null, 'synthetic bind failure', 49)
        );
        $this->ldap->method('getLastError')->willReturn('synthetic bind failure');
        $this->ldap->method('getLastErrorCode')->willReturn(0);
        $this->expectException(LdapException::class);
        $this->expectExceptionCode(49);
        $this->ldapConnection->connect($this->ldapParams);
    }

    /**
     * @return void
     */
    private function expectConnectError(): void
    {
        $this->ldap
            ->expects(self::once())
            ->method('bind')
            ->with($this->ldapParams->getBindDn(), $this->ldapParams->getBindPass())
            ->willThrowException(new \Laminas\Ldap\Exception\LdapException());

        $this->eventDispatcher
            ->expects(self::exactly(2))
            ->method('notify')
            ->with(...self::withConsecutive(['exception'], ['ldap.bind']));

        $this->ldap
            ->expects(self::exactly(2))
            ->method('getLastError')
            ->willReturn('error');

        $errorCode = self::$faker->randomNumber();

        $this->ldap
            ->expects(self::once())
            ->method('getLastErrorCode')
            ->willReturn($errorCode);

        $this->expectException(LdapException::class);
        $this->expectExceptionMessage('LDAP connection error');
        $this->expectExceptionCode($errorCode);
    }

    /**
     * @throws LdapException
     */
    #[Test]
    public function testConnect(): void
    {
        $this->ldap
            ->expects(self::once())
            ->method('bind')
            ->with($this->ldapParams->getBindDn(), $this->ldapParams->getBindPass());

        $this->ldapConnection->connect($this->ldapParams);
    }

    /**
     * @throws LdapException
     */
    #[Test]
    public function testConnectError(): void
    {
        $this->expectConnectError();

        $this->ldapConnection->connect($this->ldapParams);
    }

    /**
     * @throws ContextException
     * @throws Exception
     * @throws LdapException
     * @throws SPException
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->ldapParams = new LdapParams(
            self::$faker->domainName,
            LdapTypeEnum::STD,
            'cn=test,dc=example,dc=com',
            self::$faker->password
        );
        $this->ldapParams->setPort(10389);
        $this->ldapParams->setGroup('cn=Test Group,ou=Groups,dc=example,dc=con');
        $this->ldapParams->setSearchBase('dc=example,dc=com');
        $this->ldapParams->setTlsEnabled(true);

        $this->ldap = $this->createMock(Ldap::class);
        $this->eventDispatcher = $this->createMock(EventDispatcherInterface::class);

        $this->ldapConnection =
            new LdapConnection($this->ldap, $this->eventDispatcher, true);
    }

}
