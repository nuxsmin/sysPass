<?php
declare(strict_types=1);
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

namespace SP\Tests\Modules\Web\Presenters\Helpers\Account;

use Latte\Engine;
use SP\Modules\Web\Mvc\View\Grid\PagerViewModel;
use SP\Modules\Web\Mvc\View\LatteExtension;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use SP\Modules\Web\Html\Assets\IconInterface;
use SP\Modules\Web\Html\DataGrid\Action\DataGridActionSearch;
use SP\Modules\Web\Html\DataGrid\DataGridDataInterface;
use SP\Modules\Web\Html\DataGrid\DataGridInterface;
use SP\Modules\Web\Html\DataGrid\Layout\DataGridPager;
use Symfony\Component\DomCrawler\Crawler;

#[Group('unitary')]
final class AccountPagerViewTest extends TestCase
{
    #[Test]
    #[TestWith(['tblItemPreset', 0])]
    #[TestWith(['tblItemPreset', 20])]
    #[TestWith(['tblTracks', 0])]
    #[TestWith(['tblTracks', 20])]
    public function emptyAdminGridOmitsPageCountAndNavigation(string $id, int $offset): void
    {
        $view = $this->render($id, 0, $offset);

        self::assertStringEndsWith(': 0', $this->text($view, 'sp-pager__summary'));
        self::assertCount(1, $view->filterXPath('//*[contains(@class, "sp-pager__filter")]'));
        self::assertCount(0, $view->filterXPath('//*[contains(@class, "sp-pager__pages")]'));
        self::assertCount(0, $view->filterXPath('//*[contains(@class, "btn-action-pager")]'));
    }

    #[Test]
    public function preservesAdminPagerCopyAndTranslatesAccountPager(): void
    {
        $previousLocale = setlocale(LC_MESSAGES, '0');
        $previousLanguage = getenv('LANGUAGE');
        $previousDomain = textdomain(null);
        $previousPath = bindtextdomain('messages', null);

        if (setlocale(LC_MESSAGES, 'es_ES.UTF-8', 'C.UTF-8', 'C.utf8') === false) {
            self::markTestSkipped('A UTF-8 message locale is required for gettext.');
        }

        try {
            putenv('LANGUAGE=es_ES');
            bindtextdomain('messages', dirname(__DIR__, 7) . '/app/locales');
            textdomain('messages');

            $admin = $this->render('tblCategories', 2);
            self::assertSame('Resultados: 1–2 / 2', $this->text($admin, 'sp-pager__summary'));
            self::assertSame('Página 1 / 1 (10)', $this->text($admin, 'sp-pager__pages'));

            $account = $this->render('gridSearch', 2);
            self::assertSame('Mostrando 1–2 de 2 cuentas', $this->text($account, 'sp-pager__summary'));
            self::assertSame('Página 1 de 1', $this->text($account, 'sp-pager__pages'));
            self::assertSame('Ordenadas por visitas', $this->text($account, 'sp-pager__indicator'));
            self::assertSame('Mostrando 1–1 de 1 cuenta', $this->text($this->render('gridSearch', 1), 'sp-pager__summary'));
            $emptyAccount = $this->render('gridSearch', 0);
            self::assertSame('Mostrando 0 cuentas', $this->text($emptyAccount, 'sp-pager__summary'));
            self::assertSame('Página 1 de 1', $this->text($emptyAccount, 'sp-pager__pages'));
        } finally {
            setlocale(LC_MESSAGES, $previousLocale);
            putenv($previousLanguage === false ? 'LANGUAGE' : 'LANGUAGE=' . $previousLanguage);
            bindtextdomain('messages', $previousPath);
            textdomain($previousDomain);
        }
    }

    private function text(Crawler $view, string $class): string
    {
        return $view->filterXPath(
            sprintf('//*[contains(concat(" ", normalize-space(@class), " "), " %s ")]', $class)
        )->text();
    }

    private function render(string $id, int $count, int $offset = 0): Crawler
    {
        $rows = $this->createStub(DataGridDataInterface::class);
        $rows->method('getDataCount')->willReturn($count);

        $pager = (new DataGridPager())->setLimitCount(10)->setLimitStart($offset)->setTotalRows($count)->setFilterOn(true);
        $pager->setSourceAction(new DataGridActionSearch());
        $icon = $this->createStub(IconInterface::class);
        $pager->setIconFirst($icon)->setIconPrev($icon);
        $data = $this->createStub(DataGridInterface::class);
        $data->method('getId')->willReturn($id);
        $data->method('getPager')->willReturn($pager);
        $data->method('getData')->willReturn($rows);

        $engine = (new Engine())->addExtension(new LatteExtension('pager-test'));
        return new Crawler($engine->renderToString(
            dirname(__DIR__, 7) . '/app/modules/web/themes/material-blue/views/grid/pager.latte',
            PagerViewModel::fromGrid($data)
        ));
    }
}
