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

namespace SP\Tests\Modules\Web\Controllers\ConfigManager;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use SP\Domain\Config\Ports\ConfigDataInterface;
use SP\Modules\Web\Html\Assets\FontIcon;
use SP\Modules\Web\Html\ConfigKit;
use SP\Modules\Web\Mvc\View\TemplateInterface;
use SP\Modules\Web\UI\ThemeIcons;

#[Group('unitary')]
final class ConfigKitTest extends TestCase
{
    #[Test]
    public function configurationTemplatesHaveNoLegacyKitReferences(): void
    {
        $directory = dirname(__DIR__, 6) . '/app/modules/web/themes/material-blue/views/configManager';
        // Keep the repository-wide literal search from matching these test patterns.
        $legacyFile = 'config-kit' . '.inc';
        $legacyClass = 'Sp' . 'ConfigKit';

        self::assertFileDoesNotExist($directory . '/' . $legacyFile);
        $templates = glob($directory . '/*.inc');
        self::assertNotEmpty($templates);

        $references = [];
        foreach ($templates as $template) {
            $source = file_get_contents($template);
            self::assertIsString($source, $template);
            foreach ([$legacyFile, $legacyClass] as $legacyReference) {
                if (str_contains($source, $legacyReference)) {
                    $references[] = basename($template) . ' contains ' . $legacyReference;
                }
            }
        }

        self::assertSame([], $references);
    }

    #[Test]
    #[RunInSeparateProcess]
    public function labelDoesNotDoubleTranslateAlreadyTranslatedStrings(): void
    {
        if (setlocale(LC_ALL, 'es_ES.UTF-8', 'es_ES.utf8') === false) {
            self::markTestSkipped('Spanish locale is not installed');
        }
        putenv('LANGUAGE=es_ES');
        bindtextdomain('messages', dirname(__DIR__, 6) . '/app/locales');
        bind_textdomain_codeset('messages', 'UTF-8');
        textdomain('messages');

        $ui = new ConfigKit();

        // "Server" is an English msgid ("Servidor" in es_ES); if passed as an already-translated value
        // for a different source key, label() must not re-run gettext on it.
        self::assertSame('Server', $ui->label('Server', 'Legacy'));
    }

    #[Test]
    #[RunInSeparateProcess]
    public function accountsTemplateFallsBackToLegacyCardsLabelWhenSentenceKeyIsUntranslated(): void
    {
        if (setlocale(LC_ALL, 'fr_FR.UTF-8', 'fr_FR.utf8') === false) {
            self::markTestSkipped('French locale is not installed');
        }
        putenv('LANGUAGE=fr_FR');
        bindtextdomain('messages', dirname(__DIR__, 6) . '/app/locales');
        bind_textdomain_codeset('messages', 'UTF-8');
        textdomain('messages');

        $html = $this->renderAccounts();

        self::assertStringContainsString('Résultats sous forme de cartes', $html);
    }

    private function renderAccounts(): string
    {
        $values = [
            'showAccounts' => true,
            'showWiki' => false,
            'gdIsAvailable' => true,
            'mimeTypes' => [],
        ];
        $_getvar = static fn(string $name): mixed => $values[$name] ?? null;
        $configData = $this->createStub(ConfigDataInterface::class);
        $configData->method('getAccountCount')->willReturn(10);
        $configData->method('getAccountExpireTime')->willReturn(0);
        $configData->method('getPublinksMaxTime')->willReturn(600);
        $configData->method('getPublinksMaxViews')->willReturn(3);
        $configData->method('getFilesAllowedSize')->willReturn(1024);
        $icons = new ThemeIcons();
        $icons->addIcon('back', new FontIcon('arrow_back', 'icon'));
        $view = $this->createStub(TemplateInterface::class);

        $render = function () use ($_getvar, $configData, $icons, $view): string {
            $thisRef = $view;
            unset($thisRef);
            ob_start();
            try {
                include dirname(__DIR__, 6) . '/app/modules/web/themes/material-blue/views/configManager/accounts.inc';

                return ob_get_contents();
            } finally {
                ob_end_clean();
            }
        };

        return $render->bindTo($view, TemplateInterface::class)();
    }

    #[Test]
    public function configKitRendersLightweightStatusAlignedSelectorsAndContextualToggleNotes(): void
    {
        $ui = new ConfigKit();

        $statusHtml = $ui->status('Active', 'success');
        self::assertStringContainsString('sp-cfg-status sp-cfg-status--success', $statusHtml);
        self::assertStringNotContainsString('sp-status-badge', $statusHtml);
        self::assertStringContainsString('check_circle', $statusHtml);
        self::assertStringContainsString('Active', $statusHtml);

        $btnHtml = $ui->button(['label' => 'Save settings', 'variant' => 'primary']);
        self::assertStringNotContainsString('material-icons', $btnHtml);
        self::assertStringContainsString('sp-btn-primary', $btnHtml);

        ob_start();
        $ui->select([
            'id' => 'sel-test',
            'label' => 'Test selector',
            'options' => ['a' => 'Alpha'],
            'selected' => ['a'],
        ]);
        $selectHtml = (string)ob_get_clean();
        self::assertStringContainsString('class="select-box"', $selectHtml);
        self::assertStringNotContainsString('sp-selectize-bordered', $selectHtml);

        ob_start();
        $ui->toggle([
            'id' => 'tog-test',
            'label' => 'Send email',
            'description' => 'Primary description.',
            'note' => 'Email delivery is unavailable.',
            'disabled' => true,
        ]);
        $toggleHtml = (string)ob_get_clean();
        self::assertStringContainsString('aria-describedby="tog-test-desc tog-test-note"', $toggleHtml);
        self::assertStringContainsString('id="tog-test-note"', $toggleHtml);
        self::assertStringContainsString('Email delivery is unavailable.', $toggleHtml);
    }

    #[Test]
    public function sectionStartSupportsCustomHeadingTagAndAdjacentHelp(): void
    {
        $ui = new ConfigKit();

        ob_start();
        $ui->sectionStart('default-section', 'Default section', null, 'settings');
        $ui->sectionEnd();
        $defaultHtml = (string)ob_get_clean();

        self::assertStringContainsString('<h3 id="default-section-title" class="sp-cfg-section__title">', $defaultHtml);
        self::assertStringNotContainsString('sp-cfg-section__header', $defaultHtml);

        ob_start();
        $ui->sectionStart(
            'config-import-workflow',
            'Import accounts',
            null,
            'file_upload',
            [
                'tag' => 'h2',
                'titleId' => 'config-import-title',
                'sectionClass' => 'sp-config-import',
                'help' => [
                    'First help paragraph.',
                    ['items' => ['"a";"b"']],
                ],
            ]
        );
        $ui->sectionEnd();
        $customHtml = (string)ob_get_clean();

        self::assertStringContainsString(
            '<section class="sp-cfg-section sp-config-import" id="config-import-workflow"'
            . ' aria-labelledby="config-import-title">',
            $customHtml
        );
        self::assertStringContainsString('<div class="sp-cfg-section__header">', $customHtml);
        self::assertStringContainsString(
            '<h2 id="config-import-title" class="sp-cfg-section__title">'
            . '<i class="material-icons sp-cfg-icon" aria-hidden="true">file_upload</i>Import accounts</h2>',
            $customHtml
        );
        self::assertStringContainsString('<span class="sp-cfg-help">', $customHtml);
        self::assertStringNotContainsString('<details class="sp-cfg-help">', $customHtml);
        self::assertStringContainsString('type="button"', $customHtml);
        self::assertStringContainsString('class="sp-cfg-help__trigger"', $customHtml);
        self::assertStringContainsString('aria-expanded="false"', $customHtml);
        self::assertStringContainsString('aria-controls="config-import-workflow-help-popover"', $customHtml);
        self::assertStringContainsString('aria-label="Help – Import accounts"', $customHtml);
        self::assertStringContainsString('help_outline', $customHtml);
        self::assertStringContainsString(
            '<div id="config-import-workflow-help-popover" class="sp-cfg-help__popover sp-cfg-help__body" popover="auto" data-cfg-help-popover hidden>',
            $customHtml
        );
        self::assertStringContainsString('<ul><li><code>&quot;a&quot;;&quot;b&quot;</code></li></ul>', $customHtml);
    }

    #[Test]
    public function helpRendersNonSubmittingPopoverDisclosureAndPreservesFieldDescribedBy(): void
    {
        $ui = new ConfigKit();

        ob_start();
        $ui->field([
            'id' => 'account_count',
            'label' => 'Results per page',
            'type' => 'number',
            'width' => 'xs',
            'value' => 12,
            'help' => 'Number of results per page to display when performing a search.',
        ]);
        $fieldHtml = (string)ob_get_clean();

        self::assertStringContainsString('aria-describedby="account_count-help"', $fieldHtml);
        self::assertStringContainsString(
            '<button type="button" class="sp-cfg-help__trigger" aria-expanded="false" aria-controls="account_count-help"'
            . ' aria-label="Help – Results per page" title="Help – Results per page" data-cfg-help-trigger>',
            $fieldHtml
        );
        self::assertStringContainsString(
            '<div id="account_count-help" class="sp-cfg-help__popover sp-cfg-help__body" popover="auto" data-cfg-help-popover hidden>'
            . '<p>Number of results per page to display when performing a search.</p></div>',
            $fieldHtml
        );
    }
}
