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
use SP\Core\Acl\Acl;
use SP\Domain\Config\Ports\ConfigDataInterface;
use SP\Domain\Config\Ports\ConfigFileService;
use SP\Domain\Core\Acl\AclActionsInterface;
use SP\Domain\Core\Acl\AclInterface;
use SP\Domain\Core\Acl\ActionsInterface;
use SP\Domain\Core\Context\Context;
use SP\Domain\Core\Context\SessionContext;
use SP\Domain\User\Dtos\UserDto;
use SP\Domain\User\Models\ProfileData;
use SP\Tests\DatabaseIntegrationTestCase;

use function DI\autowire;
use function DI\get;
use function SP\Tests\getDbHandler;

/**
 * DB-backed HTTP characterization tests for Category, Client, Tag, CustomField, and ItemTrait:
 * - Hash=null duplicate-check bypass (`Client` persists normalized duplicate; `Category`/`Tag` hit DB `uk_*_01` -> HTTP 500 JSON; legacy fixture `Category` id=1 has MD5 hash so `'W.e.b'` persists before `'W_e_b'` collides)
 * - Missing try/catch on `Category\DeleteController` & `Client\DeleteController` returning HTTP 500 JSON on FK/not-found
 * - `Category\DeleteController` / `Client\DeleteController` batch delete with missing ID succeeds (`affectedNumRows > 0`)
 * - `Tag\DeleteController` succeeding on in-use tag via `AccountToTag` `ON DELETE CASCADE`
 * - `CustomField\SaveEditController` changing `moduleId` deletes old definition & cascades `CustomFieldData`
 * - `ItemTrait::updateCustomFieldsForItem()` calling `CustomFieldDataService::delete([$itemId], $moduleId)` on empty fields, which silently fails via `CustomFieldDataRepository::deleteBatch()` binding array `:itemIds` as `'Array'` (`0` rows deleted)
 */
#[Group('integration')]
final class VaultMetadataDbIntegrationTest extends DatabaseIntegrationTestCase
{
    #[Test]
    public function clientSaveEditPreservesRejectedStateAndPersistsAcceptedChangesAndAudit(): void
    {
        $pdo = getDbHandler()->getConnection();
        $definition = $pdo->prepare(
            "INSERT INTO CustomFieldDefinition (name, moduleId, typeId, isEncrypted) VALUES ('Synthetic client field', ?, 1, 0)"
        );
        $definition->execute([AclActionsInterface::CLIENT]);
        $definitionId = (int)$pdo->lastInsertId();
        $field = $pdo->prepare('INSERT INTO CustomFieldData (moduleId, itemId, definitionId, data) VALUES (?, 1, ?, ?)');
        $field->execute([AclActionsInterface::CLIENT, $definitionId, 'Original client field']);

        [$overrides] = $this->metadataWriteContext('edit.client');
        $readClients = static fn(): array => $pdo->query('SELECT * FROM Client ORDER BY id')
            ->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
        $readFields = static fn(): array => $pdo->query(
            'SELECT * FROM CustomFieldData ORDER BY moduleId, itemId, definitionId'
        )->fetchAll(PDO::FETCH_ASSOC);
        $readEvents = static fn(): array => $pdo->query(
            "SELECT id, action, userId, login, level, description FROM EventLog WHERE action = 'edit.client' ORDER BY id"
        )->fetchAll(PDO::FETCH_ASSOC);
        $clientsBefore = $readClients();
        $fieldsBefore = $readFields();
        $eventsBefore = $readEvents();
        $fields = ['description' => 'Updated client description', 'customfield' => [$definitionId => 'Updated client field']];
        $server = ['HTTP_ACCEPT' => 'application/json'];

        $rejected = $this->dispatch('post', 'client/saveEdit/1', [], ['name' => ''] + $fields, $overrides, $server);
        self::assertSame(400, $rejected['code']);
        self::assertSame(
            ['status' => 'ERROR', 'description' => 'A client name needed', 'data' => null],
            $this->decodeJson($rejected['body'])
        );
        self::assertSame($clientsBefore, $readClients());
        self::assertSame($fieldsBefore, $readFields());
        self::assertSame($eventsBefore, $readEvents());

        $accepted = $this->dispatch(
            'post',
            'client/saveEdit/1',
            [],
            ['name' => 'Synthetic Client Edit'] + $fields,
            $overrides,
            $server
        );
        self::assertSame(200, $accepted['code']);
        self::assertSame(
            ['status' => 'OK', 'description' => 'Client updated', 'data' => null],
            $this->decodeJson($accepted['body'])
        );
        $clientsAfter = $readClients();
        self::assertSame('Synthetic Client Edit', $clientsAfter[1]['name']);
        self::assertSame('Updated client description', $clientsAfter[1]['description']);
        self::assertSame(sha1('syntheticclientedit'), $clientsAfter[1]['hash']);
        unset($clientsBefore[1], $clientsAfter[1]);
        self::assertSame($clientsBefore, $clientsAfter);
        foreach ($fieldsBefore as &$storedField) {
            if ((int)$storedField['definitionId'] === $definitionId) {
                $storedField['data'] = 'Updated client field';
            }
        }
        unset($storedField);
        self::assertSame($fieldsBefore, $readFields());

        $eventsAfter = $readEvents();
        self::assertCount(count($eventsBefore) + 1, $eventsAfter);
        self::assertSame($eventsBefore, array_slice($eventsAfter, 0, count($eventsBefore)));
        $event = $eventsAfter[count($eventsBefore)];
        self::assertSame('edit.client', $event['action']);
        self::assertSame(1, (int)$event['userId']);
        self::assertSame('admin', $event['login']);
        self::assertSame('INFO', $event['level']);
        self::assertSame('Client updated' . PHP_EOL . 'Client: 1', $event['description']);
    }

    #[Test]
    public function clientSaveEditPersistsCheckedAndUncheckedGlobalCheckbox(): void
    {
        $readGlobal = fn(): string => (string)$this->fetchValue('SELECT isGlobal FROM Client WHERE id = 1');
        self::assertSame('0', $readGlobal());
        $fields = ['name' => 'Google', 'description' => 'Synthetic client description'];

        $checked = $this->dispatch('post', 'client/saveEdit/1', [], $fields + ['isglobal' => 'on']);
        $this->assertJsonOk($checked, 'Client updated');
        self::assertSame('1', $readGlobal(), 'A checked Global checkbox must be persisted');

        $unchecked = $this->dispatch('post', 'client/saveEdit/1', [], $fields);
        $this->assertJsonOk($unchecked, 'Client updated');
        self::assertSame('0', $readGlobal(), 'An omitted Global checkbox must clear the stored flag');
    }

    #[Test]
    public function clientSaveCreatePersistsClientAndAuditAndPreservesStateOnDuplicate(): void
    {
        $pdo = getDbHandler()->getConnection();
        $definition = $pdo->prepare(
            "INSERT INTO CustomFieldDefinition (name, moduleId, typeId, isEncrypted) VALUES ('Synthetic client field', ?, 1, 0)"
        );
        $definition->execute([AclActionsInterface::CLIENT]);
        $definitionId = (int)$pdo->lastInsertId();

        [$overrides] = $this->metadataWriteContext('create.client');
        $readClients = static fn(): array => $pdo->query('SELECT * FROM Client ORDER BY id')
            ->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
        $readFields = static fn(): array => $pdo->query(
            'SELECT * FROM CustomFieldData ORDER BY moduleId, itemId, definitionId'
        )->fetchAll(PDO::FETCH_ASSOC);
        $readEvents = static fn(): array => $pdo->query(
            "SELECT id, action, userId, login, level, description FROM EventLog WHERE action = 'create.client' ORDER BY id"
        )->fetchAll(PDO::FETCH_ASSOC);
        $clientsBefore = $readClients();
        $fieldsBefore = $readFields();
        $eventsBefore = $readEvents();
        $server = ['HTTP_ACCEPT' => 'application/json'];
        $created = $this->dispatch('post', 'client/saveCreate', [], [
            'name' => 'Synthetic Client Create',
            'description' => 'Synthetic client description',
            'isglobal' => 'on',
            'customfield' => [$definitionId => 'Synthetic client field value'],
        ], $overrides, $server);

        self::assertSame(200, $created['code']);
        self::assertSame(
            ['status' => 'OK', 'description' => 'Client added', 'data' => null],
            $this->decodeJson($created['body'])
        );
        $clientsAfter = $readClients();
        $newClients = array_diff_key($clientsAfter, $clientsBefore);
        self::assertCount(1, $newClients);
        self::assertSame($clientsBefore, array_intersect_key($clientsAfter, $clientsBefore));
        $clientId = array_key_first($newClients);
        $client = $newClients[$clientId];
        self::assertSame('Synthetic Client Create', $client['name']);
        self::assertSame('Synthetic client description', $client['description']);
        self::assertSame(sha1('syntheticclientcreate'), $client['hash']);
        self::assertSame('1', (string)$client['isGlobal']);

        $fieldsAfter = $readFields();
        $newFields = array_values(array_filter(
            $fieldsAfter,
            static fn(array $field): bool => (int)$field['definitionId'] === $definitionId
        ));
        self::assertCount(1, $newFields);
        self::assertSame(AclActionsInterface::CLIENT, (int)$newFields[0]['moduleId']);
        self::assertSame((int)$clientId, (int)$newFields[0]['itemId']);
        self::assertSame('Synthetic client field value', $newFields[0]['data']);
        self::assertSame($fieldsBefore, array_values(array_filter(
            $fieldsAfter,
            static fn(array $field): bool => (int)$field['definitionId'] !== $definitionId
        )));

        $eventsAfter = $readEvents();
        self::assertCount(count($eventsBefore) + 1, $eventsAfter);
        self::assertSame($eventsBefore, array_slice($eventsAfter, 0, count($eventsBefore)));
        $event = $eventsAfter[count($eventsBefore)];
        self::assertSame('create.client', $event['action']);
        self::assertSame(1, (int)$event['userId']);
        self::assertSame('admin', $event['login']);
        self::assertSame('INFO', $event['level']);
        self::assertSame('Client added' . PHP_EOL . 'Client: Synthetic Client Create', $event['description']);

        $rejected = $this->dispatch('post', 'client/saveCreate', [], [
            'name' => 'Synthetic Client Create',
            'description' => 'Rejected duplicate description',
            'customfield' => [$definitionId => 'Rejected duplicate field value'],
        ], $overrides, $server);

        self::assertSame(400, $rejected['code']);
        self::assertSame(
            ['status' => 'ERROR', 'description' => 'Duplicated client', 'data' => null],
            $this->decodeJson($rejected['body'])
        );
        self::assertSame($clientsAfter, $readClients());
        self::assertSame($fieldsAfter, $readFields());
        self::assertSame($eventsAfter, $readEvents());
    }

    #[Test]
    public function categoryDeletePersistsScopedAuditAndPreservesRejectedRows(): void
    {
        $this->assertMetadataDeleteContract('category', AclActionsInterface::CATEGORY, 'Categories deleted', 'delete.category');
    }

    #[Test]
    public function clientDeletePersistsScopedAuditAndPreservesRejectedRows(): void
    {
        $this->assertMetadataDeleteContract('client', AclActionsInterface::CLIENT, 'Clients deleted', 'delete.client.selection');
    }

    private function assertMetadataDeleteContract(string $route, int $moduleId, string $bulkMessage, string $bulkAction): void
    {
        $pdo = getDbHandler()->getConnection();
        $table = ucfirst($route);
        $rowAction = 'delete.' . $route;
        $rowMessage = $table . ' deleted';
        $insert = $pdo->prepare("INSERT INTO $table (name, description, hash) VALUES (?, '', ?)");
        $ids = [];
        foreach (['row', 'batch-a', 'batch-b'] as $label) {
            $insert->execute(['Synthetic ' . $label, 'synthetic-' . $label]);
            $ids[] = (int)$pdo->lastInsertId();
        }
        [$rowId, $firstBatchId, $secondBatchId] = $ids;
        $fieldDefinition = $pdo->prepare(
            "INSERT INTO CustomFieldDefinition (name, moduleId, typeId, isEncrypted) VALUES ('Synthetic field', ?, 1, 0)"
        );
        $fieldDefinition->execute([$moduleId]);
        $definitionId = (int)$pdo->lastInsertId();
        $field = $pdo->prepare('INSERT INTO CustomFieldData (moduleId, itemId, definitionId, data) VALUES (?, ?, ?, ?)');
        foreach ([1, ...$ids] as $id) {
            $field->execute([$moduleId, $id, $definitionId, 'synthetic-field']);
        }

        [$overrides, $unprivileged] = $this->metadataWriteContext($rowAction, $bulkAction);

        $auditQuery = $pdo->prepare('SELECT id, action, userId, login, level, description FROM EventLog WHERE action IN (?, ?) ORDER BY id');
        $audit = static function () use ($auditQuery, $rowAction, $bulkAction): array {
            $auditQuery->execute([$rowAction, $bulkAction]);
            return $auditQuery->fetchAll(PDO::FETCH_ASSOC);
        };
        $readItems = static fn() => $pdo->query("SELECT * FROM $table ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
        $readFields = static fn() => $pdo->query(
            'SELECT * FROM CustomFieldData ORDER BY moduleId, itemId, definitionId'
        )->fetchAll(PDO::FETCH_ASSOC);
        $readReferences = static fn() => [
            $pdo->query('SELECT id, categoryId, clientId FROM Account ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
            $pdo->query('SELECT id, categoryId, clientId FROM AccountHistory ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
        ];
        $auditBefore = $audit();
        $itemsBefore = $readItems();
        $fieldsBefore = $readFields();
        $referencesBefore = $readReferences();

        foreach ([
            [$route . '/delete/' . $rowId, []],
            [$route . '/delete', ['items' => [$firstBatchId, $secondBatchId]]],
        ] as [$path, $query]) {
            $result = $this->dispatch('get', $path, $query, [], $overrides + [Context::class => $unprivileged]);
            $this->assertMetadataDeleteResponse($result, 200, 'ERROR', "You don't have permission to do this operation");
            self::assertTrue(
                $itemsBefore === $readItems() && $fieldsBefore === $readFields() && $referencesBefore === $readReferences(),
                'Unauthorized deletion must preserve metadata, fields and account references'
            );
            self::assertTrue($auditBefore === $audit(), 'Unauthorized deletion must preserve deletion events');
        }

        // Fixture ID 1 is referenced by both live accounts and account history.
        foreach ([
            [$route . '/delete/1', []],
            [$route . '/delete', ['items' => [$firstBatchId, 1]]],
        ] as [$path, $query]) {
            $result = $this->dispatch('get', $path, $query, [], $overrides);
            $this->assertMetadataDeleteResponse($result, 500, 'ERROR', 'Integrity constraint');
            self::assertTrue(
                $itemsBefore === $readItems() && $fieldsBefore === $readFields() && $referencesBefore === $readReferences(),
                'Integrity rejection must preserve metadata, fields and account references'
            );
            self::assertTrue($auditBefore === $audit(), 'Integrity rejection must preserve deletion events');
        }

        $deletions = [
            [$route . '/delete/' . $rowId, [], [$rowId], $rowAction, $rowMessage, $rowMessage . PHP_EOL . $table . ': ' . $rowId],
            [$route . '/delete', ['items' => [$firstBatchId, $secondBatchId]], [$firstBatchId, $secondBatchId], $bulkAction, $bulkMessage, $bulkMessage],
        ];
        foreach ($deletions as [$path, $query, $deletedIds, $action, $message, $description]) {
            $result = $this->dispatch('get', $path, $query, [], $overrides);
            $this->assertMetadataDeleteResponse($result, 200, 'OK', $message);
            $itemsBefore = array_values(array_filter(
                $itemsBefore,
                static fn(array $row): bool => !in_array((int)$row['id'], $deletedIds, true)
            ));
            $fieldsBefore = array_values(array_filter(
                $fieldsBefore,
                static fn(array $row): bool => (int)$row['moduleId'] !== $moduleId
                    || !in_array((int)$row['itemId'], $deletedIds, true)
            ));
            self::assertTrue(
                $itemsBefore === $readItems() && $fieldsBefore === $readFields() && $referencesBefore === $readReferences(),
                'Successful deletion must remove only the requested metadata and its custom fields'
            );

            $events = $audit();
            self::assertCount(count($auditBefore) + 1, $events);
            self::assertTrue($auditBefore === array_slice($events, 0, count($auditBefore)), 'Existing audit events must be preserved');
            $event = $events[count($auditBefore)];
            self::assertTrue(
                $event['action'] === $action && (int)$event['userId'] === 1 && $event['login'] === 'admin'
                    && $event['level'] === 'INFO' && $event['description'] === $description,
                'Deletion audit must identify the actor and use the expected row or aggregate event'
            );
            $auditBefore = $events;
        }
    }

    #[Test]
    public function tagSaveCreatePersistsTagAndAuditAndPreservesRejectedState(): void
    {
        $pdo = getDbHandler()->getConnection();
        [$overrides] = $this->metadataWriteContext('create.tag');
        $readTags = static fn(): array => $pdo->query('SELECT * FROM Tag ORDER BY id')
            ->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
        $readLinks = static fn(): array => $pdo->query('SELECT * FROM AccountToTag ORDER BY accountId, tagId')
            ->fetchAll(PDO::FETCH_ASSOC);
        $readEvents = static fn(): array => $pdo->query(
            "SELECT id, action, userId, login, level, description FROM EventLog WHERE action = 'create.tag' ORDER BY id"
        )->fetchAll(PDO::FETCH_ASSOC);
        $tagsBefore = $readTags();
        $linksBefore = $readLinks();
        $eventsBefore = $readEvents();
        $server = ['HTTP_ACCEPT' => 'application/json'];

        $name = 'Synthetic Tag Create';
        $created = $this->dispatch('post', 'tag/saveCreate', [], ['name' => $name], $overrides, $server);
        self::assertSame(200, $created['code']);
        self::assertSame(
            ['status' => 'OK', 'description' => 'Tag added', 'data' => null],
            $this->decodeJson($created['body'])
        );
        $tagsAfter = $readTags();
        $newTags = array_diff_key($tagsAfter, $tagsBefore);
        self::assertCount(1, $newTags);
        self::assertSame($tagsBefore, array_intersect_key($tagsAfter, $tagsBefore));
        $newId = array_key_first($newTags);
        self::assertSame($name, $newTags[$newId]['name']);
        self::assertSame(sha1('synthetictagcreate'), $newTags[$newId]['hash']);
        self::assertSame($linksBefore, $readLinks());

        $eventsAfter = $readEvents();
        self::assertCount(count($eventsBefore) + 1, $eventsAfter);
        self::assertSame($eventsBefore, array_slice($eventsAfter, 0, count($eventsBefore)));
        $event = $eventsAfter[count($eventsBefore)];
        self::assertSame('create.tag', $event['action']);
        self::assertSame(1, (int)$event['userId']);
        self::assertSame('admin', $event['login']);
        self::assertSame('INFO', $event['level']);
        self::assertSame(implode(PHP_EOL, ['Tag added', 'Name: ' . $name, 'ID: ' . $newId]), $event['description']);

        foreach ([
            ['', 'A tag name is needed'],
            [$name, 'Duplicated tag'],
            ['Synthetic.Tag.Create', 'Integrity constraint'],
        ] as [$rejectedName, $description]) {
            $rejected = $this->dispatch('post', 'tag/saveCreate', [], ['name' => $rejectedName], $overrides, $server);
            self::assertSame(200, $rejected['code']);
            $response = $this->decodeJson($rejected['body']);
            self::assertSame('ERROR', $response['status']);
            self::assertSame($description, $response['description']);
            self::assertSame($tagsAfter, $readTags());
            self::assertSame($linksBefore, $readLinks());
            self::assertSame($eventsAfter, $readEvents());
        }
    }

    #[Test]
    public function tagSaveEditPersistsRenameAndAuditAndPreservesRejectedState(): void
    {
        $pdo = getDbHandler()->getConnection();
        [$overrides] = $this->metadataWriteContext('edit.tag');
        $readTags = static fn(): array => $pdo->query('SELECT * FROM Tag ORDER BY id')
            ->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
        $readLinks = static fn(): array => $pdo->query('SELECT * FROM AccountToTag ORDER BY accountId, tagId')
            ->fetchAll(PDO::FETCH_ASSOC);
        $readEvents = static fn(): array => $pdo->query(
            "SELECT id, action, userId, login, level, description FROM EventLog WHERE action = 'edit.tag' ORDER BY id"
        )->fetchAll(PDO::FETCH_ASSOC);
        $tagsBefore = $readTags();
        $linksBefore = $readLinks();
        $eventsBefore = $readEvents();
        $server = ['HTTP_ACCEPT' => 'application/json'];

        foreach ([
            ['', 'A tag name is needed'],
            [$tagsBefore[2]['name'], 'Duplicated tag'],
        ] as [$name, $description]) {
            $rejected = $this->dispatch('post', 'tag/saveEdit/1', [], ['name' => $name], $overrides, $server);
            self::assertSame(200, $rejected['code']);
            self::assertSame(
                ['status' => 'ERROR', 'description' => $description, 'data' => null],
                $this->decodeJson($rejected['body'])
            );
            self::assertSame($tagsBefore, $readTags());
            self::assertSame($linksBefore, $readLinks());
            self::assertSame($eventsBefore, $readEvents());
        }

        $name = 'Synthetic Tag Edit';
        $accepted = $this->dispatch('post', 'tag/saveEdit/1', [], ['name' => $name], $overrides, $server);
        self::assertSame(200, $accepted['code']);
        self::assertSame(
            ['status' => 'OK', 'description' => 'Tag updated', 'data' => null],
            $this->decodeJson($accepted['body'])
        );
        $expectedTags = $tagsBefore;
        $expectedTags[1]['name'] = $name;
        $expectedTags[1]['hash'] = sha1('synthetictagedit');
        self::assertSame($expectedTags, $readTags());
        self::assertSame($linksBefore, $readLinks());

        $eventsAfter = $readEvents();
        self::assertCount(count($eventsBefore) + 1, $eventsAfter);
        self::assertSame($eventsBefore, array_slice($eventsAfter, 0, count($eventsBefore)));
        $event = $eventsAfter[count($eventsBefore)];
        self::assertSame('edit.tag', $event['action']);
        self::assertSame(1, (int)$event['userId']);
        self::assertSame('admin', $event['login']);
        self::assertSame('INFO', $event['level']);
        self::assertSame(
            implode(PHP_EOL, ['Tag updated', 'Name: Synthetic Tag Edit', 'ID: 1']),
            $event['description']
        );
    }

    #[Test]
    public function tagDeleteGetPreservesRejectedRowsAndAuditsSuccess(): void
    {
        $pdo = getDbHandler()->getConnection();
        $insert = $pdo->prepare('INSERT INTO Tag (name, hash) VALUES (?, ?)');
        $link = $pdo->prepare('INSERT INTO AccountToTag (accountId, tagId) VALUES (1, ?)');
        $pdo->exec(
            "INSERT INTO CustomFieldDefinition (name, moduleId, typeId, isEncrypted) VALUES ('Synthetic tag field', "
            . AclActionsInterface::TAG . ', 1, 0)'
        );
        $definitionId = (int)$pdo->lastInsertId();
        $field = $pdo->prepare('INSERT INTO CustomFieldData (moduleId, itemId, definitionId, data) VALUES (?, ?, ?, ?)');
        $ids = [];
        foreach (['row', 'batch-a', 'batch-b'] as $label) {
            $insert->execute(['Synthetic tag ' . $label, 'synthetic-tag-' . $label]);
            $id = (int)$pdo->lastInsertId();
            $ids[] = $id;
            $link->execute([$id]);
            $field->execute([AclActionsInterface::TAG, $id, $definitionId, 'synthetic-tag-value']);
        }

        $this->assertCascadingDeleteContract(
            $pdo,
            'tag',
            $ids,
            'Tag removed',
            'Tags deleted',
            'Tag not found',
            'Error while removing the tags',
            'Tag removed' . PHP_EOL . 'ID: ' . $ids[0],
            ['Tag' => 'id', 'AccountToTag' => 'tagId', 'CustomFieldData' => 'itemId']
        );
    }

    #[Test]
    public function customFieldDeleteGetPreservesRejectedRowsAndAuditsSuccess(): void
    {
        $pdo = getDbHandler()->getConnection();
        $definition = $pdo->prepare(
            'INSERT INTO CustomFieldDefinition (name, moduleId, typeId, isEncrypted) VALUES (?, ?, 1, 0)'
        );
        $field = $pdo->prepare('INSERT INTO CustomFieldData (moduleId, itemId, definitionId, data) VALUES (?, ?, ?, ?)');
        $ids = [];
        foreach (['row', 'batch-a', 'batch-b'] as $label) {
            $definition->execute(['Synthetic account field ' . $label, AclActionsInterface::ACCOUNT]);
            $id = (int)$pdo->lastInsertId();
            $ids[] = $id;
            $field->execute([AclActionsInterface::ACCOUNT, 1, $id, 'synthetic-account-field']);
            $field->execute([AclActionsInterface::ACCOUNT, 2, $id, 'synthetic-account-field']);
        }

        $this->assertCascadingDeleteContract(
            $pdo,
            'customField',
            $ids,
            'Field deleted',
            'Fields deleted',
            'Field not found',
            'Error while deleting the fields',
            null,
            ['CustomFieldDefinition' => 'id', 'CustomFieldData' => 'definitionId']
        );
    }

    /**
     * @param list<int> $ids
     * @param array<string, string> $cascadeColumns
     */
    private function assertCascadingDeleteContract(
        PDO $pdo,
        string $route,
        array $ids,
        string $rowMessage,
        string $selectionMessage,
        string $missingMessage,
        string $missingSelectionMessage,
        ?string $rowAuditDescription,
        array $cascadeColumns
    ): void {
        $rowAction = 'delete.' . $route;
        $selectionAction = $rowAction . '.selection';
        [$overrides, $unprivileged] = $this->metadataWriteContext($rowAction, $selectionAction);
        $anonymous = self::createConfiguredStub(SessionContext::class, ['getUserData' => new UserDto()]);
        $incomplete = self::createConfiguredStub(SessionContext::class, [
            'isLoggedIn' => true,
            'getUserData' => $this->getUserDataDto(),
            'getUserProfile' => $this->getUserProfile(),
        ]);

        $auditQuery = $pdo->prepare('SELECT id, action, userId, login, level, description FROM EventLog WHERE action IN (?, ?) ORDER BY id');
        $readAudit = static function () use ($auditQuery, $rowAction, $selectionAction): array {
            $auditQuery->execute([$rowAction, $selectionAction]);
            return $auditQuery->fetchAll(PDO::FETCH_ASSOC);
        };
        $readState = static fn() => [
            'Tag' => $pdo->query('SELECT * FROM Tag ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
            'AccountToTag' => $pdo->query('SELECT * FROM AccountToTag ORDER BY accountId, tagId')->fetchAll(PDO::FETCH_ASSOC),
            'CustomFieldDefinition' => $pdo->query('SELECT * FROM CustomFieldDefinition ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
            'CustomFieldData' => $pdo->query('SELECT * FROM CustomFieldData ORDER BY moduleId, itemId, definitionId')->fetchAll(PDO::FETCH_ASSOC),
            'Account' => $pdo->query('SELECT id FROM Account ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
        ];
        $auditBefore = $readAudit();
        $stateBefore = $readState();
        $jsonRequest = ['HTTP_ACCEPT' => 'application/json'];
        [$rowId, $firstBatchId, $secondBatchId] = $ids;
        $routes = [
            [$route . '/delete/' . $rowId, []],
            [$route . '/delete', ['items' => [$firstBatchId, $secondBatchId]]],
        ];

        foreach ($routes as [$path, $query]) {
            $result = $this->dispatch('get', $path, $query, [], $overrides + [Context::class => $unprivileged], $jsonRequest);
            $this->assertMetadataDeleteResponse($result, 200, 'ERROR', "You don't have permission to do this operation");
            self::assertTrue($stateBefore === $readState() && $auditBefore === $readAudit(), 'ACL denial must preserve rows and deletion events');
            foreach ([$anonymous, $incomplete] as $context) {
                $result = $this->dispatch('get', $path, $query, [], $overrides + [Context::class => $context], $jsonRequest);
                self::assertSame(200, $result['code']);
                self::assertTrue(
                    json_decode($result['body'], true) === [
                        'status' => 10, 'description' => 'Session not started or timed out', 'data' => [], 'messages' => [],
                    ],
                    'Invalid session must return the session-timeout envelope'
                );
                self::assertTrue($stateBefore === $readState() && $auditBefore === $readAudit(), 'Session rejection must preserve rows and deletion events');
            }
        }

        $missingIds = [900001, 900002];
        foreach ([
            [$route . '/delete/' . $missingIds[0], [], $missingMessage],
            [$route . '/delete', ['items' => $missingIds], $missingSelectionMessage],
        ] as [$path, $query, $description]) {
            $result = $this->dispatch('get', $path, $query, [], $overrides, $jsonRequest);
            $this->assertMetadataDeleteResponse($result, 200, 'ERROR', $description);
            self::assertTrue($stateBefore === $readState() && $auditBefore === $readAudit(), 'Missing-target rejection must preserve rows and deletion events');
        }

        foreach ([
            [$routes[0], [$rowId], $rowAction, $rowMessage, $rowAuditDescription],
            [$routes[1], [$firstBatchId, $secondBatchId], $selectionAction, $selectionMessage, $selectionMessage],
        ] as [[$path, $query], $deletedIds, $action, $message, $description]) {
            $result = $this->dispatch('get', $path, $query, [], $overrides, $jsonRequest);
            $this->assertMetadataDeleteResponse($result, 200, 'OK', $message);
            foreach ($cascadeColumns as $table => $column) {
                $stateBefore[$table] = array_values(array_filter(
                    $stateBefore[$table],
                    static fn(array $row): bool => !in_array((int)$row[$column], $deletedIds, true)
                        || ($table === 'CustomFieldData' && $route === 'tag' && (int)$row['moduleId'] !== AclActionsInterface::TAG)
                ));
            }
            self::assertTrue($stateBefore === $readState(), 'Successful deletion must remove only the requested rows and their dependents');
            $events = $readAudit();
            self::assertCount(count($auditBefore) + 1, $events);
            self::assertTrue($auditBefore === array_slice($events, 0, count($auditBefore)), 'Existing audit events must be preserved');
            $event = $events[count($auditBefore)];
            self::assertTrue(
                $event['action'] === $action && (int)$event['userId'] === 1 && $event['login'] === 'admin'
                    && $event['level'] === 'INFO' && $event['description'] === $description,
                'Deletion audit must record the expected action, actor and description'
            );
            $auditBefore = $events;
        }
    }

    private function metadataWriteContext(string ...$actions): array
    {
        $config = self::createConfiguredStub(ConfigDataInterface::class, array_merge($this->getConfigData(), [
            'isLogEnabled' => true,
            'getLogEvents' => array_values(array_unique($actions)),
        ]));
        $configFile = $this->createStub(ConfigFileService::class);
        $configFile->method('getConfigData')->willReturn($config);
        $overrides = [
            ConfigDataInterface::class => $config,
            ConfigFileService::class => $configFile,
            AclInterface::class => autowire(Acl::class)->constructorParameter('actions', get(ActionsInterface::class)),
        ];
        $unprivileged = self::createConfiguredStub(SessionContext::class, [
            'isLoggedIn' => true,
            'getAuthCompleted' => true,
            'getUserData' => $this->getUserDataDto()->mutate(['isAdminApp' => false, 'isAdminAcc' => false]),
            'getUserProfile' => new ProfileData(),
        ]);

        return [$overrides, $unprivileged];
    }

    private function assertMetadataDeleteResponse(array $result, int $code, string $status, string $description): void
    {
        self::assertSame($code, $result['code']);
        self::assertTrue(
            json_decode($result['body'], true) === ['status' => $status, 'description' => $description, 'data' => null],
            'GET deletion must return the expected response envelope'
        );
    }

    #[Test]
    public function normalizedDuplicatesBypassFormHashCheckWithClientPersistingAndCategoryTagThrowing500(): void
    {
        $pdo = getDbHandler()->getConnection();

        // 1. Client has non-unique KEY uk_Client_01 (hash).
        $dupClient = $this->dispatch('post', 'client/saveCreate', [], [
            'name' => 'G.o.o.g.l.e',
            'description' => 'Normalized collision with Google (id=1)',
        ]);

        $this->assertJsonOk($dupClient, 'Client added');
        self::assertSame(
            2,
            (int)$pdo->query("SELECT COUNT(*) FROM Client WHERE name IN ('Google', 'G.o.o.g.l.e')")->fetchColumn()
        );
        self::assertSame(
            '0',
            (string)$this->fetchValue("SELECT isGlobal FROM Client WHERE name = 'G.o.o.g.l.e'")
        );

        // 2. Fixture Category id=1 ('Web') stores a legacy 32-char MD5 hash, whereas makeItemHash() computes 40-char SHA-1.
        // Thus 'W.e.b' persists first, then 'W_e_b' bypasses checkDuplicatedOnAdd() (hash=null) and hits uk_Category_01 -> 500 JSON.
        $definition = $pdo->prepare(
            "INSERT INTO CustomFieldDefinition (name, moduleId, typeId, isEncrypted) VALUES ('Synthetic category field', ?, 1, 0)"
        );
        $definition->execute([AclActionsInterface::CATEGORY]);
        $definitionId = (int)$pdo->lastInsertId();
        [$overrides] = $this->metadataWriteContext('create.category');
        $server = ['HTTP_ACCEPT' => 'application/json'];

        $readCategories = static fn(): array => $pdo->query('SELECT * FROM Category ORDER BY id')
            ->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
        $readFields = static fn(): array => $pdo->query(
            'SELECT * FROM CustomFieldData ORDER BY moduleId, itemId, definitionId'
        )->fetchAll(PDO::FETCH_ASSOC);
        $readEvents = static fn(): array => $pdo->query(
            "SELECT id, action, userId, login, level, description FROM EventLog WHERE action = 'create.category' ORDER BY id"
        )->fetchAll(PDO::FETCH_ASSOC);
        $categoriesBefore = $readCategories();
        $fieldsBefore = $readFields();
        $eventsBefore = $readEvents();

        $description = 'Synthetic category with the normalized Web hash';
        $firstWebNormalized = $this->dispatch('post', 'category/saveCreate', [], [
            'name' => 'W.e.b',
            'description' => $description,
            'customfield' => [$definitionId => 'Synthetic category field value'],
        ], $overrides, $server);
        $this->assertJsonOk($firstWebNormalized, 'Category added');

        $categoriesAfter = $readCategories();
        $newCategories = array_diff_key($categoriesAfter, $categoriesBefore);
        self::assertCount(1, $newCategories);
        self::assertSame($categoriesBefore, array_intersect_key($categoriesAfter, $categoriesBefore));
        $categoryId = array_key_first($newCategories);
        self::assertSame(
            ['name' => 'W.e.b', 'description' => $description, 'hash' => sha1('web')],
            $newCategories[$categoryId]
        );

        $fieldsAfter = $readFields();
        $newFields = array_values(array_filter(
            $fieldsAfter,
            static fn(array $field): bool => (int)$field['definitionId'] === $definitionId
        ));
        self::assertCount(1, $newFields);
        self::assertSame(AclActionsInterface::CATEGORY, (int)$newFields[0]['moduleId']);
        self::assertSame((int)$categoryId, (int)$newFields[0]['itemId']);
        self::assertSame('Synthetic category field value', $newFields[0]['data']);
        self::assertSame($fieldsBefore, array_values(array_filter(
            $fieldsAfter,
            static fn(array $field): bool => (int)$field['definitionId'] !== $definitionId
        )));

        $eventsAfter = $readEvents();
        self::assertCount(count($eventsBefore) + 1, $eventsAfter);
        self::assertSame($eventsBefore, array_slice($eventsAfter, 0, count($eventsBefore)));
        $event = $eventsAfter[count($eventsBefore)];
        self::assertSame('create.category', $event['action']);
        self::assertSame(1, (int)$event['userId']);
        self::assertSame('admin', $event['login']);
        self::assertSame('INFO', $event['level']);
        self::assertSame('Category added' . PHP_EOL . 'Category: W.e.b', $event['description']);

        $dupCat = $this->dispatch('post', 'category/saveCreate', [], [
            'name' => 'W_e_b',
            'description' => 'Normalized SHA-1 collision with W.e.b',
            'customfield' => [$definitionId => 'Rejected category field value'],
        ], $overrides, $server);
        self::assertSame(500, $dupCat['code']);
        $dupCatJson = $this->decodeJson($dupCat['body']);
        self::assertSame('ERROR', $dupCatJson['status']);
        self::assertSame('Integrity constraint', $dupCatJson['description']);
        self::assertSame($categoriesAfter, $readCategories());
        self::assertSame($fieldsAfter, $readFields());
        self::assertSame($eventsAfter, $readEvents());

        // 3. Fixture Tag id=1 ('www') also stores legacy 32-char MD5 hash; 'w.w.w' persists first, then 'w_w_w' hits uk_Tag_01
        // and Tag\SaveCreateController catches SPException -> 200 JSON ERROR
        $firstTagNormalized = $this->dispatch('post', 'tag/saveCreate', [], [
            'name' => 'w.w.w',
        ]);
        $this->assertJsonOk($firstTagNormalized, 'Tag added');

        $dupTag = $this->dispatch('post', 'tag/saveCreate', [], [
            'name' => 'w_w_w',
        ]);
        self::assertSame(200, $dupTag['code']);
        $dupTagJson = $this->decodeJson($dupTag['body']);
        self::assertSame('ERROR', $dupTagJson['status']);
        self::assertSame('Integrity constraint', $dupTagJson['description']);
    }

    #[Test]
    public function categoryAndClientDeleteControllersBubble500OnFkOrMissingIdWhereasInUseTagCascades(): void
    {
        $pdo = getDbHandler()->getConnection();

        // Category 1 ('Web') is referenced by Account 1 & 2; DeleteController bubbles ConstraintException -> 500 JSON
        $inUseCat = $this->dispatch('post', 'category/delete/1');
        self::assertSame(500, $inUseCat['code']);
        $inUseCatJson = $this->decodeJson($inUseCat['body']);
        self::assertSame('ERROR', $inUseCatJson['status']);
        self::assertSame('Integrity constraint', $inUseCatJson['description']);

        // Missing Client id=9999 -> NoSuchItemException bubbles -> 500 JSON
        $missingClient = $this->dispatch('post', 'client/delete/9999');
        self::assertSame(500, $missingClient['code']);
        $missingClientJson = $this->decodeJson($missingClient['body']);
        self::assertSame('ERROR', $missingClientJson['status']);
        self::assertSame('Client not found', $missingClientJson['description']);

        // Tag 1 ('www') is referenced by AccountToTag (1,1) and (2,1), yet ON DELETE CASCADE removes both
        $delTag = $this->dispatch('post', 'tag/delete/1');
        $this->assertJsonOk($delTag, 'Tag removed');
        self::assertFalse($pdo->query('SELECT id FROM Tag WHERE id = 1')->fetchColumn());
        self::assertSame(0, (int)$pdo->query('SELECT COUNT(*) FROM AccountToTag WHERE tagId = 1')->fetchColumn());
    }

    #[Test]
    public function batchDeleteWithMissingIdsDeletesUnusedRowsWithoutDetectingPartialMismatch(): void
    {
        $pdo = getDbHandler()->getConnection();

        // Category 3 ('SSH') is unused (Categories 1 & 2 are referenced by Accounts); items=[3, 9999] deletes id=3 and returns 200 OK
        $mixedCat = $this->dispatch('post', 'category/delete', [], ['items' => ['3', '9999']]);
        $this->assertJsonOk($mixedCat, 'Categories deleted');
        self::assertFalse($pdo->query('SELECT id FROM Category WHERE id = 3')->fetchColumn());

        // Client 4 ('Amazon') is unused; items=[4, 9999] deletes id=4 and returns 200 OK
        $mixedClient = $this->dispatch('post', 'client/delete', [], ['items' => ['4', '9999']]);
        $this->assertJsonOk($mixedClient, 'Clients deleted');
        self::assertFalse($pdo->query('SELECT id FROM Client WHERE id = 4')->fetchColumn());
    }

    #[Test]
    public function customFieldModuleChangeReplacesDefinitionIdAndCascadesExistingData(): void
    {
        $pdo = getDbHandler()->getConnection();
        [$overrides] = $this->metadataWriteContext('edit.customField');
        $readDefinitions = static fn(): array => $pdo->query('SELECT * FROM CustomFieldDefinition ORDER BY id')
            ->fetchAll(PDO::FETCH_ASSOC);
        $readValues = static fn(): array => $pdo->query(
            'SELECT * FROM CustomFieldData ORDER BY moduleId, itemId, definitionId'
        )->fetchAll(PDO::FETCH_ASSOC);
        $readAudit = static fn(): array => $pdo->query(
            "SELECT id, action, userId, login, level, description FROM EventLog WHERE action = 'edit.customField' ORDER BY id"
        )->fetchAll(PDO::FETCH_ASSOC);

        // Fixture CustomFieldDefinition id=2 ('RSA') has moduleId=101 (CATEGORY) and CustomFieldData (101, 1, 2)
        self::assertSame(
            1,
            (int)$pdo->query('SELECT COUNT(*) FROM CustomFieldData WHERE moduleId = 101 AND itemId = 1 AND definitionId = 2')->fetchColumn()
        );

        $definitionsBefore = $readDefinitions();
        $valuesBefore = $readValues();
        $auditBefore = $readAudit();
        $route = 'customField/saveEdit/2';
        $fields = [
            'type' => 2,
            'module' => AclActionsInterface::ACCOUNT,
            'help' => 'Moved to accounts',
        ];
        $server = ['HTTP_ACCEPT' => 'application/json'];

        $rejected = $this->dispatch('post', $route, [], ['name' => ''] + $fields, $overrides, $server);
        self::assertSame(200, $rejected['code']);
        self::assertSame(
            ['status' => 'ERROR', 'description' => 'Field name not set', 'data' => null],
            $this->decodeJson($rejected['body'])
        );
        self::assertSame($definitionsBefore, $readDefinitions());
        self::assertSame($valuesBefore, $readValues());
        self::assertSame($auditBefore, $readAudit());

        $name = 'RSA Moved';
        $result = $this->dispatch('post', $route, [], ['name' => $name] + $fields, $overrides, $server);
        $this->assertJsonOk($result, 'Field updated');

        self::assertFalse($pdo->query('SELECT id FROM CustomFieldDefinition WHERE id = 2')->fetchColumn());
        self::assertSame(
            0,
            (int)$pdo->query('SELECT COUNT(*) FROM CustomFieldData WHERE definitionId = 2')->fetchColumn()
        );
        self::assertSame(
            AclActionsInterface::ACCOUNT,
            (int)$this->fetchValue("SELECT moduleId FROM CustomFieldDefinition WHERE name = 'RSA Moved'")
        );

        $auditAfter = $readAudit();
        self::assertCount(count($auditBefore) + 1, $auditAfter);
        self::assertSame($auditBefore, array_slice($auditAfter, 0, count($auditBefore)));
        $event = $auditAfter[count($auditBefore)];
        self::assertSame('edit.customField', $event['action']);
        self::assertSame(1, (int)$event['userId']);
        self::assertSame('admin', $event['login']);
        self::assertSame('INFO', $event['level']);
        self::assertSame('Field updated' . PHP_EOL . 'Field: ' . $name, $event['description']);
    }

    /**
     * ItemTrait::updateCustomFieldsForItem() calls CustomFieldDataService::delete([$itemId], $moduleId)
     * whenever any submitted custom field is empty, and CustomFieldDataRepository::deleteBatch() binds
     * scalar `:itemId` without PHP Warning (`Array to string conversion`) while preserving `'keep-this-value'`.
     */
    #[Test]
    public function emptyCustomFieldInCategorySaveEditDoesNotEmitWarningAndPreservesOtherField(): void
    {
        $pdo = getDbHandler()->getConnection();

        $warningSeen = false;
        set_error_handler(static function (int $severity, string $message) use (&$warningSeen): bool {
            if ($severity === E_WARNING && str_contains($message, 'Array to string conversion')) {
                $warningSeen = true;
                return true;
            }
            return false;
        });

        try {
            $result = $this->dispatch('post', 'category/saveEdit/1', [], [
                'name' => 'Web',
                'description' => 'Web sites',
                'customfield' => [
                    '2' => 'keep-this-value',
                    '3' => '',
                ],
            ]);
        } finally {
            restore_error_handler();
        }

        $this->assertJsonOk($result, 'Category updated');
        self::assertFalse($warningSeen);
        self::assertSame(
            'keep-this-value',
            $this->fetchValue('SELECT data FROM CustomFieldData WHERE moduleId = 101 AND itemId = 1 AND definitionId = 2')
        );
    }

    #[Test]
    public function customFieldSaveCreatePreservesRejectedStateAndPersistsDefinitionAndAudit(): void
    {
        $pdo = getDbHandler()->getConnection();
        [$overrides] = $this->metadataWriteContext('create.customField');
        $readDefinitions = static fn(): array => $pdo->query(
            'SELECT id, name, moduleId, required, help, showInList, typeId, isEncrypted FROM CustomFieldDefinition ORDER BY id'
        )->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
        $readValues = static fn(): array => $pdo->query(
            'SELECT * FROM CustomFieldData ORDER BY moduleId, itemId, definitionId'
        )->fetchAll(PDO::FETCH_ASSOC);
        $readAudit = static fn(): array => $pdo->query(
            "SELECT id, action, userId, login, level, description FROM EventLog WHERE action = 'create.customField' ORDER BY id"
        )->fetchAll(PDO::FETCH_ASSOC);
        $definitionsBefore = $readDefinitions();
        $valuesBefore = $readValues();
        $auditBefore = $readAudit();

        $name = 'Synthetic custom field';
        $help = 'Synthetic field instructions';
        $fields = [
            'module' => AclActionsInterface::CATEGORY,
            'type' => 1,
            'help' => $help,
            'required' => '1',
            'encrypted' => '1',
        ];
        $server = ['HTTP_ACCEPT' => 'application/json'];
        $route = 'customField/saveCreate';

        $rejected = $this->dispatch('post', $route, [], ['name' => ''] + $fields, $overrides, $server);
        self::assertSame(200, $rejected['code']);
        self::assertSame(
            ['status' => 'ERROR', 'description' => 'Field name not set', 'data' => null],
            $this->decodeJson($rejected['body'])
        );
        self::assertSame($definitionsBefore, $readDefinitions());
        self::assertSame($valuesBefore, $readValues());
        self::assertSame($auditBefore, $readAudit());

        $accepted = $this->dispatch('post', $route, [], ['name' => $name] + $fields, $overrides, $server);
        $this->assertJsonOk($accepted, 'Field added');

        $definitionsAfter = $readDefinitions();
        $newDefinitions = array_diff_key($definitionsAfter, $definitionsBefore);
        self::assertCount(1, $newDefinitions);
        self::assertSame($definitionsBefore, array_intersect_key($definitionsAfter, $definitionsBefore));
        self::assertSame(
            [
                'name' => $name,
                'moduleId' => AclActionsInterface::CATEGORY,
                'required' => 1,
                'help' => $help,
                'showInList' => null,
                'typeId' => 1,
                'isEncrypted' => 1,
            ],
            reset($newDefinitions)
        );
        self::assertSame($valuesBefore, $readValues());

        $auditAfter = $readAudit();
        self::assertCount(count($auditBefore) + 1, $auditAfter);
        self::assertSame($auditBefore, array_slice($auditAfter, 0, count($auditBefore)));
        $event = $auditAfter[count($auditBefore)];
        self::assertSame('create.customField', $event['action']);
        self::assertSame(1, (int)$event['userId']);
        self::assertSame('admin', $event['login']);
        self::assertSame('INFO', $event['level']);
        self::assertSame('Field added' . PHP_EOL . 'Field: ' . $name, $event['description']);
    }

    #[Test]
    public function customFieldSameModuleEditUpdatesDefinitionAndPreservesStoredValues(): void
    {
        $pdo = getDbHandler()->getConnection();
        $module = AclActionsInterface::CATEGORY;
        $definition = $pdo->prepare(
            "INSERT INTO CustomFieldDefinition (name, moduleId, required, typeId, isEncrypted)
             VALUES ('Synthetic field before edit', ?, 0, 2, 0)"
        );
        $definition->execute([$module]);
        $id = (int)$pdo->lastInsertId();
        $value = $pdo->prepare('INSERT INTO CustomFieldData (moduleId, itemId, definitionId, data) VALUES (?, 1, ?, ?)');
        $value->execute([$module, $id, 'Synthetic stored field value']);

        $readDefinitions = static fn(): array => $pdo->query('SELECT * FROM CustomFieldDefinition ORDER BY id')
            ->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
        $readValues = static fn(): array => $pdo->query(
            'SELECT * FROM CustomFieldData ORDER BY moduleId, itemId, definitionId'
        )->fetchAll(PDO::FETCH_ASSOC);
        $expectedDefinitions = $readDefinitions();
        $valuesBefore = $readValues();
        $name = 'Synthetic field after edit';
        $help = 'Updated synthetic field help';
        $expectedDefinitions[$id] = array_replace($expectedDefinitions[$id], [
            'name' => $name, 'help' => $help, 'typeId' => 1, 'required' => 1,
        ]);

        [$overrides] = $this->metadataWriteContext('edit.customField');
        $result = $this->dispatch(
            'post',
            'customField/saveEdit/' . $id,
            [],
            ['name' => $name, 'help' => $help, 'module' => $module, 'type' => 1, 'required' => '1'],
            $overrides,
            ['HTTP_ACCEPT' => 'application/json']
        );
        self::assertSame(200, $result['code']);
        self::assertSame(
            ['status' => 'OK', 'description' => 'Field updated', 'data' => null],
            $this->decodeJson($result['body'])
        );
        self::assertSame($expectedDefinitions, $readDefinitions());
        self::assertSame($valuesBefore, $readValues());
    }
}
