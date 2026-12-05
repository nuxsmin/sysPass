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

namespace SP\Tests\Infrastructure\Config;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use SP\Domain\Auth\Dtos\LdapParams;
use SP\Domain\Auth\Ports\LdapActionsService;
use SP\Domain\Auth\Ports\LdapConnectionHandler;
use SP\Domain\Auth\Providers\Ldap\LdapStd;
use SP\Domain\Config\Adapters\ConfigData;
use SP\Domain\Config\Services\ConfigFile;
use SP\Domain\Core\Events\EventDispatcherInterface;
use SP\Domain\Storage\Ports\FileCacheService;
use SP\Infrastructure\File\FileHandler;
use SP\Infrastructure\File\XmlFileStorage;
use SP\Tests\UnitaryTestCase;

#[Group('unitary')]
final class ConfigFileStorageTest extends UnitaryTestCase
{
    #[Test]
    public function clearingLdapUserAttributesUsesDefaultLookupAfterXmlReload(): void
    {
        $tempFile = tempnam(sys_get_temp_dir(), 'sp_config_ldap_');
        self::assertNotFalse($tempFile);

        try {
            $cacheMiss = $this->createStub(FileCacheService::class);
            $cacheMiss->method('exists')->willReturn(false);
            $storage = new XmlFileStorage(new FileHandler($tempFile, 'c+'));
            $config = (new ConfigData())
                ->setLdapServer('ldap.example.test')
                ->setLdapType(1)
                ->setLdapBindUser('cn=reader,dc=example,dc=test')
                ->setLdapBindPass('synthetic-password')
                ->setLdapFilterUserAttributes(['employeeNumber']);
            $configFile = new ConfigFile($storage, $cacheMiss, $this->context, $config);
            $configFile->save($config->setLdapFilterUserAttributes([]));
            clearstatcache(true, $tempFile);
            $reloadedFile = new ConfigFile(
                new XmlFileStorage(new FileHandler($tempFile, 'r')),
                $cacheMiss,
                $this->context
            );

            $ldap = new LdapStd(
                $this->createStub(LdapConnectionHandler::class),
                $this->createStub(LdapActionsService::class),
                LdapParams::fromConfig($reloadedFile->getConfigData()),
                $this->createStub(EventDispatcherInterface::class)
            );

            self::assertSame(
                '(&(|(samaccountname=alice)(cn=alice)(uid=alice)(userPrincipalName=alice))'
                . '(|(objectClass=inetOrgPerson)(objectClass=person)(objectClass=simpleSecurityObject)))',
                $ldap->getUserDnFilter('alice')
            );
        } finally {
            unlink($tempFile);
        }
    }

    #[Test]
    public function legacyAndNewLdapFiltersRoundTripThroughXmlStorage(): void
    {
        $tempFile = tempnam(sys_get_temp_dir(), 'sp_config_ldap_');
        self::assertNotFalse($tempFile);

        try {
            $legacyXml = <<<'XML'
                <?xml version="1.0" encoding="utf-8"?>
                <config>
                    <installed>1</installed>
                    <ldapFilterUserObject>(&amp;amp;(objectClass=person)(cn=Demo))</ldapFilterUserObject>
                    <ldapFilterGroupObject>(cn=Demo &amp;amp;amp; Guests)</ldapFilterGroupObject>
                </config>
                XML;
            self::assertNotFalse(file_put_contents($tempFile, $legacyXml));
            clearstatcache(true, $tempFile);

            $cacheMiss = $this->createStub(FileCacheService::class);
            $cacheMiss->method('exists')->willReturn(false);
            $storage = new XmlFileStorage(new FileHandler($tempFile, 'c+'));
            $configFile = new ConfigFile($storage, $cacheMiss, $this->context);
            $config = $configFile->getConfigData();
            self::assertSame('(&(objectClass=person)(cn=Demo))', $config->getLdapFilterUserObject());
            self::assertSame('(cn=Demo &amp; Guests)', $config->getLdapFilterGroupObject());

            $newUserFilter = '(&(objectClass=person)(cn="Demo &lt; Guest"))';
            $configFile->save($config->setLdapFilterUserObject($newUserFilter));
            clearstatcache(true, $tempFile);

            $reloaded = (new ConfigFile(
                new XmlFileStorage(new FileHandler($tempFile, 'r')),
                $cacheMiss,
                $this->context
            ))->getConfigData();
            self::assertSame($newUserFilter, $reloaded->getLdapFilterUserObject());
            self::assertSame('(cn=Demo &amp; Guests)', $reloaded->getLdapFilterGroupObject());
        } finally {
            unlink($tempFile);
        }
    }
}
