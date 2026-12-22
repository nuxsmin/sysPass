<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Tests\Modules\Web\Controllers\Common;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use SP\Domain\CustomField\Services\CustomFieldItem;
use SP\Modules\Web\Mvc\View\TemplateInterface;
use SP\Tests\IntegrationTestCase;
use Symfony\Component\DomCrawler\Crawler;

#[Group('integration')]
final class SharedViewsTest extends IntegrationTestCase
{
    private function view(): TemplateInterface
    {
        return $this->buildContainer(self::buildRequest('get', 'index.php'))->get(TemplateInterface::class);
    }

    #[Test]
    public function fieldsMaskEveryNonemptyPasswordAndEscapeStoredHelp(): void
    {
        $view = $this->view();
        $view->addTemplate('aux-customfields', 'common');
        $view->assign('isView', true);
        $view->assign('readonly', 'readonly');
        $view->assign('customFields', [
            $this->field(1, 'password', 'synthetic-value'),
            $this->field(2, 'password', '0'),
            $this->field(3, 'textarea', '</textarea><em>text</em>'),
            $this->field(4, 'color', '#abc123'),
        ]);
        $output = $view->render();
        self::assertStringNotContainsString('synthetic-value', $output);
        $dom = new Crawler('<table>' . $output . '</table>');
        self::assertCount(2, $dom->filterXPath('//input[@type="password" and @value="***" and @readonly]'));
        self::assertCount(0, $dom->filterXPath('//em'));
        self::assertSame('</textarea><em>text</em>', $dom->filterXPath('//textarea')->text());
        self::assertSame('<em>help</em>', $dom->filterXPath('//*[@id="description-custom-field-1"]/p')->text());
        self::assertCount(1, $dom->filterXPath('//span[@style="background-color: #abc123;"]'));
    }

    #[Test]
    public function debugOutputContainsMetricsOnly(): void
    {
        $view = $this->view();
        $view->addTemplate('debug', 'common');
        $view->assign('memInit', 1);
        $view->assign('memEnd', 4);
        $_SESSION['debug-test'] = 'synthetic-session-marker';
        try {
            $output = $view->render();
        } finally {
            unset($_SESSION['debug-test']);
        }
        self::assertStringContainsString('Total: 3 KB', $output);
        self::assertStringNotContainsString('synthetic-session-marker', $output);
    }

    #[Test]
    public function updateLinkAndNoticeTextAreEscaped(): void
    {
        $view = $this->view();
        $view->addTemplate('update', 'main');
        $view->assign('hasUpdates', true);
        $view->assign('url', 'javascript:bad()');
        $view->assign('title', '<em>release</em>');
        $view->assign('numNotices', 2);
        $dom = new Crawler($view->render());
        self::assertSame('', $dom->filterXPath('//a[@id="link-updates"]')->attr('href'));
        self::assertCount(0, $dom->filterXPath('//em'));
        self::assertCount(1, $dom->filterXPath('//*[@id="notices-info" and @data-badge="2"]'));
    }

    #[Test]
    public function upgradeRendersTranslatedTextAndOnlyApplicableFields(): void
    {
        $view = $this->view();
        $view->addTemplate('upgrade', 'main');
        $view->assign('type', 'db');
        $view->assign('upgradeVersion', '<em>3</em>');
        $view->assign('version', '100.00000001');
        $view->assign('numAccounts', 500);
        $view->assign('taskId', 'sample');
        $view->assign('constraints', ['<em>warning</em>']);
        $view->assign('checkConstraints', (object)[
            'accounts_user' => 1,
            'accounts_category' => 1,
            'accounts_customer' => 1,
            'accounts_group' => 1,
            'users_group' => 0,
            'users_profile' => 0,
        ]);
        $dom = new Crawler($view->render());
        self::assertSame('Update <em>3</em>', $dom->filterXPath('//h1')->text());
        self::assertCount(0, $dom->filterXPath('//em'));
        self::assertCount(4, $dom->filterXPath('//form[@data-onsubmit="main/upgrade"]//input[@type="number"]'));
        self::assertCount(1, $dom->filterXPath('//input[@name="taskId" and @value="sample"]'));
        self::assertCount(0, $dom->filterXPath('//input[@name="profileid"]'));
    }

    #[Test]
    public function errorPartialsEscapeMessagesAndHintsWithoutEscapingTheirMarkup(): void
    {
        $view = $this->view();
        $view->append('errors', [
            'type' => \SP\Domain\Core\Exceptions\SPException::CRITICAL,
            'description' => '<script>bad()</script>',
            'hint' => '<b>help</b>',
        ]);
        $view->addPartial('error-full');
        $view->addTemplate('errorfancy', 'common');
        $view->addPartial('no_records_found');
        $dom = new Crawler($view->render());
        self::assertCount(0, $dom->filterXPath('//script | //b'));
        self::assertSame('<script>bad()</script>', $dom->filterXPath('//*[@id="content"]//strong')->text());
        self::assertSame('<b>help</b>', $dom->filterXPath('//*[@id="fancyView"]//p')->text());
        self::assertSame('No records found', $dom->filterXPath('//*[@class="noRes round"]')->text());
    }

    private function field(int $id, string $type, string $value): CustomFieldItem
    {
        return new CustomFieldItem(
            true,
            false,
            '&lt;em&gt;help&lt;/em&gt;',
            $id,
            'Label &amp; text',
            1,
            $type,
            '',
            1,
            'cf_' . $id,
            $value,
            true,
            false,
        );
    }
}
