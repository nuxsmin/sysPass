<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Tests\Mvc\View;

use Latte\Engine;
use Latte\Runtime\Html;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use SP\Domain\Config\Ports\ConfigDataInterface;
use SP\Domain\Core\Bootstrap\UriContextInterface;
use SP\Domain\Core\UI\ThemeIconsInterface;
use SP\Domain\Core\UI\ThemeInterface;
use SP\Modules\Web\Mvc\View\Components\DataTab;
use SP\Modules\Web\Mvc\View\LatteExtension;
use SP\Modules\Web\Mvc\View\LatteView;
use Symfony\Component\DomCrawler\Crawler;

#[Group('unitary')]
final class LatteViewTest extends TestCase
{
    private function view(): LatteView
    {
        $theme = self::createConfiguredStub(ThemeInterface::class, [
            'getViewsPath' => REAL_APP_ROOT . '/app/modules/web/themes/material-blue/views',
        ]);

        return new LatteView(
            $theme,
            self::createStub(ThemeIconsInterface::class),
            self::createStub(UriContextInterface::class),
            self::createStub(ConfigDataInterface::class),
            'common',
            (new Engine())->addExtension(new LatteExtension('view-test')),
        );
    }

    #[Test]
    public function clonedPanelsKeepMarkupTypedAndEscapePlainTextOnce(): void
    {
        $view = $this->view();
        $first = clone $view;
        $first->addPartial('no_records_found');
        $first->assign('message', '<em>first & only</em>');
        $second = clone $first;
        $second->assign('message', 'second');
        $missing = clone $view;
        $missing->addTemplate('<em>missing</em>');

        $tabs = [new DataTab('<em>title</em>', $first), new DataTab('Two', $second), new DataTab('Three', $missing)];
        self::assertInstanceOf(Html::class, $tabs[0]->render());
        self::assertIsString($tabs[2]->render());
        $view->addTemplate('tab-set');
        $view->assign('tabs', $tabs);
        $dom = new Crawler($view->render());

        self::assertCount(0, $dom->filterXPath('//em'));
        self::assertSame('<em>title</em>', $dom->filterXPath('//*[@role="tab"]')->first()->text());
        $panels = $dom->filterXPath('//*[@role="tabpanel"]');
        self::assertSame('<em>first & only</em>', $panels->eq(0)->filterXPath('.//div[@class="noRes round"]')->text());
        self::assertSame('second', $panels->eq(1)->text());
        self::assertStringContainsString('<em>missing</em>', $panels->eq(2)->text());
    }

    #[Test]
    public function pageUpgradePreservesContentOnceAndAllowsErrorReplacement(): void
    {
        $view = $this->view();
        $view->addPartial('no_records_found');
        $view->assign('message', 'nested result');
        $view->upgrade();
        $view->setLayout('main');
        $view->upgrade();
        $view->append('cssLinks', '/one.css');
        $view->append('cssLinks', '/two.css');
        $dom = new Crawler($view->render());
        self::assertCount(1, $dom->filterXPath('//*[@id="container"]//*[text()="nested result"]'));
        self::assertCount(2, $dom->filterXPath('//link[@rel="stylesheet"]'));

        $view->remove('no_records_found');
        self::assertStringNotContainsString('nested result', $view->render());
        $view->reset();
        self::assertSame('', $view->render());
    }
}
