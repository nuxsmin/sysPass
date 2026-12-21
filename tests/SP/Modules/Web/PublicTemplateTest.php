<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Tests\Modules\Web;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use SP\Domain\Account\Dtos\AccountViewDto;
use SP\Modules\Web\Mvc\View\TemplateInterface;
use SP\Tests\IntegrationTestCase;

#[Group('integration')]
final class PublicTemplateTest extends IntegrationTestCase
{
    #[Test]
    public function wikiEscapesPageAndMetadata(): void
    {
        $view = $this->view();
        $view->addTemplate('wikipage', 'wiki');
        $view->assign('header', ['<b>Heading</b>']);
        $view->assign('pageData', ['<em>Page</em>']);
        $view->assign('wikiUrlBase', 'https://wiki.example.test/');
        $view->assign('pageInfo', ['name' => 'A&B', 'lastModified' => 'today', 'author' => '<i>Author</i>']);
        $html = $view->render();

        self::assertStringContainsString('&lt;b&gt;Heading&lt;/b&gt;', $html);
        self::assertStringContainsString('&lt;em&gt;Page&lt;/em&gt;', $html);
        self::assertStringContainsString('href="https://wiki.example.test/A&amp;B"', $html);
        self::assertStringContainsString('&lt;i&gt;Author&lt;/i&gt;', $html);
    }

    #[Test]
    public function wikiEscapesSearchAndRejectsUnsafeLinks(): void
    {
        $view = $this->view();
        $view->addTemplate('wikipage', 'wiki');
        $view->assign('pageName', '<b>query</b>');
        $view->assign('wikiUrlBase', 'javascript:bad()');
        $view->assign('pageSearch', [['id' => '<i>result</i>']]);
        $html = $view->render();

        self::assertStringContainsString('Page not found', $html);
        self::assertStringContainsString('&lt;b&gt;query&lt;/b&gt;', $html);
        self::assertStringContainsString('&lt;i&gt;result&lt;/i&gt;', $html);
        self::assertStringNotContainsString('javascript:', $html);
    }

    #[Test]
    public function passwordImageReplacesThePasswordAndCopyButton(): void
    {
        $view = $this->view();
        $view->addTemplate('account-link', 'account');
        $account = self::createMock(AccountViewDto::class);
        $account->expects(self::never())->method('getPass');
        $view->assign('accountData', $account);
        $view->assign('title', ['name' => 'Details', 'icon' => 'view']);
        $view->assign('useImage', true);
        $view->assign('accountPassImage', 'YWJjZA==');
        $html = $view->render();

        self::assertStringContainsString('src="data:image/png;base64,YWJjZA=="', $html);
        self::assertStringNotContainsString('id="password"', $html);
        self::assertStringNotContainsString('btnClipPass', $html);
    }

    private function view(): TemplateInterface
    {
        return $this->buildContainer(self::buildRequest('get', 'index.php'))->get(TemplateInterface::class);
    }
}
