<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Mvc\View\Grid;

use Latte\Runtime\Html;
use SP\Domain\Common\Providers\Html as Text;
use SP\Modules\Web\Html\DataGrid\Action\DataGridActionType;
use SP\Modules\Web\Html\DataGrid\DataGridInterface;

final readonly class TableViewModel
{
    /**
     * @param list<string> $headers
     * @param list<array{id: string, cells: list<list<string>>, icons: list<array<string,string>>, checked: ?bool, sticky: bool,
     *     actions: list<array<string,string|bool|null>>, status: ?array<string,string>, controls: ?array<string,string|list<array<string,string>>>}> $rows
     */
    private function __construct(
        public string $id,
        public bool $simple,
        public bool $selectable,
        public bool $statusColumn,
        public bool $iconColumn,
        public bool $actionColumn,
        public bool $preset,
        public array $headers,
        public array $rows,
        public int $columnCount,
        public bool $empty,
        public bool $filtered,
        public Html $pager,
    ) {
    }

    public static function fromGrid(
        DataGridInterface $grid,
        Html $pager,
        bool $simple,
        bool $notificationEmpty,
        bool $notificationFiltered,
    ): self {
        $id = $grid->getId();
        $data = $grid->getData();
        $headers = array_map('strval', $grid->getHeader()->getHeaders());
        $actions = $grid->getDataActionsCount() > 0;
        $rows = [];
        foreach ($data->getDataCount() > 0 ? $data->getData() : [] as $item) {
            $itemId = $item->{$data->getDataRowSourceId()};
            $extra = $grid->hasTotpControls() ? $data->getRowAdditions($itemId) : [];
            $icons = [];
            foreach ($data->getDataRowSourcesWithIcon() as $source) {
                if ($item->{$source['field']} == $source['value']) {
                    $icon = $source['icon'];
                    $icons[] = [
                        'icon' => (string)$icon->getIcon(),
                        'class' => (string)$icon->getClass(),
                        'title' => (string)$icon->getTitle(),
                    ];
                }
            }

            $controls = $actions ? ($extra[DataGridInterface::ROW_SLOT_ACTIONS] ?? null) : null;
            if ($controls !== null) {
                $controls['id'] = uniqid('user-security-', true);
            }
            $rows[] = [
                'id' => (string)$itemId,
                'cells' => self::cells($id, $data->getDataRowSources(), $item),
                'icons' => $icons,
                'checked' => $id === 'tblNotifications' ? (bool)$item->checked : null,
                'sticky' => $id === 'tblNotifications' && $item->sticky,
                'actions' => $actions ? self::actions($grid, $item) : [],
                'status' => $extra[DataGridInterface::ROW_SLOT_STATUS] ?? null,
                'controls' => $controls,
            ];
        }

        return new self(
            $id,
            $simple,
            !$simple && !in_array($id, ['tblEventLog', 'tblTracks'], true),
            $grid->hasTotpControls(),
            $data->getDataRowSourcesWithIcon() !== [],
            $actions,
            $id === 'tblItemPreset',
            $headers,
            $rows,
            count($headers) + (int)$actions,
            $id === 'tblNotifications' && $notificationEmpty,
            $notificationFiltered,
            $pager,
        );
    }

    /**
     * @param list<array{name: string, isMethod: bool, filter: ?callable, truncate: bool}> $sources
     * @return list<list<string>>
     */
    private static function cells(string $gridId, array $sources, object $item): array
    {
        $cells = [];
        foreach ($sources as $source) {
            $field = $source['name'];
            $value = $source['isMethod'] && method_exists($item, $field) ? $item->$field() : $item->$field;
            if ($source['filter'] !== null) {
                $value = $source['filter']($value);
            }
            $priority = $gridId === 'tblItemPreset' && $field === 'priority' && ($value === 0 || $value === '0');
            if (empty($value) && !$priority) {
                $cells[] = [];
                continue;
            }

            $text = $source['truncate'] ? Text::truncate((string)$value, intdiv(150, count($sources))) : (string)$value;
            $cells[] = $gridId === 'tblEventLog' && $field === 'description' ? explode("\n", $text) : [$text];
        }
        return $cells;
    }

    /** @return list<array<string,string|bool|null>> */
    private static function actions(DataGridInterface $grid, object $item): array
    {
        $actions = [];
        foreach ($grid->getDataActions() as $action) {
            if ($action->isSkip()) {
                continue;
            }
            foreach ($action->getFilterRowSource() ?? [] as $filter) {
                if ($item->{$filter['field']} == $filter['value']) {
                    continue 2;
                }
            }
            $runtime = $action->getRuntimeData();
            $data = array_merge($action->getData() ?? [], $runtime ? $runtime($item) : []);
            $icon = $action->getIcon();
            $actions[] = [
                'id' => uniqid('btn-action-', true),
                'destructive' => $action->getType() === DataGridActionType::DELETE_ITEM,
                'title' => (string)$action->getTitle(),
                'label' => $action->getTitle() ?? $icon->getTitle() ?? '',
                'click' => (string)$action->getOnClick(),
                'icon' => (string)$icon->getIcon(),
                'class' => (string)$icon->getClass(),
                'confirm' => $data['confirm'] ?? null,
                'route' => (string)($data['action-route'] ?? ''),
                'method' => $data['action-method'] ?? null,
                'next' => $data['action-next'] ?? null,
                'type' => $data['item-type'] ?? null,
            ];
        }
        return $actions;
    }
}
