<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Mvc\View\Grid;

use Latte\Runtime\Html;
use SP\Domain\Core\UI\ThemeIconsInterface;
use SP\Modules\Web\Html\Assets\FontIcon;
use SP\Modules\Web\Html\DataGrid\Action\DataGridActionInterface;
use SP\Modules\Web\Html\DataGrid\Action\DataGridActionSearch;
use SP\Modules\Web\Html\DataGrid\Action\DataGridActionType;
use SP\Modules\Web\Html\DataGrid\DataGridInterface;

final readonly class GridViewModel
{
    /**
     * @param list<array<string,string|bool|Html|null>> $toolbar
     * @param list<array<string,string|bool|null>> $menu
     */
    private function __construct(
        public string $id,
        public int $index,
        public int $count,
        public int $nextAction,
        public array $toolbar,
        public array $menu,
        public string $clearTitle,
        public string $clearIcon,
        public string $backTitle,
        public string $backIcon,
        public string $backClass,
        public bool $totp,
        public Html $table,
    ) {
    }

    /** @param \Closure(): Html $searchHelp */
    public static function fromGrid(
        DataGridInterface $grid,
        int $index,
        ThemeIconsInterface $icons,
        Html $table,
        \Closure $searchHelp,
    ): self {
        $toolbar = [];
        foreach ($grid->getDataActions() as $action) {
            if ($action->getType() === DataGridActionType::MENUBAR_ITEM) {
                $toolbar[] = ['kind' => 'button'] + self::button($action);
            } elseif ($action instanceof DataGridActionSearch) {
                $toolbar[] = [
                    'kind' => 'search',
                    'name' => (string)$action->getName(),
                    'title' => (string)$action->getTitle(),
                    'submit' => $action->getOnSubmit(),
                    'route' => (string)$action->getData()['action-route'],
                ];
            } elseif ($action->getType() === DataGridActionType::HELP_ITEM) {
                $toolbar[] = ['kind' => 'help', 'content' => $searchHelp()];
            }
        }

        $clear = $icons->getIconByName('clear');
        $back = $icons->getIconByName('back');
        return new self(
            $grid->getId(),
            $index,
            (int)$grid->getPager()->getLimitCount(),
            $grid->getOnCloseAction(),
            $toolbar,
            $grid->getDataActionsMenuCount() ? array_map(self::button(...), $grid->getDataActionsMenu()) : [],
            (string)$clear->getTitle(),
            (string)$clear->getIcon(),
            (string)$back->getTitle(),
            (string)$back->getIcon(),
            $back instanceof FontIcon ? $back->getClassButton() : (string)$back->getClass(),
            $grid->hasTotpControls(),
            $table,
        );
    }

    /** @return array<string,string|bool|null> */
    private static function button(DataGridActionInterface $action): array
    {
        $data = $action->getData();
        return [
            'id' => (string)$action->getId(),
            'name' => (string)$action->getName(),
            'title' => (string)$action->getTitle(),
            'icon' => (string)$action->getIcon()->getIcon(),
            'class' => (string)$action->getIcon()->getClass(),
            'click' => (string)$action->getOnClick(),
            'selection' => $action->isSelection(),
            'confirm' => $data['confirm'] ?? null,
            'route' => (string)($data['action-route'] ?? ''),
            'form' => $data['action-form'] ?? null,
            'next' => $data['action-next'] ?? null,
        ];
    }
}
