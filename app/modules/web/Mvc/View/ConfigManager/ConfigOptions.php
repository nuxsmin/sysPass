<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Mvc\View\ConfigManager;

use SP\Modules\Web\Mvc\View\Components\SelectItem;

final class ConfigOptions
{
    /**
     * @param iterable<SelectItem> $items
     * @return list<array{id: int|string, name: string, selected: bool}>
     */
    public static function from(iterable $items, ?int $selected = null): array
    {
        $options = [];
        foreach ($items as $item) {
            $options[] = [
                'id' => $item->getId(),
                'name' => $item->getName(),
                'selected' => $item->isSelected()
                    || ($selected !== null && (string)$item->getId() === (string)$selected),
            ];
        }
        return $options;
    }
}
