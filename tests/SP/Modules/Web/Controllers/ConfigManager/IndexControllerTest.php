<?php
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

declare(strict_types=1);

namespace Controllers\ConfigManager;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\MockObject\Exception;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use SP\Domain\Config\Ports\ConfigDataInterface;
use SP\Domain\Core\Exceptions\SPException;
use SP\Domain\Totp\Ports\TotpRecoveryService;
use SP\Domain\User\Models\ProfileData;
use SP\Modules\Web\Presenters\ConfigManagerPresenter;
use SP\Tests\BodyChecker;
use SP\Tests\IntegrationTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Class IndexControllerTest
 */
#[Group('integration')]
class IndexControllerTest extends IntegrationTestCase
{
    #[Test]
    public function ldapFormRestoresSavedUserAndGroupFiltersAndAttributes(): void
    {
        $userAttributes = ['uid', 'employeeNumber'];
        $groupAttributes = ['memberOf', 'customMembership'];
        $configData = $this->createConfiguredStub(ConfigDataInterface::class, array_merge(
            $this->getConfigData(),
            [
                'getLdapFilterUserAttributes' => $userAttributes,
                'getLdapFilterGroupAttributes' => $groupAttributes,
                'getLdapBindUser' => 'cn="Demo & Guests",dc=example',
                'getLdapBase' => 'ou=R&D,dc=example',
                'getLdapGroup' => 'cn=R&D,dc=example',
                'getLdapFilterUserObject' => '(&(objectClass=inetOrgPerson)(cn=Alice "Demo"))',
                'getLdapFilterGroupObject' => '(&(objectClass=groupOfNames)(cn="Demo &amp; Guests"))',
            ]
        ));
        $container = $this->buildContainer(
            self::buildRequest('get', 'index.php', ['r' => 'configManager/index']),
            [ConfigDataInterface::class => $configData]
        );
        $crawler = new Crawler($container->get(ConfigManagerPresenter::class)->getLdap()->render());

        self::assertEqualsCanonicalizing(
            $userAttributes,
            $crawler->filterXPath('//select[@id="ldap_filter_user_attributes"]/option[@selected]')->extract(['value'])
        );
        self::assertEqualsCanonicalizing(
            $groupAttributes,
            $crawler->filterXPath('//select[@id="ldap_filter_group_attributes"]/option[@selected]')->extract(['value'])
        );
        self::assertSame(
            '(&(objectClass=inetOrgPerson)(cn=Alice "Demo"))',
            $crawler->filterXPath('//input[@id="ldap_filter_user_object"]')->attr('value')
        );
        self::assertSame(
            '(&(objectClass=groupOfNames)(cn="Demo &amp; Guests"))',
            $crawler->filterXPath('//input[@id="ldap_filter_group_object"]')->attr('value')
        );
        self::assertSame(
            'cn="Demo & Guests",dc=example',
            $crawler->filterXPath('//input[@id="ldap_binduser"]')->attr('value')
        );
        self::assertSame('ou=R&D,dc=example', $crawler->filterXPath('//input[@id="ldap_base"]')->attr('value'));
        self::assertSame('cn=R&D,dc=example', $crawler->filterXPath('//input[@id="ldap_group"]')->attr('value'));
    }

    #[Test]
    #[TestWith([['uid', 'custom "user" & <attribute>'], ['memberOf', 'custom "group" & <attribute>']])]
    #[TestWith([['uid', null, '', '  '], ['memberOf', null, '', '  ']])]
    public function ldapFormRendersSavedAttributeOptions(array $userAttributes, array $groupAttributes): void
    {
        $configData = $this->createConfiguredStub(ConfigDataInterface::class, array_merge(
            $this->getConfigData(),
            [
                'getLdapFilterUserAttributes' => $userAttributes,
                'getLdapFilterGroupAttributes' => $groupAttributes,
            ]
        ));
        $container = $this->buildContainer(
            self::buildRequest('get', 'index.php', ['r' => 'configManager/index']),
            [ConfigDataInterface::class => $configData]
        );
        $crawler = new Crawler($container->get(ConfigManagerPresenter::class)->getLdap()->render());

        foreach (['user' => $userAttributes, 'group' => $groupAttributes] as $kind => $attributes) {
            $options = "//select[@id='ldap_filter_{$kind}_attributes']/option";
            $selected = $crawler->filterXPath($options . '[@selected]');
            $expected = array_filter($attributes, static fn (?string $value): bool => trim($value ?? '') !== '');
            self::assertEqualsCanonicalizing($expected, $selected->extract(['value']));
            self::assertEqualsCanonicalizing($expected, $selected->each(static fn (Crawler $option): string => $option->text()));
            self::assertCount(0, $crawler->filterXPath($options . '[not(normalize-space(@value))]'));
        }
    }

    #[Test]
    public function disabledLdapFormAllowsUnselectedSetupOptions(): void
    {
        $configData = $this->createConfiguredStub(ConfigDataInterface::class, array_merge(
            $this->getConfigData(),
            [
                'isLdapEnabled' => false,
                'getLdapType' => 0,
                'getLdapDefaultGroup' => 0,
                'getLdapDefaultProfile' => 0,
            ]
        ));
        $container = $this->buildContainer(
            self::buildRequest('get', 'index.php', ['r' => 'configManager/index']),
            [ConfigDataInterface::class => $configData]
        );
        $crawler = new Crawler($container->get(ConfigManagerPresenter::class)->getLdap()->render());

        self::assertCount(0, $crawler->filterXPath('//input[@name="ldap_enabled"][@checked]'));
        foreach (['ldap_server_type', 'ldap_defaultgroup', 'ldap_defaultprofile'] as $name) {
            $selectPath = "//select[@name='$name']";
            $select = $crawler->filterXPath($selectPath);
            self::assertCount(1, $select);
            self::assertNull($select->attr('required'));
            self::assertSame('', $crawler->filterXPath($selectPath . '/option[1]')->attr('value'));
            self::assertCount(0, $crawler->filterXPath($selectPath . '/option[@selected][@value!=""]'));
        }
    }

    #[Test]
    #[RunInSeparateProcess]
    public function temporaryPasswordWarningIsRenderedInSpanish(): void
    {
        if (setlocale(LC_ALL, 'es_ES.UTF-8', 'es_ES.utf8') === false) {
            self::markTestSkipped('Spanish locale is not installed');
        }
        putenv('LANGUAGE=es_ES');
        bindtextdomain('messages', dirname(__DIR__, 6) . '/app/locales');
        bind_textdomain_codeset('messages', 'UTF-8');
        textdomain('messages');
        $container = $this->buildContainer(self::buildRequest('get', 'index.php', ['r' => 'configManager/index']));
        $html = $container->get(ConfigManagerPresenter::class)->getEncryption()->render();
        self::assertSame(
            'Copie ahora esta contraseña temporal. No se mostrará de nuevo.',
            (new Crawler($html))->filterXPath('//*[@id="frmTempMasterPass"]')->attr('data-key-hint')
        );
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[BodyChecker('outputCheckerIndex')]
    public function index()
    {
        $_SERVER['SERVER_SOFTWARE'] ??= 'synthetic';
        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('get', 'index.php', ['r' => 'configManager/index'])
        );

        IntegrationTestCase::runApp($container);
    }

    #[Test]
    public function mandatoryTotpSwitchIsDisabledForNonAdminHttpOrMissingEnrollment(): void
    {
        // Non-admin over HTTPS sees disabled switch without hidden totp_policy_present
        $nonAdminContainer = $this->buildContainer(
            self::buildRequest('get', 'index.php', ['r' => 'configManager/index'], [], [], ['HTTPS' => 'on'])
        );
        $nonAdminHtml = $nonAdminContainer->get(ConfigManagerPresenter::class)->getGeneral()->render();
        $nonAdminCrawler = new Crawler($nonAdminHtml);
        $nonAdminSwitch = $nonAdminCrawler->filterXPath('//input[@id="totp_mandatory_enabled"]');
        self::assertCount(1, $nonAdminSwitch);
        self::assertNotNull($nonAdminSwitch->attr('disabled'));
        self::assertCount(0, $nonAdminCrawler->filterXPath('//input[@name="totp_policy_present"]'));

        // Admin over HTTP sees disabled switch without hidden totp_policy_present
        $adminContext = self::createStub(\SP\Domain\Core\Context\SessionContext::class);
        $adminContext->method('isLoggedIn')->willReturn(true);
        $adminContext->method('getAuthCompleted')->willReturn(true);
        $adminContext->method('getUserData')->willReturn($this->getUserDataDto()->mutate(['id' => 1, 'isAdminApp' => true]));
        $adminContext->method('getUserProfile')->willReturn($this->getUserProfile());

        $httpAdminContainer = $this->buildContainer(
            self::buildRequest('get', 'index.php', ['r' => 'configManager/index']),
            [\SP\Domain\Core\Context\Context::class => $adminContext]
        );
        $httpAdminHtml = $httpAdminContainer->get(ConfigManagerPresenter::class)->getGeneral()->render();
        $httpAdminCrawler = new Crawler($httpAdminHtml);
        $httpAdminSwitch = $httpAdminCrawler->filterXPath('//input[@id="totp_mandatory_enabled"]');
        self::assertCount(1, $httpAdminSwitch);
        self::assertNotNull($httpAdminSwitch->attr('disabled'));
        self::assertCount(0, $httpAdminCrawler->filterXPath('//input[@name="totp_policy_present"]'));

        // An unenrolled administrator sees setup guidance and submits no policy field.
        $httpsAdminContainer = $this->buildContainer(
            self::buildRequest('get', 'index.php', ['r' => 'configManager/index'], [], [], ['HTTPS' => 'on']),
            [\SP\Domain\Core\Context\Context::class => $adminContext]
        );
        $httpsAdminHtml = $httpsAdminContainer->get(ConfigManagerPresenter::class)->getGeneral()->render();
        $httpsAdminCrawler = new Crawler($httpsAdminHtml);
        $httpsAdminSwitch = $httpsAdminCrawler->filterXPath('//input[@id="totp_mandatory_enabled"]');
        self::assertCount(1, $httpsAdminSwitch);
        self::assertNotNull($httpsAdminSwitch->attr('disabled'));
        self::assertCount(0, $httpsAdminCrawler->filterXPath('//input[@name="totp_policy_present"]'));
        self::assertStringContainsString('Set up your own authenticator', $httpsAdminHtml);
    }

    #[Test]
    #[TestWith(['active', true])]
    #[TestWith(['reset-pending', false])]
    #[TestWith(['unreadable', false])]
    public function mandatoryTotpSwitchRequiresUsableEnrollment(string $state, bool $enabled): void
    {
        $adminContext = self::createStub(\SP\Domain\Core\Context\SessionContext::class);
        $adminContext->method('getUserData')->willReturn($this->getUserDataDto()->mutate(['id' => 1, 'isAdminApp' => true]));
        $adminContext->method('getUserProfile')->willReturn($this->getUserProfile());
        $recovery = self::createStub(TotpRecoveryService::class);
        $recovery->method('hasEnrollment')->willReturn(true);
        $recovery->method('resetMarker')->willReturn($state === 'reset-pending' ? 'marker' : null);
        $activeEnrollment = $recovery->method('hasActiveEnrollment');
        if ($state === 'unreadable') {
            $activeEnrollment->willThrowException(SPException::error('Synthetic unreadable enrollment'));
        } else {
            $activeEnrollment->willReturn(true);
        }
        $container = $this->buildContainer(
            self::buildRequest('get', 'index.php', ['r' => 'configManager/index'], [], [], ['HTTPS' => 'on']),
            [
                \SP\Domain\Core\Context\Context::class => $adminContext,
                TotpRecoveryService::class => $recovery,
            ],
        );
        $crawler = new Crawler($container->get(ConfigManagerPresenter::class)->getGeneral()->render());

        $switch = $crawler->filterXPath('//input[@id="totp_mandatory_enabled"]');
        self::assertSame($enabled, $switch->attr('disabled') === null);
        $labelId = $switch->attr('aria-labelledby');
        $descriptionId = $switch->attr('aria-describedby');
        self::assertNotEmpty($labelId);
        self::assertNotEmpty($descriptionId);
        self::assertSame('Require two-factor authentication for all users', $crawler->filterXPath("//*[@id='$labelId']")->text());
        self::assertNotEmpty($crawler->filterXPath("//*[@id='$descriptionId']")->text());
        self::assertCount($enabled ? 1 : 0, $crawler->filterXPath('//input[@name="totp_policy_present"]'));
    }

    protected function getUserProfile(): ProfileData
    {
        return new ProfileData(
            [
                'configGeneral' => true,
                'configEncryption' => true,
                'configBackup' => true,
                'configImport' => true,
                'mgmPublicLinks' => true
            ]
        );
    }

    /**
     * @param string $output
     * @return void
     */
    private function outputCheckerIndex(string $output): void
    {
        $crawler = new Crawler($output);

        $tabs = $crawler->filterXPath('//div[@data-tab-set]/div[@role="tabpanel"]');

        self::assertCount(9, $tabs);

        $forms = $tabs->filterXPath('.//form')->extract(['id']);

        self::assertCount(8, $forms);

        foreach (['frmConfig', 'frmAccounts', 'frmWiki', 'frmLdap', 'frmMail', 'frmTempMasterPass', 'frmExport', 'fileUploadForm'] as $formId) {
            self::assertContains($formId, $forms);
        }
        self::assertNotContains('frmCrypt', $forms);
        self::assertStringNotContainsString('configEncryption/save"', $output);
        self::assertStringContainsString('sp:crypt:update-master-password', $output);
    }
}
