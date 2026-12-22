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
use SP\Domain\Core\Acl\AclActionsInterface;
use SP\Domain\Core\Acl\AclInterface;
use SP\Domain\Core\Exceptions\SPException;
use SP\Domain\Totp\Ports\TotpRecoveryService;
use SP\Domain\User\Models\ProfileData;
use SP\Modules\Web\Html\ConfigKit;
use SP\Modules\Web\Mvc\View\TemplateInterface;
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
    private bool $demo = false;

    protected function getConfigData(): array
    {
        return array_merge(parent::getConfigData(), ['isDemoEnabled' => $this->demo]);
    }

    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function informationOnlyShowsPublicVersionAndLanguage(bool $demo): void
    {
        $this->demo = $demo;
        ob_start();
        try {
            $this->index();
        } finally {
            $view = new Crawler((string)ob_get_clean());
        }
        $info = $view->filterXPath('//section[@class="sp-config-info"]');
        self::assertCount(1, $info);
        self::assertSame(['sysPass version', 'Language'], $info->filterXPath('.//dt')->each(
            static fn (Crawler $term): string => $term->text()
        ));
        self::assertCount(0, $info->filterXPath('.//a | .//details'));
    }

    #[Test]
    public function configurationTabsReceiveTheSameConfigKit(): void
    {
        $template = $this->createStub(TemplateInterface::class);
        $tab = '';
        $kits = [];
        $template->method('addTemplate')->willReturnCallback(
            static function (string $name) use (&$tab): void {
                $tab = $name;
            }
        );
        $template->method('assign')->willReturnCallback(
            static function (string $name, mixed $value) use (&$tab, &$kits): void {
                if ($name === 'ui') {
                    $kits[$tab] = $value;
                }
            }
        );
        $container = $this->buildContainer(
            self::buildRequest('get', 'index.php', ['r' => 'configManager/index']),
            [TemplateInterface::class => $template]
        );
        $presenter = $container->get(ConfigManagerPresenter::class);
        $tabs = ['general', 'accounts', 'ldap', 'mail', 'encryption', 'backup', 'import'];
        foreach ($tabs as $name) {
            $presenter->{'get' . ucfirst($name)}();
        }

        self::assertSame($tabs, array_keys($kits));
        self::assertInstanceOf(ConfigKit::class, $kits['general']);
        foreach ($kits as $kit) {
            self::assertSame($kits['general'], $kit);
        }
    }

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
        $crawler = new Crawler((string)$container->get(ConfigManagerPresenter::class)->getLdap()->render());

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
        $crawler = new Crawler((string)$container->get(ConfigManagerPresenter::class)->getLdap()->render());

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
        $crawler = new Crawler((string)$container->get(ConfigManagerPresenter::class)->getLdap()->render());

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
        $html = (string)$container->get(ConfigManagerPresenter::class)->getEncryption()->render();
        $crawler = new Crawler($html);
        self::assertSame(
            'Copie ahora esta contraseña temporal. No se mostrará de nuevo.',
            $crawler->filterXPath('//*[@id="frmTempMasterPass"]')->attr('data-key-hint')
        );
        self::assertStringContainsString('Generar clave temporal', $crawler->filterXPath('//button[@form="frmTempMasterPass"]')->text());
        self::assertSame('50', $crawler->filterXPath('//dt[.="Límite de intentos"]/following-sibling::dd[1]')->text());
        self::assertCount(1, $crawler->filterXPath('//dt[.="Intentos fallidos"]'));
    }

    #[Test]
    #[BodyChecker('checkMailTabRefresh')]
    public function refreshAfterSavingMailKeepsTheSelectedPanel(): void
    {
        $acl = self::createStub(AclInterface::class);
        $acl->method('checkUserAccess')->willReturn(true);
        $acl->method('getRouteFor')->willReturnCallback(
            static fn(int $id): string => $id === AclActionsInterface::CONFIG ? 'configManager/index' : (string)$id
        );
        $config = self::createConfiguredStub(ConfigDataInterface::class, array_merge($this->getConfigData(), [
            'getMailServer' => 'host" data-injected="1 & <mail>',
            'getMailPass' => 'synthetic-mail-marker',
            'getProxyPass' => 'synthetic-proxy-marker',
            'getWikiFilter' => ['a&b', 'prefix"<wiki>'],
        ]));
        self::runApp($this->buildContainer(
            self::buildRequest('get', 'index.php', ['r' => 'configManager/index', 'isAjax' => 1, 'tabIndex' => 3]),
            [AclInterface::class => $acl, ConfigDataInterface::class => $config]
        ));
    }

    private function checkMailTabRefresh(string $output): void
    {
        $view = new Crawler($output);
        self::assertStringNotContainsString('<html', $output);
        self::assertStringNotContainsString('synthetic-mail-marker', $output);
        self::assertStringNotContainsString('synthetic-proxy-marker', $output);
        self::assertCount(0, $view->filterXPath('//*[@data-injected]'));
        $panel = $view->filterXPath('//div[@data-tab-set]/div[@role="tabpanel"][not(@hidden)]');
        self::assertCount(1, $panel);
        self::assertSame('3', $panel->attr('data-tab-index'));
        self::assertSame('configManager/index', $panel->attr('data-tab-route'));
        $mail = $panel->filterXPath('.//form[@id="frmMail"][@data-onsubmit="config/save"]');
        self::assertSame('configMail/save', $mail->attr('data-action-route'));
        self::assertSame('host" data-injected="1 & <mail>', $mail->filterXPath('.//input[@id="mail_server"]')->attr('value'));
        self::assertCount(1, $mail->filterXPath('.//button[@data-onclick="config/mailCheck"][@data-action-route="configMail/check"]'));
        self::assertSame('[0-9]{1,5}', $mail->filterXPath('.//input[@id="mail_port"]')->attr('pattern'));
        self::assertSame('[0-9]{2,4}', $view->filterXPath('//input[@id="session_timeout"]')->attr('pattern'));
        foreach (['proxy_pass', 'mail_pass'] as $name) {
            self::assertSame('***', $view->filterXPath("//input[@id='$name']")->attr('value'));
        }
        self::assertSame('a&b,prefix"<wiki>', $view->filterXPath('//form[@data-action-route="configWiki/save"]//input[@id="wikifilter"]')->attr('value'));
        self::assertCount(1, $view->filterXPath('//form[@data-action-route="configGeneral/save"][@data-appearance-save="site_theme_mode"]'));
        self::assertCount(1, $view->filterXPath('//section[@aria-labelledby="config-info-title"]//button[@aria-label="Back"]'));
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
        $nonAdminHtml = (string)$nonAdminContainer->get(ConfigManagerPresenter::class)->getGeneral()->render();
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
        $httpAdminHtml = (string)$httpAdminContainer->get(ConfigManagerPresenter::class)->getGeneral()->render();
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
        $httpsAdminHtml = (string)$httpsAdminContainer->get(ConfigManagerPresenter::class)->getGeneral()->render();
        $httpsAdminCrawler = new Crawler($httpsAdminHtml);
        $httpsAdminSwitch = $httpsAdminCrawler->filterXPath('//input[@id="totp_mandatory_enabled"]');
        self::assertCount(1, $httpsAdminSwitch);
        self::assertNotNull($httpsAdminSwitch->attr('disabled'));
        self::assertCount(0, $httpsAdminCrawler->filterXPath('//input[@name="totp_policy_present"]'));
        self::assertStringContainsString('Set up your own authenticator', $httpsAdminHtml);
    }

    #[Test]
    public function accountsTabMergesWikiAndRespectsIndependentAccessRights(): void
    {
        $container = $this->buildContainer(
            self::buildRequest('get', 'index.php', ['r' => 'configManager/index'])
        );
        $presenter = $container->get(ConfigManagerPresenter::class);

        $both = new Crawler((string)$presenter->getAccounts(true, true)->render());
        self::assertCount(1, $both->filterXPath('//form[@id="frmAccounts"]'));
        self::assertCount(1, $both->filterXPath('//form[@id="frmWiki"]'));
        self::assertCount(1, $both->filterXPath('//button[@type="submit"][@form="frmAccounts"]'));
        self::assertCount(1, $both->filterXPath('//button[@type="submit"][@form="frmWiki"]'));

        $accountsOnly = new Crawler((string)$presenter->getAccounts(true, false)->render());
        self::assertCount(1, $accountsOnly->filterXPath('//form[@id="frmAccounts"]'));
        self::assertCount(0, $accountsOnly->filterXPath('//form[@id="frmWiki"]'));

        $wikiOnly = new Crawler((string)$presenter->getAccounts(false, true)->render());
        self::assertCount(0, $wikiOnly->filterXPath('//form[@id="frmAccounts"]'));
        self::assertCount(1, $wikiOnly->filterXPath('//form[@id="frmWiki"]'));

        $wikiAclOnly = self::createStub(\SP\Domain\Core\Acl\AclInterface::class);
        $wikiAclOnly->method('checkUserAccess')->willReturnCallback(
            static fn (int $actionId): bool => $actionId === \SP\Domain\Core\Acl\AclActionsInterface::CONFIG_WIKI
        );
        $wikiAclOnly->method('getRouteFor')->willReturnCallback(static fn (int $actionId): string => (string)$actionId);

        $wikiIndexContainer = $this->buildContainer(
            self::buildRequest('get', 'index.php', ['r' => 'configManager/index']),
            [\SP\Domain\Core\Acl\AclInterface::class => $wikiAclOnly]
        );
        ob_start();
        try {
            IntegrationTestCase::runApp($wikiIndexContainer);
            $wikiIndexHtml = ob_get_contents();
        } finally {
            ob_end_clean();
        }
        $wikiIndexCrawler = new Crawler($wikiIndexHtml);
        self::assertCount(1, $wikiIndexCrawler->filterXPath('//div[@data-tab-set]/div[@role="tabpanel"]'));
        self::assertSame(['frmWiki'], $wikiIndexCrawler->filterXPath('//div[@role="tabpanel"]//form')->extract(['id']));
    }

    #[Test]
    public function encryptionTabDisplaysExplicitTemporaryPasswordStates(): void
    {
        $renderEncryption = function (int $createdAt, int $validUntil, ?int $attempts): Crawler {
            $configService = self::createStub(\SP\Domain\Config\Ports\ConfigService::class);
            $configService->method('getByParam')->willReturnCallback(
                static fn (string $param, mixed $default = null): string => match ($param) {
                    'lastupdatempass' => '1700000000',
                    \SP\Domain\Crypt\Ports\TemporaryMasterPassService::PARAM_TIME => (string)$createdAt,
                    \SP\Domain\Crypt\Ports\TemporaryMasterPassService::PARAM_MAX_TIME => (string)$validUntil,
                    \SP\Domain\Crypt\Ports\TemporaryMasterPassService::PARAM_ATTEMPTS => (string)($attempts ?? $default),
                    default => (string)$default,
                }
            );

            $container = $this->buildContainer(
                self::buildRequest('get', 'index.php', ['r' => 'configManager/index']),
                [\SP\Domain\Config\Ports\ConfigService::class => $configService]
            );

            return new Crawler((string)$container->get(ConfigManagerPresenter::class)->getEncryption()->render());
        };

        $uncreated = $renderEncryption(0, 0, 0);
        self::assertStringNotContainsString('1970', $uncreated->text());
        self::assertCount(0, $uncreated->filterXPath('//*[contains(@class,"sp-status-badge")]'));
        self::assertGreaterThanOrEqual(
            1,
            $uncreated->filterXPath('//span[contains(@class,"sp-cfg-status--muted")][contains(.,"Not generated")]')->count()
        );
        self::assertSame(
            1,
            substr_count($uncreated->html(), 'sp:crypt:update-master-password'),
            'CLI command should appear once without duplicate prose/notice presentation'
        );
        self::assertCount(0, $uncreated->filterXPath('//*[@id="encryption-master"]//*[contains(@class,"sp-cfg-notice")]'));
        self::assertCount(0, $uncreated->filterXPath('//*[@id="encryption-temporary"]//*[contains(@class,"sp-cfg-notice--info")]'));

        $emailSwitch = $uncreated->filterXPath('//input[@id="temporary_masterpass_email"]');
        self::assertNotNull($emailSwitch->attr('disabled'));
        $emailDescIds = preg_split('/\s+/', trim((string)$emailSwitch->attr('aria-describedby')));
        $emailContextText = implode(
            ' ',
            array_map(
                static fn (string $id): string => $uncreated->filterXPath("//*[@id='$id']")->text(),
                array_filter($emailDescIds)
            )
        );
        self::assertStringContainsString('Mail settings', $emailContextText);
        self::assertNotNull($uncreated->filterXPath('//select[@id="temporary_masterpass_group"]')->attr('disabled'));
        self::assertNull($uncreated->filterXPath('//button[@form="frmTempMasterPass"]')->attr('disabled'));

        $counter = '//dt[normalize-space(.)="Failed attempts"]/following-sibling::dd[1]';
        $missing = $renderEncryption(time() - 60, time() + 3600, null);
        self::assertStringContainsString('Cannot verify status without the failed attempt count', $missing->text());
        self::assertStringNotContainsString('Active', $missing->text());
        self::assertSame('Unavailable', $missing->filterXPath($counter)->text());
        $limit = '//dt[normalize-space(.)="Attempt limit"]/following-sibling::dd[1]';
        self::assertSame('50', $missing->filterXPath($limit)->text());
        self::assertSame('0', $uncreated->filterXPath($counter)->text());
        $absent = $renderEncryption(0, 0, null);
        self::assertSame(2, substr_count($absent->text(), 'Not generated'));
        self::assertSame('Unavailable', $absent->filterXPath($counter)->text());
        foreach ([$renderEncryption(0, time() + 3600, 0), $renderEncryption(time() - 60, 0, 3)] as $partial) {
            self::assertStringContainsString('Cannot verify status without both dates', $partial->text());
            self::assertStringNotContainsString('Active', $partial->text());
        }
        $unused = $renderEncryption(time() - 60, time() + 3600, 0);
        self::assertSame('0', $unused->filterXPath($counter)->text());
        self::assertStringContainsString('Active', $unused->text());
        self::assertStringContainsString('Expired', $renderEncryption(time() - 60, time(), null)->text());

        $active = $renderEncryption(time() - 60, time() + 3600, 1);
        self::assertSame('1', $active->filterXPath($counter)->text());
        self::assertCount(
            1,
            $active->filterXPath('//span[contains(@class,"sp-cfg-status--success")][contains(.,"Active")]')
        );

        $expired = $renderEncryption(time() - 7200, time() - 3600, 0);
        self::assertCount(
            1,
            $expired->filterXPath('//span[contains(@class,"sp-cfg-status--error")][contains(.,"Expired")]')
        );

        $exhausted = $renderEncryption(
            time() - 60,
            time() + 3600,
            \SP\Domain\Crypt\Ports\TemporaryMasterPassService::MAX_ATTEMPTS
        );
        self::assertSame('50', $exhausted->filterXPath($counter)->text());
        self::assertSame('50', $exhausted->filterXPath($limit)->text());
        self::assertCount(
            1,
            $exhausted->filterXPath(
                '//span[contains(@class,"sp-cfg-status--error")][contains(.,"Expired (maximum attempts reached)")]'
            )
        );
    }

    #[Test]
    public function backupTabAllowsCreationAndOnlyOffersXmlDownload(): void
    {
        $missingFactory = self::createStub(\SP\Domain\File\Ports\FileHandlerFactoryInterface::class);
        $missingFactory->method('create')->willThrowException(
            new \SP\Domain\Core\Exceptions\FileException('Not found')
        );

        $emptyContainer = $this->buildContainer(
            self::buildRequest('get', 'index.php', ['r' => 'configManager/index']),
            [\SP\Domain\File\Ports\FileHandlerFactoryInterface::class => $missingFactory]
        );
        $emptyCrawler = new Crawler((string)$emptyContainer->get(ConfigManagerPresenter::class)->getBackup()->render());
        self::assertCount(0, $emptyCrawler->filterXPath('//*[contains(@class,"sp-status-badge")]'));
        self::assertStringContainsString("There aren't any backups available", $emptyCrawler->text());
        self::assertStringContainsString('No export file found', $emptyCrawler->text());
        self::assertCount(0, $emptyCrawler->filterXPath('//a[contains(@class,"download")]'));
        self::assertCount(1, $emptyCrawler->filterXPath('//input[@id="export-password"][contains(@class,"passwordfield__input")]'));
        self::assertCount(1, $emptyCrawler->filterXPath('//input[@id="export-password_repeat"][@type="password"]'));
        $exportGuidance = $emptyCrawler->filterXPath('//*[@id="export-password-guidance"]')->text();
        self::assertStringContainsString('Account passwords are always exported encrypted.', $exportGuidance);
        self::assertStringContainsString(
            'An optional export password also encrypts the account, category, client and tag records.',
            $exportGuidance
        );
        self::assertStringContainsString('Export metadata remains readable.', $exportGuidance);
        foreach (['export-password', 'export-password_repeat'] as $fieldId) {
            self::assertSame(
                'export-password-guidance',
                $emptyCrawler->filterXPath('//input[@id="' . $fieldId . '"]')->attr('aria-describedby')
            );
        }

        $existingFile = self::createStub(\SP\Domain\File\Ports\FileHandlerInterface::class);
        $existingFile->method('getFileTime')->willReturn(1700000000);
        $existingFactory = self::createStub(\SP\Domain\File\Ports\FileHandlerFactoryInterface::class);
        $existingFactory->method('create')->willReturn($existingFile);

        $adminContext = self::createStub(\SP\Domain\Core\Context\SessionContext::class);
        $adminContext->method('isLoggedIn')->willReturn(true);
        $adminContext->method('getAuthCompleted')->willReturn(true);
        $adminContext->method('getUserData')->willReturn(
            $this->getUserDataDto()->mutate(['id' => 1, 'isAdminApp' => true])
        );
        $adminContext->method('getUserProfile')->willReturn($this->getUserProfile());

        $presentContainer = $this->buildContainer(
            self::buildRequest('get', 'index.php', ['r' => 'configManager/index']),
            [
                \SP\Domain\File\Ports\FileHandlerFactoryInterface::class => $existingFactory,
                \SP\Domain\Core\Context\Context::class => $adminContext,
            ]
        );
        ob_start();
        try {
            IntegrationTestCase::runApp($presentContainer);
            $presentHtml = ob_get_contents();
        } finally {
            ob_end_clean();
        }
        $presentCrawler = new Crawler($presentHtml);
        self::assertCount(0, $presentCrawler->filterXPath('//div[@id="config-backup"]//*[contains(@class,"sp-status-badge")]'));
        self::assertFalse(str_contains(rawurldecode($presentHtml), 'configBackup/downloadBackup'));
        self::assertFalse(str_contains($presentHtml, 'save and download'));
        self::assertTrue(str_contains($presentHtml, 'configBackup/fileBackup'));
        self::assertTrue(str_contains(rawurldecode($presentHtml), 'configBackup/downloadExport'));
        self::assertCount(1, $presentCrawler->filterXPath('//div[@id="config-backup"]//a[contains(@class,"download")]'));
        self::assertCount(
            1,
            $presentCrawler->filterXPath('//div[@id="config-backup"]//a[contains(@class,"download")]//i[normalize-space()="file_download"]')
        );
        self::assertCount(
            1,
            $presentCrawler->filterXPath('//div[@id="config-backup"]//input[@id="export-password"][contains(@class,"passwordfield__input")]')
        );
        self::assertCount(
            1,
            $presentCrawler->filterXPath('//div[@id="config-backup"]//input[@id="export-password_repeat"][@type="password"]')
        );
    }

    #[Test]
    public function singleWorkflowTabsShareActionRegionWithBackAndAlignSelectors(): void
    {
        $container = $this->buildContainer(
            self::buildRequest('get', 'index.php', ['r' => 'configManager/index'])
        );
        $presenter = $container->get(ConfigManagerPresenter::class);

        $general = new Crawler((string)$presenter->getGeneral()->render());
        self::assertCount(
            1,
            $general->filterXPath('//div[contains(@class,"sp-cfg-actions")][.//button[@form="frmConfig"] and .//button[contains(@class,"btn-back")]]')
        );
        self::assertCount(0, $general->filterXPath('//button[@form="frmConfig"]/i[contains(@class,"material-icons")]'));
        self::assertCount(0, $general->filterXPath('//select[contains(@class,"sp-selectize-bordered")]'));

        $mail = new Crawler((string)$presenter->getMail()->render());
        self::assertCount(
            1,
            $mail->filterXPath('//div[contains(@class,"sp-cfg-actions")][.//button[@form="frmMail"] and .//button[@data-onclick="config/mailCheck"] and .//button[contains(@class,"btn-back")]]')
        );
        self::assertCount(0, $mail->filterXPath('//button[@form="frmMail"]/i[contains(@class,"material-icons")]'));
        self::assertCount(0, $mail->filterXPath('//button[@data-onclick="config/mailCheck"]/i[contains(@class,"material-icons")]'));

        $import = new Crawler((string)$presenter->getImport()->render());
        self::assertCount(0, $import->filterXPath('//select[contains(@class,"sp-selectize-bordered")]'));
        self::assertCount(1, $import->filterXPath('//div[@id="config-import"][contains(@class,"sp-cfg")]'));
        self::assertCount(
            1,
            $import->filterXPath('//section[contains(@class,"sp-cfg-section") and contains(@class,"sp-config-import")]')
        );
        self::assertCount(0, $import->filterXPath('//*[contains(@class,"sp-import-heading")]'));
        self::assertCount(0, $import->filterXPath('//*[contains(@class,"sp-settings-heading")]'));
        self::assertCount(0, $import->filterXPath('//*[@id="help_import_button"]'));
        self::assertCount(0, $import->filterXPath('//*[contains(@class,"help-box")]'));

        self::assertCount(1, $import->filterXPath('//div[contains(@class,"sp-cfg-section__header")]'));
        $heading = $import->filterXPath(
            '//div[contains(@class,"sp-cfg-section__header")]'
            . '/h2[@id="config-import-title"][contains(@class,"sp-cfg-section__title")]'
        );
        self::assertCount(1, $heading);
        self::assertSame('file_uploadImport accounts', trim($heading->text()));
        $headingIcon = $import->filterXPath(
            '//h2[@id="config-import-title"]'
            . '/i[contains(@class,"material-icons")][@aria-hidden="true"]'
        );
        self::assertCount(1, $headingIcon);
        self::assertSame('file_upload', trim($headingIcon->text()));

        $help = $import->filterXPath(
            '//div[contains(@class,"sp-cfg-section__header")]/div[contains(@class,"sp-help")]'
        );
        self::assertCount(1, $help);
        $trigger = $import->filterXPath(
            '//div[contains(@class,"sp-cfg-section__header")]/div[contains(@class,"sp-help")]'
            . '/button[@type="button"][contains(@class,"sp-help__trigger")]'
        );
        self::assertCount(1, $trigger);
        self::assertSame('false', $trigger->attr('aria-expanded'));
        self::assertSame('config-import-workflow-help-popover', $trigger->attr('aria-controls'));
        self::assertSame('Help – Import accounts', $trigger->attr('aria-label'));
        self::assertSame(
            'help_outline',
            trim(
                $import->filterXPath(
                    '//div[contains(@class,"sp-cfg-section__header")]/div[contains(@class,"sp-help")]'
                    . '/button/i[contains(@class,"material-icons")]'
                    . '[@aria-hidden="true"]'
                )->text()
            )
        );
        $helpBody = $import->filterXPath(
            '//div[contains(@class,"sp-cfg-section__header")]/div[contains(@class,"sp-help")]'
            . '/div[@id="config-import-workflow-help-popover"][contains(@class,"sp-help__popover")]'
        );
        self::assertCount(1, $helpBody);
        self::assertStringContainsString('XML or CSV files', $helpBody->text());
        self::assertStringContainsString(
            '"account_name";"client";"category";"url";"user";"password";"notes"',
            $helpBody->text()
        );
        self::assertCount(0, $import->filterXPath('//details[contains(@class,"sp-import-field-help")]'));
        self::assertCount(
            3,
            $import->filterXPath('//td[contains(@class,"descField")]//button[contains(@class,"sp-help__trigger")]')
        );
        foreach (['importPwd', 'importMasterPwd'] as $fieldId) {
            $hintId = $fieldId . '-hint';
            self::assertCount(1, $import->filterXPath('//p[@id="' . $hintId . '"][not(@hidden)]'));
            self::assertSame($hintId, $import->filterXPath('//input[@id="' . $fieldId . '"]')->attr('aria-describedby'));
        }
        self::assertStringContainsString(
            'Enter the export password if one was set when the sysPass XML file was exported.',
            $import->filterXPath('//*[@id="importPwd-hint"]')->text()
        );
        self::assertStringContainsString(
            'For sysPass XML, enter the source Master Password to decrypt the account passwords. '
                . 'Enter it even if it matches the destination Master Password.',
            $import->filterXPath('//*[@id="importMasterPwd-hint"]')->text()
        );

        self::assertCount(3, $import->filterXPath('//section[contains(@class,"sp-import-section")]'));
        self::assertCount(1, $import->filterXPath('//button[@id="drop-import-files"]'));
        self::assertCount(1, $import->filterXPath('//button[@id="start-import"]'));
        self::assertCount(1, $import->filterXPath('//button[@id="btnBack-import"]'));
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
        $crawler = new Crawler((string)$container->get(ConfigManagerPresenter::class)->getGeneral()->render());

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

        $tabLinks = $crawler->filterXPath('//div[@data-tab-set]/div[contains(@class,"mdl-tabs__tab-bar")]/a');
        $tabs = $crawler->filterXPath('//div[@data-tab-set]/div[@role="tabpanel"]');

        self::assertCount(8, $tabLinks);
        self::assertCount(8, $tabs);
        self::assertNotContains('Wiki', array_map('trim', $tabLinks->each(static fn (Crawler $n): string => $n->text())));

        $forms = $tabs->filterXPath('.//form')->extract(['id']);

        self::assertCount(8, $forms);

        foreach (['frmConfig', 'frmAccounts', 'frmWiki', 'frmLdap', 'frmMail', 'frmTempMasterPass', 'frmExport', 'fileUploadForm'] as $formId) {
            self::assertContains($formId, $forms);
        }
        self::assertNotContains('frmCrypt', $forms);
        self::assertStringNotContainsString('configEncryption/save"', $output);
        self::assertSame(1, substr_count($output, 'sp:crypt:update-master-password'));

        $ids = $crawler->filterXPath('//*[@id]')->extract(['id']);
        self::assertSame($ids, array_values(array_unique($ids)), 'Duplicate element IDs found in configManager/index');
    }
}
