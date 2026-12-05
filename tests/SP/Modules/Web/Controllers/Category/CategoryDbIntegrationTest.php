<?php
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

declare(strict_types=1);

namespace SP\Tests\Modules\Web\Controllers\Category;

use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\Exception;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use SP\Domain\Core\Acl\AclActionsInterface;
use SP\Domain\Core\Acl\AclInterface;
use SP\Tests\DatabaseIntegrationTestCase;

use function SP\Tests\getDbHandler;

/**
 * DB-backed HTTP integration tests for the category area.
 */
#[Group('integration')]
final class CategoryDbIntegrationTest extends DatabaseIntegrationTestCase
{
    private const DENIED_MESSAGE = 'You don\'t have permission to do this operation';

    private bool $logEdits = false;

    protected function getConfigData(): array
    {
        return array_replace(parent::getConfigData(), ['isLogEnabled' => $this->logEdits]);
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    public function viewRendersFixtureCategoryAndCustomFields(): void
    {
        $result = $this->dispatch('get', 'category/view/1');

        $json = $this->assertJsonOk($result);
        $html = $json['data']['html'] ?? '';

        self::assertStringContainsString('Web', $html);
        self::assertStringContainsString('Web sites', $html);
        self::assertStringContainsString('RSA', $html);
        self::assertStringContainsString('Lorem ipsum dolor sit amet', $html);
        self::assertStringContainsString('frmCategories', $html);
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    public function editRendersFixtureCategoryForm(): void
    {
        $result = $this->dispatch('get', 'category/edit/1');

        $json = $this->assertJsonOk($result);
        $html = $json['data']['html'] ?? '';

        self::assertStringContainsString('Web', $html);
        self::assertStringContainsString('Web sites', $html);
        self::assertStringContainsString('category/saveEdit/1', $html);
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    public function saveEditPersistsCategoryAndCustomFieldChanges(): void
    {
        $this->logEdits = true;
        $eventsBefore = $this->readCategoryEditEvents();

        $result = $this->dispatch(
            'post',
            'category/saveEdit/1',
            [],
            [
                'name' => 'DB Category',
                'description' => 'Updated by integration test',
                'customfield' => ['2' => 'Updated RSA value'],
            ]
        );

        self::assertSame(200, $result['code']);
        self::assertSame(
            ['status' => 'OK', 'description' => 'Category updated', 'data' => null],
            $this->decodeJson($result['body'])
        );

        self::assertSame('DB Category', $this->fetchValue('SELECT name FROM Category WHERE id = 1'));
        self::assertSame(
            'Updated by integration test',
            $this->fetchValue('SELECT description FROM Category WHERE id = 1')
        );
        self::assertSame(
            'Updated RSA value',
            $this->fetchValue(
                'SELECT data FROM CustomFieldData WHERE moduleId = 101 AND itemId = 1 AND definitionId = 2'
            )
        );

        $eventsAfter = $this->readCategoryEditEvents();
        self::assertCount(count($eventsBefore) + 1, $eventsAfter);
        self::assertSame($eventsBefore, array_slice($eventsAfter, 0, count($eventsBefore)));
        $event = $eventsAfter[count($eventsBefore)];
        self::assertSame(1, (int)$event['userId']);
        self::assertSame('admin', $event['login']);
        self::assertSame('INFO', $event['level']);
        self::assertSame('Category updated' . PHP_EOL . 'Category: DB Category', $event['description']);
    }

    #[Test]
    public function saveEditRejectsMissingNameAndPreservesCategoryAndCustomFields(): void
    {
        $this->logEdits = true;
        $pdo = getDbHandler()->getConnection();
        $readCategories = static fn(): array => $pdo->query('SELECT * FROM Category ORDER BY id')
            ->fetchAll(PDO::FETCH_ASSOC);
        $readCustomFields = static fn(): array => $pdo->query(
            'SELECT * FROM CustomFieldData ORDER BY moduleId, itemId, definitionId'
        )->fetchAll(PDO::FETCH_ASSOC);
        $categoriesBefore = $readCategories();
        $customFieldsBefore = $readCustomFields();
        $eventsBefore = $this->readCategoryEditEvents();

        $result = $this->dispatch(
            'post',
            'category/saveEdit/1',
            [],
            ['name' => '', 'description' => 'Rejected edit', 'customfield' => ['2' => 'Rejected RSA value']],
            [],
            ['HTTP_ACCEPT' => 'application/json']
        );

        self::assertSame(400, $result['code']);
        self::assertSame(
            ['status' => 'ERROR', 'description' => 'A category name needed', 'data' => null],
            $this->decodeJson($result['body'])
        );
        self::assertSame($categoriesBefore, $readCategories());
        self::assertSame($customFieldsBefore, $readCustomFields());
        self::assertSame($eventsBefore, $this->readCategoryEditEvents());
    }

    private function readCategoryEditEvents(): array
    {
        return getDbHandler()->getConnection()->query(
            "SELECT id, userId, login, level, description FROM EventLog WHERE action = 'edit.category' ORDER BY id"
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    public function viewIsDeniedWithoutCategoryViewAccess(): void
    {
        $result = $this->dispatch(
            'get',
            'category/view/1',
            [],
            [],
            [AclInterface::class => $this->denyAclFor(AclActionsInterface::CATEGORY_VIEW)]
        );

        $this->assertJsonDenied($result, self::DENIED_MESSAGE);
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    public function editIsDeniedWithoutCategoryEditAccess(): void
    {
        $result = $this->dispatch(
            'get',
            'category/edit/1',
            [],
            [],
            [AclInterface::class => $this->denyAclFor(AclActionsInterface::CATEGORY_EDIT)]
        );

        $this->assertJsonDenied($result, self::DENIED_MESSAGE);
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    public function saveEditIsDeniedWithoutCategoryEditAccessAndDoesNotMutateData(): void
    {
        $result = $this->dispatch(
            'post',
            'category/saveEdit/1',
            [],
            ['name' => 'Hacked', 'description' => 'Hacked'],
            [AclInterface::class => $this->denyAclFor(AclActionsInterface::CATEGORY_EDIT)]
        );

        $this->assertJsonDenied($result, self::DENIED_MESSAGE);

        self::assertSame('Web', $this->fetchValue('SELECT name FROM Category WHERE id = 1'));
        self::assertSame('Web sites', $this->fetchValue('SELECT description FROM Category WHERE id = 1'));
    }
}
