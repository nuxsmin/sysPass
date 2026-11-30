<?php
declare(strict_types=1);
/**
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

namespace SP\Domain\User\Services;

use SP\Domain\CustomField\Models\CustomFieldData;
use SP\Domain\CustomField\Ports\CustomFieldDataService;
use SP\Domain\User\Ports\IdentityCustomFieldService;

final readonly class IdentityCustomFields implements IdentityCustomFieldService
{
    /** @param CustomFieldDataService<CustomFieldData> $fields */
    public function __construct(private CustomFieldDataService $fields)
    {
    }

    /** @param array<int|string, string> $values */
    public function save(int $moduleId, int $itemId, array $values, bool $create): void
    {
        foreach ($values as $definitionId => $value) {
            $field = new CustomFieldData([
                'itemId' => $itemId,
                'moduleId' => $moduleId,
                'definitionId' => $definitionId,
                'data' => $value,
            ]);

            if ($create) {
                if (!empty($field->getData())) {
                    $this->fields->create($field);
                }
            } elseif (empty($field->getData())) {
                $this->fields->deleteByDefinition($itemId, $moduleId, (int)$definitionId);
            } else {
                $this->fields->updateOrCreate($field);
            }
        }
    }
}
