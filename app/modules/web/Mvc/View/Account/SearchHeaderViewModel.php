<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Mvc\View\Account;

use SP\Modules\Web\Html\DataGrid\DataGridInterface;
use SP\Modules\Web\Html\DataGrid\Layout\DataGridHeaderSort;

use function SP\__;

final readonly class SearchHeaderViewModel
{
    /** @param list<array{key: int, name: string, label: string, active: bool, sort: string}> $columns */
    private function __construct(public int $start, public array $columns)
    {
    }

    public static function fromGrid(DataGridInterface $grid): self
    {
        $pager = $grid->getPager();
        $columns = [];
        /** @var DataGridHeaderSort $header */
        $header = $grid->getHeader();
        foreach ($header->getSortFields() as $field) {
            $key = $field->getSortKey();
            $active = $pager->getSortKey() === $key;
            $sort = match ($active ? $pager->getSortOrder() : null) {
                0 => 'ascending',
                1 => 'descending',
                default => 'none',
            };
            $label = (string)$field->getTitle();
            if ($sort !== 'none') {
                $label .= sprintf(' (%s)', $sort === 'ascending' ? __('Ascending') : __('Descending'));
            }

            $columns[] = [
                'key' => $key,
                'name' => (string)$field->getName(),
                'label' => $label,
                'active' => $active,
                'sort' => $sort,
            ];
        }

        return new self($pager->getLimitStart(), $columns);
    }
}
