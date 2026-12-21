<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace Controllers\ConfigManager;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use SP\Domain\Core\Acl\AclActionsInterface;
use SP\Domain\Core\Acl\AclInterface;
use SP\Tests\BodyChecker;
use SP\Tests\IntegrationTestCase;
use Symfony\Component\DomCrawler\Crawler;

#[Group('integration')]
final class ConfigurationTabsTest extends IntegrationTestCase
{
    private const SERVER = 'ldap.example" data-test="injected & <server>';

    protected function getConfigData(): array
    {
        return array_merge(parent::getConfigData(), [
            'getLdapServer' => self::SERVER,
            'getLdapBindPass' => 'synthetic-bind-marker',
        ]);
    }

    #[Test]
    #[BodyChecker('checkControls')]
    public function authorizedTabsPreserveFormAndActionBindings(): void
    {
        $_SERVER['SERVER_SOFTWARE'] ??= 'synthetic';
        self::runApp($this->buildContainer(self::buildRequest('get', 'index.php', ['r' => 'configManager/index'])));
    }

    private function checkControls(string $output): void
    {
        $page = new Crawler($output);
        self::assertCount(1, $page->filterXPath('//div[@id="config-accounts"]//form[@id="frmWiki"]'));
        foreach ([
            'accounts' => ['frmAccounts', 'config/save', 'configAccount/save'],
            'ldap' => ['frmLdap', 'config/save', 'configLdap/save'],
            'encryption' => ['frmTempMasterPass', 'config/save', 'configEncryption/saveTemp'],
            'backup' => ['frmExport', 'config/export', 'configBackup/xmlExport'],
        ] as $tab => [$form, $submit, $route]) {
            $root = $page->filterXPath("//div[@role='tabpanel']//div[@id='config-$tab']");
            self::assertCount(1, $root);
            self::assertCount(1, $root->filterXPath(".//button[@id='btnBack-$tab']"));
            self::assertCount(1, $root->filterXPath(
                ".//form[@id='$form'][@data-onsubmit='$submit'][@data-action-route='$route']//button[@type='submit']"
            ));
        }

        foreach (['check' => 'check', 'checkImport' => 'check', 'import' => 'import'] as $route => $action) {
            self::assertCount(1, $page->filterXPath(
                "//form[@id='frmLdap']//button[@data-onclick='ldap/$action']"
                . "[@data-action-route='configLdap/$route'][@data-src='#frmLdap']"
            ));
        }
        self::assertSame(self::SERVER, $page->filterXPath('//input[@id="ldap_server"]')->attr('value'));
        self::assertCount(0, $page->filterXPath('//*[@data-test="injected"]'));
        self::assertSame('***', $page->filterXPath('//input[@id="ldap_bindpass"]')->attr('value'));
        self::assertStringNotContainsString('synthetic-bind-marker', $output);
        self::assertCount(1, $page->filterXPath('//form[@id="frmTempMasterPass"][@data-key-title][@data-key-hint]'));
        self::assertCount(1, $page->filterXPath(
            '//div[@id="config-backup"]//button[@data-onclick="config/backup"][@data-action-route="configBackup/fileBackup"]'
        ));
        self::assertCount(1, $page->filterXPath(
            '//div[@role="tabpanel"]//div[@id="config-import"]//button[@id="drop-import-files"]'
            . '[@data-action-route="configImport/import"]//span[@data-import-picker-label][@data-browse][@data-replace]'
        ));
        self::assertCount(1, $page->filterXPath('//div[@id="config-import"]//button[@id="btnBack-import"]'));
    }

    #[Test]
    #[BodyChecker('checkDeniedTabs')]
    public function deniedTabsAreAbsentOnWikiOnlyAccess(): void
    {
        $acl = self::createStub(AclInterface::class);
        $acl->method('checkUserAccess')->willReturnCallback(
            static fn(int $action): bool => in_array($action, [AclActionsInterface::CONFIG, AclActionsInterface::CONFIG_WIKI], true)
        );
        $acl->method('getRouteFor')->willReturn('configManager/index');
        self::runApp($this->buildContainer(
            self::buildRequest('get', 'index.php', ['r' => 'configManager/index']),
            [AclInterface::class => $acl]
        ));
    }

    private function checkDeniedTabs(string $output): void
    {
        $page = new Crawler($output);
        self::assertSame(['frmWiki'], $page->filterXPath('//div[@role="tabpanel"]//form')->extract(['id']));
        foreach (['ldap', 'backup', 'encryption', 'import'] as $tab) {
            self::assertCount(0, $page->filterXPath("//*[@id='config-$tab']"));
        }
        self::assertStringNotContainsString('synthetic-bind-marker', $output);
    }
}
