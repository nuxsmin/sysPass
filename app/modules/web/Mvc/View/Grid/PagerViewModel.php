<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Mvc\View\Grid;

use SP\Modules\Web\Html\Assets\IconInterface;
use SP\Modules\Web\Html\DataGrid\DataGridInterface;

use function SP\__;

final readonly class PagerViewModel
{
    /** @param list<array{key: string, start: int, title: string, icon: string, class: string}|null> $controls */
    private function __construct(
        public bool $account,
        public ?int $historyStart,
        public string $summary,
        public string $pages,
        public bool $filter,
        public ?int $time,
        public array $controls,
        public int $count,
        public string $actionId,
        public string $form,
        public string $click,
    ) {
    }

    public static function fromGrid(DataGridInterface $grid): self
    {
        $pager = $grid->getPager();
        $account = $grid->getId() === 'gridSearch';
        $total = $grid->getData()->getDataCount();
        $count = (int)$pager->getLimitCount();
        $start = $pager->getLimitStart();
        $end = $count > 0 ? min($start + $count, $total) : $total;
        $first = $pager->getFirstPage();
        $last = $pager->getLastPage();
        if ($account) {
            $summary = $total === 0 ? __('Showing 0 accounts') : sprintf(
                ngettext('Showing %1$d–%2$d of %3$d account', 'Showing %1$d–%2$d of %3$d accounts', $total),
                $start + 1,
                $end,
                $total
            );
            $pages = sprintf(__('Page %1$d of %2$d'), max(1, $first), $total ? max(1, $first, $last) : 1);
        } else {
            $summary = $total ? sprintf('%s: %d–%d / %d', __('Results'), $start + 1, $end, $total) : __('Results') . ': 0';
            $pages = sprintf('%s %d / %d (%d)', __('Page'), $first, $last, $count);
        }

        $controls = [];
        if ($account || $total > 0) {
            if ($start > 0) {
                $controls[] = self::button('first', $pager->getFirst(), $pager->getIconFirst());
                $controls[] = self::button('prev', $pager->getPrev(), $pager->getIconPrev());
            }
            $controls[] = null; // Page label between backward and forward buttons.
            if ($start < $pager->getTotalRows() && $first !== $last) {
                $controls[] = self::button('next', $pager->getNext(), $pager->getIconNext());
                $controls[] = self::button('last', $pager->getLast(), $pager->getIconLast());
            }
        }

        return new self(
            $account,
            $grid->getId() === 'tblAccountsHistory' ? $start : null,
            $summary,
            $pages,
            $pager->getFilterOn(),
            defined('DEBUG') && DEBUG ? $grid->getTime() : null,
            $controls,
            $count,
            (string)$pager->getSourceAction()->getId(),
            (string)$pager->getSourceAction()->getName(),
            $pager->getOnClick(),
        );
    }

    /** @return array{key: string, start: int, title: string, icon: string, class: string} */
    private static function button(string $key, int $start, IconInterface $icon): array
    {
        return [
            'key' => $key,
            'start' => $start,
            'title' => (string)$icon->getTitle(),
            'icon' => (string)$icon->getIcon(),
            'class' => (string)$icon->getClass(),
        ];
    }
}
