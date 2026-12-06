<?php
/* Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */
declare(strict_types=1);

namespace SP\Tests\Domain\Auth\Providers\Ldap;

use Laminas\Ldap\Ldap;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use SP\Domain\Auth\Dtos\LdapParams;
use SP\Domain\Auth\Dtos\UserLoginDto;
use SP\Domain\Auth\Enums\LdapTypeEnum;
use SP\Domain\Auth\Providers\Ldap\LdapActions;
use SP\Domain\Auth\Providers\Ldap\LdapAuth;
use SP\Domain\Auth\Providers\Ldap\LdapConnection;
use SP\Domain\Auth\Providers\Ldap\LdapStd;
use SP\Domain\Config\Ports\ConfigDataInterface;
use SP\Domain\Core\Events\EventDispatcherInterface;
use SP\Tests\UnitaryTestCase;

#[Group('integration')]
final class LdapLiveConnectionTest extends UnitaryTestCase
{
    public function testSyntheticDirectoryIsReachable(): void
    {
        $this->requireSyntheticDirectory();
        $ldap = ldap_connect('ldap://127.0.0.1:1389');
        self::assertNotFalse($ldap);
        ldap_set_option($ldap, LDAP_OPT_PROTOCOL_VERSION, 3);
        self::assertTrue(ldap_bind($ldap, 'cn=admin,dc=example,dc=test', 'synthetic-only'));
    }

    #[TestWith(['127.0.0.1:1389'])]
    #[TestWith(['ldap://127.0.0.1:1389'])]
    public function testConnectsToConfiguredDirectory(string $server): void
    {
        $this->requireSyntheticDirectory();
        $params = LdapParams::fromArray([
            'server' => $server, 'type' => LdapTypeEnum::STD->value,
            'bindUser' => 'cn=admin,dc=example,dc=test', 'bindPass' => 'synthetic-only',
            'searchBase' => null, 'group' => null, 'tlsEnabled' => false,
            'filterUserObject' => null, 'filterGroupObject' => null,
            'filterUserAttributes' => null, 'filterGroupAttributes' => null,
        ]);
        $connection = new LdapConnection(new Ldap(), self::createStub(EventDispatcherInterface::class));
        $connection->connect($params);
        self::assertTrue(true);
    }

    public function testProviderAuthenticatesAndRejectsWrongPassword(): void
    {
        $this->requireSyntheticDirectory();
        $admin = ldap_connect('ldap://127.0.0.1:1389');
        ldap_set_option($admin, LDAP_OPT_PROTOCOL_VERSION, 3);
        self::assertTrue(ldap_bind($admin, 'cn=admin,dc=example,dc=test', 'synthetic-only'));
        $dn = 'uid=synthetic-user,dc=example,dc=test';
        self::assertTrue(ldap_add($admin, $dn, [
            'objectClass' => ['inetOrgPerson'], 'uid' => 'synthetic-user',
            'cn' => 'Synthetic User', 'sn' => 'User', 'userPassword' => 'synthetic-user-password',
        ]));
        try {
            $params = new LdapParams('127.0.0.1', LdapTypeEnum::STD, 'cn=admin,dc=example,dc=test', 'synthetic-only');
            $params->setPort(1389)->setSearchBase('dc=example,dc=test');
            $ldap = new Ldap();
            $events = self::createStub(EventDispatcherInterface::class);
            $provider = new LdapStd(new LdapConnection($ldap, $events), new LdapActions($ldap, $events, 'dc=example,dc=test'), $params, $events);
            $auth = new LdapAuth($provider, $events, self::createStub(ConfigDataInterface::class));
            $user = new UserLoginDto();
            $user->setLoginUser('synthetic-user');
            $user->setLoginPass('synthetic-user-password');
            self::assertTrue($auth->authenticate($user)->isOk());
            $user->setLoginPass('wrong-synthetic-password');
            self::assertFalse($auth->authenticate($user)->isOk());
        } finally {
            ldap_delete($admin, $dn);
        }
    }

    private function requireSyntheticDirectory(): void
    {
        if (getenv('DB_SERVER') !== '127.0.0.1' || getenv('DB_NAME') !== 'syspass_ldap_synthetic_test') {
            self::markTestSkipped('Requires the isolated synthetic LDAP server');
        }
    }
}
