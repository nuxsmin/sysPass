<?php
/* Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */
declare(strict_types=1);

namespace SP\Tests\Domain\Auth\Providers\Ldap;

use Laminas\Ldap\Ldap;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\TestWith;
use SP\Domain\Auth\Dtos\LdapParams;
use SP\Domain\Auth\Enums\LdapTypeEnum;
use SP\Domain\Auth\Exceptions\LdapException;
use SP\Domain\Auth\Providers\Ldap\LdapConnection;
use SP\Domain\Core\Events\EventDispatcherInterface;
use SP\Tests\UnitaryTestCase;

#[Group('integration')]
#[RunTestsInSeparateProcesses]
final class LdapsLiveConnectionTest extends UnitaryTestCase
{
    #[TestWith([true])]
    #[TestWith([false])]
    public function testVerifiedTlsOnNonDefaultPort(bool $trustedIdentity): void
    {
        if (getenv('DB_SERVER') !== '127.0.0.1' || getenv('DB_NAME') !== 'syspass_ldaps_synthetic_test') {
            self::markTestSkipped('Requires the isolated TLS LDAP server');
        }
        $ca = $trustedIdentity ? dirname(__DIR__, 6) . '/tests/_output/ldaps-test-certs/ldap.crt'
            : '/etc/ssl/certs/ca-certificates.crt';
        self::assertFileExists($ca);
        self::assertTrue(ldap_set_option(null, LDAP_OPT_X_TLS_CACERTFILE, $ca));
        self::assertTrue(ldap_set_option(null, LDAP_OPT_X_TLS_REQUIRE_CERT, LDAP_OPT_X_TLS_DEMAND));
        if ($trustedIdentity) {
            $raw = ldap_connect('ldaps://127.0.0.1:1636');
            ldap_set_option($raw, LDAP_OPT_PROTOCOL_VERSION, 3);
            $bound = @ldap_bind($raw, 'cn=admin,dc=example,dc=test', 'synthetic-only');
            ldap_get_option($raw, LDAP_OPT_DIAGNOSTIC_MESSAGE, $diagnostic);
            self::assertTrue($bound, (string)$diagnostic);
        }
        $params = LdapParams::fromArray([
            'server' => 'ldaps://127.0.0.1:1636', 'type' => LdapTypeEnum::STD->value,
            'bindUser' => 'cn=admin,dc=example,dc=test', 'bindPass' => 'synthetic-only',
            'searchBase' => null, 'group' => null, 'tlsEnabled' => false,
            'filterUserObject' => null, 'filterGroupObject' => null,
            'filterUserAttributes' => null, 'filterGroupAttributes' => null,
        ]);
        $connection = new LdapConnection(new Ldap(), self::createStub(EventDispatcherInterface::class));
        if (!$trustedIdentity) {
            $this->expectException(LdapException::class);
        }
        $connection->connect($params);
        self::assertTrue($trustedIdentity);
    }
}
