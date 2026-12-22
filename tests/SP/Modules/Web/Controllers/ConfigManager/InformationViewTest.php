<?php
declare(strict_types=1);
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

namespace SP\Tests\Modules\Web\Controllers\ConfigManager;

use DOMDocument;
use DOMXPath;
use Latte\Engine;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use SP\Domain\Install\Services\Installer;
use SP\Domain\Config\Ports\ConfigDataInterface;
use SP\Domain\Core\Bootstrap\UriContextInterface;
use SP\Domain\Core\UI\ThemeInterface;
use SP\Modules\Web\Html\Assets\FontIcon;
use SP\Modules\Web\Html\ConfigKit;
use SP\Modules\Web\Mvc\View\LatteExtension;
use SP\Modules\Web\Mvc\View\LatteView;
use SP\Modules\Web\UI\ThemeIcons;

#[Group('unitary')]
final class InformationViewTest extends TestCase
{
    public function testInformationOmitsRetiredPluginsSection(): void
    {
        self::assertStringNotContainsString('Enabled plugins', $this->render());
    }

    public function testInformationRejectsLegacyDiagnosticsAndDownloads(): void
    {
        $html = $this->render();
        $document = new DOMDocument();
        $document->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($document);

        self::assertStringContainsString(Installer::VERSION_TEXT, $html);
        self::assertStringContainsString('en_US.UTF-8', $html);
        foreach ([
            'fixture-config-version', 'fixture-app-version', 'fixture-schema-version',
            '10.11.6-MariaDB', 'mysqlnd 8.3.12', 'fixture.invalid', 'Uptime: 42',
            PHP_VERSION, 'Fixture HTTP server', ' KB', '2 MB/s', 'sample_extension',
            'Unencrypted on the server', 'Fri, 04 Dec 2026 10:15:00 +0000', basename(LOG_FILE),
            'configGeneral/download', 'PHP script owner', 'OPcache', 'PHP extensions',
        ] as $value) {
            self::assertStringNotContainsString($value, $html);
        }
        self::assertSame(0.0, $xpath->evaluate('count(//details | //a)'));
        self::assertSame(1.0, $xpath->evaluate(
            'count(//button[contains(@class, "btn-back")][@aria-label="Back"]'
            . '[text()[normalize-space()="Back"]]/i[contains(@class, "material-icons")]'
            . '[@aria-hidden="true"][normalize-space()="arrow_back"])'
        ));

        self::assertSame(1.0, $xpath->evaluate('count(//button[contains(@class, "sp-help__trigger")][@type="button"])'));
        self::assertSame(1.0, $xpath->evaluate('count(//button[@aria-label="Help – Language"][@aria-controls="info-locale-help"][@aria-expanded="false"])'));
        self::assertSame(1.0, $xpath->evaluate('count(//div[@id="info-locale-help"][contains(@class, "sp-help__popover")])'));
    }

    private function render(array $overrides = []): string
    {
        $values = $overrides + [
            'ui' => new ConfigKit(),
            'dbInfo' => [
                'SERVER_VERSION' => '10.11.6-MariaDB',
                'CLIENT_VERSION' => 'mysqlnd 8.3.12',
                'SERVER_INFO' => 'Uptime: 42 <raw>',
                'CONNECTION_STATUS' => 'fixture.invalid via TCP/IP',
            ],
            'dbName' => 'fixture_db@fixture.invalid',
            'configBackupDate' => 'Fri, 04 Dec 2026 10:15:00 +0000',
            'locale' => 'en_US.UTF-8',
            'securedSession' => false,
            'missingExtensions' => ['sample_extension'],
            'downloadRate' => 2,
            'downloadLog' => true,
            'isDemo' => false,
        ];
        $configData = $this->createStub(ConfigDataInterface::class);
        $configData->method('getConfigVersion')->willReturn('fixture-config-version');
        $configData->method('getAppVersion')->willReturn('fixture-app-version');
        $configData->method('getDatabaseVersion')->willReturn('fixture-schema-version');
        $icons = new ThemeIcons();
        $icons->addIcon('back', new FontIcon('arrow_back', 'icon'));
        $icons->addIcon('download', new FontIcon('file_download', 'icon'));
        $context = $this->createStub(UriContextInterface::class);
        $context->method('getWebUri')->willReturn('https://fixture.invalid/syspass/');
        $context->method('getSubUri')->willReturn('index.php');
        $theme = $this->createStub(ThemeInterface::class);
        $theme->method('getViewsPath')->willReturn(dirname(__DIR__, 6) . '/app/modules/web/themes/material-blue/views');
        $template = new LatteView(
            $theme,
            $icons,
            $context,
            $configData,
            'configManager',
            (new Engine())->addExtension(new LatteExtension('info-test')),
        );
        $template->addTemplate('info');
        foreach ($values as $key => $value) {
            $template->assign($key, $value);
        }
        $serverSoftware = $_SERVER['SERVER_SOFTWARE'] ?? null;
        $_SERVER['SERVER_SOFTWARE'] = 'Fixture HTTP server';
        try {
            return $template->render();
        } finally {
            if ($serverSoftware === null) {
                unset($_SERVER['SERVER_SOFTWARE']);
            } else {
                $_SERVER['SERVER_SOFTWARE'] = $serverSoftware;
            }
        }
    }
}
