<?php
declare(strict_types=1);
/*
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

namespace SP\Tests\Infrastructure\CustomField\Repositories;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use SP\Domain\Core\Acl\AclActionsInterface;
use SP\Domain\Core\Dtos\ItemSearchDto;
use SP\Domain\CustomField\Models\CustomFieldDefinition as CustomFieldDefinitionModel;
use SP\Domain\CustomField\Services\CustomFieldItem;
use SP\Infrastructure\CustomField\Repositories\CustomFieldDefinition;
use SP\Tests\DatabaseRepositoryTestCase;

/**
 * DB-backed tests for the CustomFieldDefinition repository queries.
 */
#[Group('integration')]
final class CustomFieldDefinitionDbTest extends DatabaseRepositoryTestCase
{
    private CustomFieldDefinition $customFieldDefinition;

    protected function setUp(): void
    {
        parent::setUp();

        $this->customFieldDefinition = new CustomFieldDefinition(
            $this->db,
            $this->context,
            $this->eventDispatcher,
            $this->queryFactory
        );
    }

    #[Test]
    public function batchDeleteRemovesOnlySelectedDefinitions(): void
    {
        $base = $this->customFieldDefinition->getById(2)->getData(CustomFieldDefinitionModel::class);
        $ids = [];
        foreach (['First', 'Keep', 'Last'] as $name) {
            $ids[] = $this->customFieldDefinition->create($base->mutate(['name' => 'Batch ' . $name]))->getLastId();
        }

        $deleted = $this->customFieldDefinition->deleteByIdBatch([$ids[0], $ids[2]]);
        self::assertSame(2, $deleted->getAffectedNumRows());
        $remaining = $this->customFieldDefinition->search(new ItemSearchDto('Batch '));
        self::assertSame(1, $remaining->getTotalNumRows());
        self::assertSame($ids[1], $remaining->getDataAsArray(CustomFieldDefinitionModel::class)[0]->getId());
    }

    #[Test]
    public function searchFiltersByName(): void
    {
        $result = $this->customFieldDefinition->search(new ItemSearchDto('Prueba'));

        self::assertSame(1, $result->getNumRows());
        self::assertSame('Prueba', $result->getDataAsArray(CustomFieldDefinitionModel::class)[0]->getName());
    }

    #[Test]
    public function searchFiltersByHelp(): void
    {
        $result = $this->customFieldDefinition->search(new ItemSearchDto('Ayuda'));

        self::assertSame(1, $result->getNumRows());
        self::assertSame(1, $result->getDataAsArray(CustomFieldDefinitionModel::class)[0]->getId());
    }

    #[Test]
    public function searchReturnsEveryDefinitionWithoutAFilter(): void
    {
        self::assertSame(3, $this->customFieldDefinition->search(new ItemSearchDto())->getTotalNumRows());
    }

    #[Test]
    public function searchPaginatesByModuleThenDefinitionId(): void
    {
        $category = $this->customFieldDefinition->getById(2)->getData(CustomFieldDefinitionModel::class);
        $categoryIds = [];
        for ($i = 1; $i <= 23; ++$i) {
            $definition = $category->mutate(['name' => 'Grid Category ' . $i]);
            $categoryIds[] = $this->customFieldDefinition->create($definition)->getLastId();
        }
        $account = $category->mutate(['name' => 'Grid Account', 'moduleId' => AclActionsInterface::ACCOUNT]);
        $accountId = $this->customFieldDefinition->create($account)->getLastId();

        foreach ([0, 12, 0, 12] as $start) {
            $page = $this->customFieldDefinition->search(new ItemSearchDto('Grid Category', $start, 12));
            self::assertSame(23, $page->getTotalNumRows());
            self::assertSame(
                array_slice($categoryIds, $start, 12),
                array_map(
                    static fn(CustomFieldDefinitionModel $row): int => $row->getId(),
                    $page->getDataAsArray(CustomFieldDefinitionModel::class)
                )
            );
        }

        $first = $this->customFieldDefinition->search(new ItemSearchDto('Grid', 0, 1));
        self::assertSame($accountId, $first->getData(CustomFieldDefinitionModel::class)->getId());
    }

    #[Test]
    public function getByIdReturnsANullHelpThatCanBuildACustomFieldItem(): void
    {
        $definition = $this->customFieldDefinition->getById(2)->getData(CustomFieldDefinitionModel::class);

        self::assertSame(2, $definition->getId());
        self::assertNull($definition->getHelp());

        $item = new CustomFieldItem(
            required: (bool)$definition->getRequired(),
            showInList: (bool)$definition->getShowInList(),
            help: $definition->getHelp(),
            definitionId: (int)$definition->getId(),
            definitionName: (string)$definition->getName(),
            typeId: (int)$definition->getTypeId(),
            typeName: 'password',
            typeText: 'Clave',
            moduleId: (int)$definition->getModuleId(),
            formId: 'cf_rsa',
            value: null,
            isEncrypted: (bool)$definition->getIsEncrypted(),
            isValueEncrypted: false
        );

        self::assertNull($item->help);
        self::assertSame(2, $item->definitionId);
        self::assertSame('RSA', $item->definitionName);
    }
}
