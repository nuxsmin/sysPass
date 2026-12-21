<?php
declare(strict_types=1);
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

namespace SP\Tests\Modules\Web\Controllers\ConfigManager;

use DOMDocument;
use DOMXPath;
use Latte\Engine;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use SP\Domain\Common\Providers\Version;
use SP\Domain\Config\Ports\ConfigDataInterface;
use SP\Domain\Core\Bootstrap\UriContextInterface;
use SP\Domain\Core\UI\ThemeInterface;
use SP\Modules\Web\Html\Assets\FontIcon;
use SP\Modules\Web\Html\ConfigKit;
use SP\Modules\Web\Mvc\View\LatteExtension;
use SP\Modules\Web\Mvc\View\OutputHandler;
use SP\Modules\Web\Mvc\View\Template;
use SP\Modules\Web\Mvc\View\TemplateResolver;
use SP\Modules\Web\UI\ThemeIcons;

#[Group('unitary')]
final class InformationViewTest extends TestCase
{
    public function testInformationOmitsRetiredPluginsSection(): void
    {
        self::assertStringNotContainsString('Enabled plugins', $this->render());
    }

    public function testDiagnosticsAndDownloadsPreserveTheirDisplayConditions(): void
    {
        $html = $this->render();
        $document = new DOMDocument();
        $document->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($document);

        self::assertSame(2.0, $xpath->evaluate(
            'count(//details[(@id="info-db-statistics" or @id="info-extensions") and not(@open)]/summary)'
        ));
        self::assertStringContainsString('Uptime: 42 &lt;raw&gt;', $html);
        foreach ([
            Version::VERSION_TEXT, 'fixture-config-version', 'fixture-app-version', 'fixture-schema-version',
            '10.11.6-MariaDB', 'mysqlnd 8.3.12', 'fixture.invalid via TCP/IP', 'fixture_db@fixture.invalid',
            PHP_VERSION, 'Fixture HTTP server', ' KB', '2 MB/s', 'sample_extension', 'en_US.UTF-8',
            'Unencrypted on the server', 'Fri, 04 Dec 2026 10:15:00 +0000', basename(LOG_FILE),
        ] as $value) {
            self::assertStringContainsString($value, $html);
        }
        self::assertStringContainsString(implode(', ', get_loaded_extensions()), $html);

        $opcache = function_exists('opcache_get_status') ? opcache_get_status(false) : false;
        if (isset($opcache['opcache_statistics'])) {
            self::assertSame(1.0, $xpath->evaluate('count(//details[@id="info-opcache"][not(@open)])'));
            foreach (array_keys($opcache['opcache_statistics']) as $key) {
                self::assertStringContainsString('<code>' . $key . '</code>', $html);
            }
        }
        self::assertSame(2.0, $xpath->evaluate('count(//a[contains(@class, "download")][@target="_blank"])'));
        self::assertSame(2.0, $xpath->evaluate(
            'count(//a[contains(@class, "download")]/i[@class="material-icons"]'
            . '[@aria-hidden="true"][normalize-space()="file_download"])'
        ));
        $routes = [];
        foreach ($xpath->query('//a[contains(@class, "download")]/@href') as $href) {
            $url = parse_url($href->value);
            self::assertSame('https', $url['scheme']);
            self::assertSame('fixture.invalid', $url['host']);
            self::assertSame('/syspass/index.php', $url['path']);
            parse_str($url['query'], $query);
            $routes[] = $query['r'];
        }
        self::assertEqualsCanonicalizing(['configGeneral/downloadConfigBackup/json', 'configGeneral/downloadLog'], $routes);
        self::assertSame(1.0, $xpath->evaluate(
            'count(//button[contains(@class, "btn-back")][@aria-label="Back"]'
            . '[text()[normalize-space()="Back"]]/i[contains(@class, "material-icons")]'
            . '[@aria-hidden="true"][normalize-space()="arrow_back"])'
        ));

        $restricted = $this->render(['downloadLog' => false, 'isDemo' => true]);
        self::assertStringNotContainsString('fixture_db@fixture.invalid', $restricted);
        self::assertStringNotContainsString('Fixture HTTP server', $restricted);
        self::assertStringNotContainsString('configGeneral', $restricted);
        self::assertStringNotContainsString('<a ', $restricted);
        self::assertStringContainsString('>Encrypted on the server<', $this->render(['securedSession' => true]));

        self::assertSame(0.0, $xpath->evaluate('count(//details[contains(@class, "sp-info-help")])'));
        self::assertSame(2.0, $xpath->evaluate('count(//button[contains(@class, "sp-help__trigger")][@type="button"])'));
        self::assertSame(1.0, $xpath->evaluate('count(//button[@aria-label="Help – Language"][@aria-controls="info-locale-help"][@aria-expanded="false"])'));
        self::assertSame(1.0, $xpath->evaluate('count(//button[@aria-label="Help – Encrypted Session"][@aria-controls="info-session-help"][@aria-expanded="false"])'));
        self::assertSame(1.0, $xpath->evaluate('count(//div[@id="info-locale-help"][contains(@class, "sp-help__popover")])'));
        self::assertSame(1.0, $xpath->evaluate('count(//div[@id="info-session-help"][contains(@class, "sp-help__popover")])'));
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
        $template = new Template(
            new OutputHandler(),
            new TemplateResolver($theme),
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
