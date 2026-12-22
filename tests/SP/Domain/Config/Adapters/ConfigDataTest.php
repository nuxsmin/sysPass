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

namespace SP\Tests\Domain\Config\Adapters;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use SP\Domain\Config\Adapters\ConfigData;

#[Group('unitary')]
final class ConfigDataTest extends TestCase
{
    #[Test]
    public function ldapFiltersKeepTheirStorageEncodingAcrossReloads(): void
    {
        $filter = " (&(cn=\"A &amp; B\")(n<=3)(n>=1)) ";
        $encoded = " (&amp;(cn=\"A &amp;amp; B\")(n&lt;=3)(n&gt;=1)) ";
        $config = ConfigData::fromStorage([]);
        $config->setLdapFilterUserObject($filter)->setLdapFilterGroupObject($filter);
        $stored = $config->getAttributes();
        self::assertSame($encoded, $stored['ldapFilterUserObject']);
        self::assertSame($encoded, $stored['ldapFilterGroupObject']);

        $loaded = ConfigData::fromStorage($stored);
        self::assertSame($filter, $loaded->getLdapFilterUserObject());
        self::assertSame($filter, $loaded->getLdapFilterGroupObject());
        self::assertNull($loaded->setLdapFilterUserObject(null)->getLdapFilterUserObject());
        self::assertNull($loaded->setLdapFilterGroupObject(null)->getLdapFilterGroupObject());
    }

    #[Test]
    public function testBlankStoredEventSelectionsAreIgnored(): void
    {
        $config = ConfigData::fromStorage([
            'logEvents' => '',
            'mailEvents' => ['create.account', '', 'edit.account'],
        ]);

        self::assertSame([], $config->getLogEvents());
        self::assertSame([0 => 'create.account', 2 => 'edit.account'], $config->getMailEvents());
    }

    #[Test]
    public function testSiteAppearanceRoundTripsIndependentlyOfVisualTheme(): void
    {
        $config = ConfigData::fromStorage(['siteTheme' => 'material-blue']);
        self::assertNull($config->getSiteThemeMode());

        $config->setSiteThemeMode('dark');
        $stored = ConfigData::fromStorage($config->getAttributes());
        self::assertSame('dark', $stored->getSiteThemeMode());
        self::assertSame('material-blue', $stored->getSiteTheme());

        $stored->setSiteThemeMode(null);
        self::assertNull(ConfigData::fromStorage($stored->getAttributes())->getSiteThemeMode());
        self::assertNull(ConfigData::fromStorage(['siteThemeMode' => 'unsupported'])->getSiteThemeMode());
    }

    #[Test]
    public function testNullLdapUserFilterAttributesReturnAnEmptyArray(): void
    {
        $config = new ConfigData();
        $config->setLdapFilterUserAttributes(null);

        self::assertSame([], $config->getLdapFilterUserAttributes());
    }

    #[Test]
    public function testNullLdapGroupFilterAttributesReturnAnEmptyArray(): void
    {
        $config = new ConfigData();
        $config->setLdapFilterGroupAttributes(null);

        self::assertSame([], $config->getLdapFilterGroupAttributes());
    }
}
