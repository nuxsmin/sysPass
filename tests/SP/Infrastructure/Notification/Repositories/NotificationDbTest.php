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

namespace SP\Tests\Infrastructure\Notification\Repositories;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use SP\Domain\Config\Adapters\ConfigData;
use SP\Domain\Config\Ports\ConfigFileService;
use SP\Domain\Core\Dtos\ItemSearchDto;
use SP\Domain\Totp\Ports\TotpEnrollmentSchema;
use SP\Domain\Upgrade\Services\UpgradeDatabase;
use SP\Infrastructure\Database\DatabaseFileFactory;
use SP\Domain\Notification\Models\Notification as NotificationModel;
use SP\Infrastructure\Notification\Repositories\Notification;
use SP\Tests\DatabaseRepositoryTestCase;

/**
 * DB-backed tests for Notification repository CRUD, visibility, batching, and active/date queries.
 */
#[Group('integration')]
final class NotificationDbTest extends DatabaseRepositoryTestCase
{
    private Notification $notification;

    protected function setUp(): void
    {
        parent::setUp();

        $this->context->setUserData(new \SP\Domain\User\Dtos\UserDto(id: 2));
        $this->notification = new Notification(
            $this->db,
            $this->context,
            $this->eventDispatcher,
            $this->queryFactory
        );
    }

    #[Test]
    public function searchForUserIdReturnsTheUsersOwnAndTheGlobalNotificationsOnly(): void
    {
        $result = $this->notification->searchForUserId(new ItemSearchDto(), 2);

        self::assertSame([2, 1], $this->ids($result->getDataAsArray(NotificationModel::class)));
    }

    #[Test]
    public function searchForUserIdNeverReturnsNotificationsOfOtherUsers(): void
    {
        $result = $this->notification->searchForUserId(new ItemSearchDto(), 3);

        self::assertSame([2], $this->ids($result->getDataAsArray(NotificationModel::class)));
    }

    #[Test]
    public function searchForAdminReturnsTheUsersOwnTheGlobalAndTheAdminNotifications(): void
    {
        $result = $this->notification->searchForAdmin(new ItemSearchDto(), 2);

        self::assertSame([3, 2, 1], $this->ids($result->getDataAsArray(NotificationModel::class)));
    }

    #[Test]
    public function searchForAdminNeverReturnsNotificationsOfAnotherUser(): void
    {
        $result = $this->notification->searchForAdmin(new ItemSearchDto(), 3);

        self::assertSame([3, 2], $this->ids($result->getDataAsArray(NotificationModel::class)));
    }

    #[Test]
    public function searchForUserIdPaginatesTheResults(): void
    {
        $result = $this->notification->searchForUserId(new ItemSearchDto(null, 1, 1), 2);

        self::assertSame([1], $this->ids($result->getDataAsArray(NotificationModel::class)));
        self::assertSame(2, $result->getTotalNumRows());
    }

    #[Test]
    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    public function tiedNotificationsStayOnTheSamePagesAfterMarkingOneRead(bool $admin): void
    {
        $this->context->setUserData(new \SP\Domain\User\Dtos\UserDto(id: 2, isAdminApp: $admin));
        $notice = \SP\Tests\Generators\NotificationDataGenerator::buildNotice('Tie', 'Accounts', 'Page test', sticky: true);
        $ids = [];
        // create() uses UNIX_TIMESTAMP(). Pin the connection clock to make ties deterministic.
        $connection = $this->dbHandler->getConnection();
        $connection->exec('SET timestamp = 1750000000');
        try {
            for ($i = 0; $i < 30; ++$i) {
                $ids[] = $this->notification->create($notice)->getLastId();
            }
            $connection->exec('SET timestamp = 1749999999');
            $olderId = $this->notification->create($notice)->getLastId();
        } finally {
            $connection->exec('SET timestamp = DEFAULT');
        }

        $expected = [...array_reverse($ids), $olderId];
        $target = $expected[11];
        foreach ([false, true] as $read) {
            if ($read) {
                self::assertSame(1, $this->notification->setCheckedById($target));
            }
            foreach (array_chunk($expected, 12) as $page => $pageIds) {
                $search = new ItemSearchDto('Tie', $page * 12, 12);
                $result = $admin
                    ? $this->notification->searchForAdmin($search, 2)
                    : $this->notification->searchForUserId($search, 2);
                $rows = $result->getDataAsArray(NotificationModel::class);
                self::assertSame(count($expected), $result->getTotalNumRows());
                self::assertSame($pageIds, $this->ids($rows));
                if ($page === 0) {
                    self::assertSame($read, $rows[11]->isChecked());
                }
            }
        }
    }

    #[Test]
    public function createGetUpdateAndSetCheckedRoundTrip(): void
    {
        $id = $this->notification->create(new NotificationModel([
            'type' => 'Notice',
            'component' => 'Accounts',
            'description' => 'Created notification',
            'userId' => 2,
            'sticky' => false,
            'onlyAdmin' => false,
            'checked' => false,
        ]))->getLastId();

        self::assertGreaterThan(3, $id);

        $created = $this->notification->getById($id)->getData(NotificationModel::class);
        self::assertInstanceOf(NotificationModel::class, $created);
        self::assertSame('Notice', $created->getType());
        self::assertSame('Accounts', $created->getComponent());
        self::assertSame('Created notification', $created->getDescription());
        self::assertSame(2, $created->getUserId());
        self::assertFalse((bool)$created->isChecked());
        self::assertGreaterThan(1700000000, (int)$created->getDate());

        // update() with a model that already has a non-null date (e.g. loaded from DB or DTO) must succeed
        $affected = $this->notification->update(new NotificationModel([
            'id' => $id,
            'type' => 'Warning',
            'component' => 'Security',
            'description' => 'Updated notification',
            'date' => 1500000000,
            'userId' => 3,
            'sticky' => true,
            'onlyAdmin' => false,
            'checked' => false,
        ]));
        self::assertSame(1, $affected);

        self::assertSame(0, $this->notification->getById($id)->getNumRows());
        self::assertSame(0, $this->notification->setCheckedById($id));
        $this->context->setUserData(new \SP\Domain\User\Dtos\UserDto(id: 3));
        $updated = $this->notification->getById($id)->getData(NotificationModel::class);
        self::assertSame('Warning', $updated->getType());
        self::assertSame('Security', $updated->getComponent());
        self::assertSame('Updated notification', $updated->getDescription());
        self::assertSame(3, $updated->getUserId());
        self::assertTrue((bool)$updated->isSticky());
        self::assertGreaterThan(1700000000, (int)$updated->getDate());

        self::assertSame(1, $this->notification->setCheckedById($id));
        $checked = $this->notification->getById($id)->getData(NotificationModel::class);
        self::assertTrue((bool)$checked->isChecked());
    }

    #[Test]
    public function secondaryLookupsReturnTheRecipientsReceiptInsteadOfTheLegacyFlag(): void
    {
        self::assertSame(1, $this->notification->setCheckedById(1));
        $this->executeSql('UPDATE Notification SET date = UNIX_TIMESTAMP() WHERE id = 1');
        foreach ([
            $this->notification->getByIdBatch([1, 3]),
            $this->notification->getAll(),
            $this->notification->getForUserIdByDate('Accounts', 2),
        ] as $result) {
            $rows = $result->getDataAsArray(NotificationModel::class);
            self::assertNotContains(3, $this->ids($rows));
            self::assertTrue($rows[0]->isChecked());
        }
    }

    #[Test]
    public function getAllGetByIdBatchAndRemovalRespectStickyAndActor(): void
    {
        $this->context->setUserData(new \SP\Domain\User\Dtos\UserDto(id: 2, isAdminApp: true));
        $all = $this->notification->getAll()->getDataAsArray(NotificationModel::class);
        self::assertSame([1, 2, 3], $this->ids($all));

        // Empty batch returns empty QueryResult cleanly without SQL syntax error
        self::assertSame(0, $this->notification->getByIdBatch([])->getNumRows());

        $batch = $this->notification->getByIdBatch([1, 2])->getDataAsArray(NotificationModel::class);
        self::assertSame([1, 2], $this->ids($batch));

        $this->context->setUserData(new \SP\Domain\User\Dtos\UserDto(id: 2));
        self::assertFalse($this->notification->remove(2));
        self::assertFalse($this->notification->dismiss(2));
        self::assertFalse($this->notification->dismiss(3));
        self::assertTrue($this->notification->dismiss(1));
        self::assertFalse($this->notification->dismiss(1));
        self::assertSame(0, $this->notification->setCheckedById(1));
        self::assertSame([2], $this->ids($this->notification->getAll()->getDataAsArray(NotificationModel::class)));

        // Later edits can make the item sticky. Honor that flag without losing a dismissal.
        $this->executeSql('UPDATE Notification SET sticky = 1 WHERE id = 1');
        self::assertSame(1, $this->notification->getById(1)->getNumRows());
        $this->executeSql('UPDATE Notification SET sticky = 0 WHERE id = 1');
        self::assertSame(0, $this->notification->getById(1)->getNumRows());

        $this->context->setUserData(new \SP\Domain\User\Dtos\UserDto(id: 3, isAdminApp: true));
        self::assertFalse($this->notification->remove(1));
        self::assertTrue($this->notification->remove(2));
        self::assertFalse($this->notification->remove(2));
        self::assertSame([3], $this->ids($this->notification->getAll()->getDataAsArray(NotificationModel::class)));
        self::assertSame(0, $this->notification->getAllActiveForUserId(2)->getNumRows());

        $this->context->setUserData(new \SP\Domain\User\Dtos\UserDto());
        self::assertFalse($this->notification->remove(3));
        self::assertFalse($this->notification->dismiss(3));
    }

    #[Test]
    public function retryingTheRemovalUpgradePreservesReceiptsAndRemovalHistory(): void
    {
        $upgrade = new UpgradeDatabase(
            self::createStub(ConfigFileService::class),
            $this->eventDispatcher,
            $this->context,
            $this->db,
            dirname(__DIR__, 5) . '/schemas',
            new DatabaseFileFactory(),
            self::createStub(TotpEnrollmentSchema::class)
        );
        $config = (new ConfigData())->setDatabaseVersion(UpgradeDatabase::NOTIFICATION_READ_SCHEMA_VERSION);
        $this->context->setUserData(new \SP\Domain\User\Dtos\UserDto(id: 2, isAdminApp: true));
        self::assertSame(1, $this->notification->setCheckedById(1));
        self::assertTrue($this->notification->dismiss(1));
        self::assertTrue($this->notification->remove(2));
        self::assertTrue($upgrade->apply(UpgradeDatabase::NOTIFICATION_REMOVAL_SCHEMA_VERSION, $config));
        self::assertSame(UpgradeDatabase::NOTIFICATION_REMOVAL_SCHEMA_VERSION, $config->getDatabaseVersion());
        self::assertSame(1, self::getRowCount('NotificationRead'));
        self::assertSame(1, self::getRowCount('NotificationDismissal'));
        self::assertSame(1, self::getRowCount('NotificationRemoval'));
        self::assertSame([3], $this->ids($this->notification->getAll()->getDataAsArray(NotificationModel::class)));
    }

    #[Test]
    public function userAndAdminScopeAndDateQueriesFilterCorrectly(): void
    {
        $recentUser2Id = $this->notification->create(new NotificationModel([
            'type' => 'Request',
            'component' => 'Accounts',
            'description' => 'Recent user 2 active',
            'userId' => 2,
            'sticky' => false,
            'onlyAdmin' => false,
            'checked' => false,
        ]))->getLastId();

        $otherComponentId = $this->notification->create(new NotificationModel([
            'type' => 'Notice',
            'component' => 'Config',
            'description' => 'Recent user 2 config',
            'userId' => 2,
            'sticky' => false,
            'onlyAdmin' => false,
        ]))->getLastId();
        self::assertSame(1, $this->notification->setCheckedById($otherComponentId));

        $byDate = $this->notification->getForUserIdByDate('Accounts', 2)->getDataAsArray(NotificationModel::class);
        self::assertSame([$recentUser2Id], $this->ids($byDate));

        $allForUser2 = $this->notification->getAllForUserId(2)->getDataAsArray(NotificationModel::class);
        self::assertContains($recentUser2Id, $this->ids($allForUser2));
        self::assertContains($otherComponentId, $this->ids($allForUser2));
        self::assertContains(2, $this->ids($allForUser2));
        self::assertContains(1, $this->ids($allForUser2));
        self::assertNotContains(3, $this->ids($allForUser2));

        $activeForUser2 = $this->notification->getAllActiveForUserId(2)->getDataAsArray(NotificationModel::class);
        self::assertContains($recentUser2Id, $this->ids($activeForUser2));
        self::assertContains(2, $this->ids($activeForUser2));
        self::assertContains(1, $this->ids($activeForUser2));
        self::assertNotContains($otherComponentId, $this->ids($activeForUser2));
        self::assertNotContains(3, $this->ids($activeForUser2));

        $activeForAdmin2 = $this->notification->getAllActiveForAdmin(2)->getDataAsArray(NotificationModel::class);
        self::assertContains($recentUser2Id, $this->ids($activeForAdmin2));
        self::assertContains(3, $this->ids($activeForAdmin2));
        self::assertContains(2, $this->ids($activeForAdmin2));
        self::assertContains(1, $this->ids($activeForAdmin2));
        self::assertNotContains($otherComponentId, $this->ids($activeForAdmin2));
    }

    /**
     * @param NotificationModel[] $notifications
     *
     * @return int[]
     */
    private function ids(array $notifications): array
    {
        return array_map(static fn(NotificationModel $notification) => $notification->getId(), $notifications);
    }
}
