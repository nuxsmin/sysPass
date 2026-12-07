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

namespace SP\Tests\Modules\Web\Controllers\Account;

use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use SP\Core\Acl\Acl;
use SP\Domain\Account\Adapters\AccountPermission;
use SP\Domain\Account\Dtos\AccountCacheDto;
use SP\Domain\Account\Models\AccountItem;
use SP\Domain\Account\Ports\AccountAclService;
use SP\Domain\Account\Services\AccountAcl;
use SP\Domain\Common\Adapters\Serde;
use SP\Domain\Config\Ports\ConfigDataInterface;
use SP\Domain\Config\Ports\ConfigFileService;
use SP\Domain\Core\Acl\AclInterface;
use SP\Domain\Core\Acl\ActionsInterface;
use SP\Domain\Core\Context\Context;
use SP\Domain\Core\Context\SessionContext;
use SP\Domain\Core\Crypt\Crypt;
use SP\Domain\Core\Crypt\Vault;
use SP\Domain\Core\Acl\AclActionsInterface;
use SP\Domain\Storage\Ports\FileCacheService;
use SP\Infrastructure\File\FileCache;
use SP\Domain\Crypt\Services\Hash;
use SP\Domain\User\Dtos\UserDto;
use SP\Domain\User\Models\ProfileData;
use SP\Domain\User\Models\UserPreferences;
use SP\Tests\DatabaseIntegrationTestCase;
use SP\Tests\Generators\UserDataGenerator;
use Symfony\Component\DomCrawler\Crawler;

use function DI\autowire;
use function DI\get;
use function SP\Tests\getDbHandler;

/**
 * DB-backed characterization tests for Web Account authorization boundaries
 * using real Acl, AccountAcl (without file cache), AccountFilter, SessionContext,
 * and Vault/Crypt against MariaDB.
 */
#[Group('integration')]
final class AccountAuthorizationDbIntegrationTest extends DatabaseIntegrationTestCase
{
    private const MASTER_PASS = '12345678900';
    private const DENIED_PAGE = "You don't have permission to access this page";
    private const DENIED_ACCOUNT = "You don't have permission to access this account";
    private const DELETE_LOG_CONFIG = ['isLogEnabled' => true, 'getLogEvents' => ['delete.account']];

    protected function getConfigData(): array
    {
        return array_merge(
            parent::getConfigData(),
            [
                'isPublinksEnabled' => true,
                'getPublinksMaxTime' => 600,
                'getPublinksMaxViews' => 3,
            ]
        );
    }

    #[Test]
    public function saveDeleteRemovesAccountAndRelatedRowsAndPersistsAuditEvent(): void
    {
        $pdo = getDbHandler()->getConnection();
        $profile = (new ProfileData())->setAccView(true)->setAccDelete(true);
        $owner = $this->seedUser($pdo, 'delete_owner', 5, $profile);
        $name = 'Synthetic Routed Delete Target';
        $id = $this->seedAccount($pdo, $name, $owner->id, 5, 'delete-target');
        $neighbor = $this->seedAccount($pdo, 'Synthetic Retained Account', $owner->id, 5, 'retained');

        $pdo->prepare('INSERT INTO AccountToUser (accountId, userId, isEdit) VALUES (?, 1, 0)')->execute([$id]);
        $pdo->prepare('INSERT INTO AccountToUserGroup (accountId, userGroupId, isEdit) VALUES (?, 6, 0)')->execute([$id]);
        $pdo->prepare('INSERT INTO AccountToTag (accountId, tagId) VALUES (?, 1)')->execute([$id]);
        $pdo->prepare('INSERT INTO AccountToFavorite (accountId, userId) VALUES (?, ?)')->execute([$id, $owner->id]);
        $pdo->prepare(
            "INSERT INTO AccountFile (accountId, name, size, content, extension, type, thumb)
             VALUES (?, 'fixture.txt', 4, 'test', 'txt', 'text/plain', '')"
        )->execute([$id]);
        $pdo->prepare(
            "INSERT INTO PublicLink (itemId, hash, userId, typeId, dateAdd, dateExpire)
             VALUES (?, 'synthetic-delete-link', ?, 1, UNIX_TIMESTAMP(), UNIX_TIMESTAMP() + 60)"
        )->execute([$id, $owner->id]);
        $module = AclActionsInterface::ACCOUNT;
        $pdo->prepare(
            "INSERT INTO CustomFieldDefinition (name, moduleId, typeId, isEncrypted)
             VALUES ('Synthetic delete field', ?, 1, 0)"
        )->execute([$module]);
        $definition = (int)$pdo->lastInsertId();
        $pdo->prepare(
            "INSERT INTO CustomFieldData (moduleId, itemId, definitionId, data) VALUES (?, ?, ?, 'fixture')"
        )->execute([$module, $id, $definition]);

        $before = $this->accountDeleteState($id);
        self::assertSame(8, array_sum(array_map('count', $before)));
        self::assertSame([], $before['AccountHistory']);
        $neighborBefore = $this->accountDeleteState($neighbor);
        $auditBefore = $this->deleteAuditRows();

        $response = $this->dispatchAsUser(
            'post',
            'account/saveDelete/' . $id,
            $owner,
            $profile,
            [],
            [],
            self::DELETE_LOG_CONFIG
        );

        self::assertSame(200, $response['code']);
        self::assertSame(
            ['status' => 'OK', 'description' => 'Account removed', 'data' => null],
            $this->decodeJson($response['body'])
        );
        $expected = array_fill_keys(array_keys($before), 0);
        $expected['AccountHistory'] = 1;
        self::assertSame($expected, array_map('count', $this->accountDeleteState($id)));
        self::assertSame($neighborBefore, $this->accountDeleteState($neighbor));

        $history = $pdo->prepare('SELECT id, name, isDeleted FROM AccountHistory WHERE accountId = ?');
        $history->execute([$id]);
        $snapshot = $history->fetch(PDO::FETCH_ASSOC);
        self::assertSame($name, $snapshot['name']);
        self::assertSame(1, (int)$snapshot['isDeleted']);
        $archivedField = $pdo->prepare(
            'SELECT data FROM CustomFieldData WHERE moduleId = ? AND itemId = ? AND definitionId = ?'
        );
        $archivedField->execute([AclActionsInterface::ACCOUNT_HISTORY_VIEW, $snapshot['id'], $definition]);
        self::assertSame('fixture', $archivedField->fetchColumn());

        $audit = $this->deleteAuditRows();
        self::assertCount(count($auditBefore) + 1, $audit);
        self::assertSame($auditBefore, array_slice($audit, 0, count($auditBefore)));
        $event = $audit[count($auditBefore)];
        self::assertSame($owner->id, (int)$event['userId']);
        self::assertSame($owner->login, $event['login']);
        self::assertSame('INFO', $event['level']);
        self::assertStringContainsString('Account removed', $event['description']);
        self::assertStringContainsString($name, $event['description']);
    }

    #[Test]
    public function saveDeleteRejectsAnOwnerWithoutTheDeleteAction(): void
    {
        $pdo = getDbHandler()->getConnection();
        $profile = (new ProfileData())->setAccView(true);
        $owner = $this->seedUser($pdo, 'delete_acl_owner', 5, $profile);
        $id = $this->seedAccount($pdo, 'Synthetic ACL Delete Target', $owner->id, 5, 'acl-delete');
        $pdo->prepare('INSERT INTO AccountToTag (accountId, tagId) VALUES (?, 1)')->execute([$id]);

        $this->assertDeleteRejectedWithoutWrites($id, $owner, $profile, "You don't have permission to do this operation");
    }

    #[Test]
    public function saveDeleteRejectsMissingCsrfHeaderForAuthorizedOwner(): void
    {
        $pdo = getDbHandler()->getConnection();
        $profile = (new ProfileData())->setAccView(true)->setAccDelete(true);
        $owner = $this->seedUser($pdo, 'delete_csrf_owner', 5, $profile);
        $id = $this->seedAccount($pdo, 'Synthetic CSRF Delete Target', $owner->id, 5, 'csrf-delete');
        $pdo->prepare('INSERT INTO AccountToTag (accountId, tagId) VALUES (?, 1)')->execute([$id]);

        $this->assertDeleteRejectedWithoutWrites(
            $id,
            $owner,
            $profile,
            'Invalid request token',
            500,
            $this->buildSessionContext($owner, $profile, 'synthetic-session-csrf')
        );
    }

    #[Test]
    public function saveDeleteRejectsAnAccountWithAChildAndPreservesBoth(): void
    {
        $pdo = getDbHandler()->getConnection();
        $profile = (new ProfileData())->setAccView(true)->setAccDelete(true);
        $owner = $this->seedUser($pdo, 'delete_parent_owner', 5, $profile);
        $id = $this->seedAccount($pdo, 'Synthetic Delete Parent', $owner->id, 5, 'delete-parent');
        $child = $this->seedAccount($pdo, 'Synthetic Delete Child', $owner->id, 5, 'delete-child', parentId: $id);
        $pdo->prepare('INSERT INTO AccountToTag (accountId, tagId) VALUES (?, 1)')->execute([$id]);
        $childBefore = $this->accountDeleteState($child);

        $this->assertDeleteRejectedWithoutWrites($id, $owner, $profile, 'Error while deleting the account', 500);
        self::assertSame($childBefore, $this->accountDeleteState($child));
        self::assertSame($id, (int)$this->fetchValue('SELECT parentId FROM Account WHERE id = ' . $child));
    }

    private function assertDeleteRejectedWithoutWrites(
        int $id,
        UserDto $actor,
        ProfileData $profile,
        string $description,
        int $status = 200,
        ?SessionContext $sessionContext = null
    ): void {
        $before = $this->accountDeleteState($id);
        self::assertCount(1, $before['Account']);
        $auditBefore = $this->deleteAuditRows();
        $response = $this->dispatchAsUser(
            'post',
            'account/saveDelete/' . $id,
            $actor,
            $profile,
            [],
            [],
            self::DELETE_LOG_CONFIG,
            sessionContext: $sessionContext
        );

        self::assertSame($status, $response['code']);
        self::assertSame(
            ['status' => 'ERROR', 'description' => $description, 'data' => null],
            $this->decodeJson($response['body'])
        );
        self::assertSame($before, $this->accountDeleteState($id));
        self::assertSame($auditBefore, $this->deleteAuditRows());
    }

    /** @return array<string, list<array<string, mixed>>> */
    private function accountDeleteState(int $id): array
    {
        $pdo = getDbHandler()->getConnection();
        $rows = [];
        foreach ([
            'Account' => ['id', 'id', 'id, name, userId, userGroupId, userEditId, clientId, categoryId, '
                . 'isPrivate, isPrivateGroup, otherUserEdit, otherUserGroupEdit, parentId, dateEdit, passDateChange'],
            'AccountToUser' => ['accountId', 'userId', 'accountId, userId, isEdit'],
            'AccountToUserGroup' => ['accountId', 'userGroupId', 'accountId, userGroupId, isEdit'],
            'AccountToTag' => ['accountId', 'tagId', 'accountId, tagId'],
            'AccountToFavorite' => ['accountId', 'userId', 'accountId, userId'],
            'AccountFile' => ['accountId', 'id', 'id, accountId, name, type, size, extension'],
            'PublicLink' => ['itemId', 'id', 'id, itemId, userId, typeId, notify, dateExpire, countViews, maxCountViews'],
            'AccountHistory' => ['accountId', 'id', 'id, accountId, name, userId, userGroupId, isModify, isDeleted'],
            'CustomFieldData' => ['itemId', 'definitionId', 'moduleId, itemId, definitionId'],
        ] as $table => [$column, $order, $fields]) {
            $filter = $table === 'CustomFieldData' ? ' AND moduleId = ' . AclActionsInterface::ACCOUNT : '';
            $stmt = $pdo->prepare("SELECT $fields FROM $table WHERE $column = ?$filter ORDER BY $order");
            $stmt->execute([$id]);
            $rows[$table] = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }

        return $rows;
    }

    private function deleteAuditRows(): array
    {
        return getDbHandler()->getConnection()->query(
            "SELECT id, userId, login, level, description FROM EventLog WHERE action = 'delete.account' ORDER BY id"
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    #[Test]
    public function sharedFileCacheCannotReuseAnotherAccountsPermission(): void
    {
        $pdo = getDbHandler()->getConnection();
        $profile = (new ProfileData())->setAccView(true);
        $viewer = $this->seedUser($pdo, 'cross_cache_viewer', 5, $profile);
        $owner = $this->seedUser($pdo, 'cross_cache_owner', 6, $profile);
        $allowedId = $this->seedAccount($pdo, 'Cache Allowed Account', $viewer->id, 5, 'allowed');
        $deniedId = $this->seedAccount($pdo, 'Cache Denied Account', $owner->id, 6, 'denied', 1, 0);
        $cache = new FileCache();

        $allowed = $this->dispatchAsUser('get', 'account/view/' . $allowedId, $viewer, $profile, [], [], [], $cache);
        self::assertStringContainsString('Cache Allowed Account', $allowed['body']);
        $denied = $this->dispatchAsUser('get', 'account/view/' . $deniedId, $viewer, $profile, [], [], [], $cache);
        self::assertStringContainsString(self::DENIED_PAGE, $denied['body']);
        self::assertStringNotContainsString('Cache Denied Account', $denied['body']);
    }

    #[Test]
    public function globalSearchRedactsRevokedAccountWithStaleSessionGrant(): void
    {
        $pdo = getDbHandler()->getConnection();
        $profile = (new ProfileData())->setAccView(true)->setAccGlobalSearch(true);
        $viewer = $this->seedUser($pdo, 'stale_search_viewer', 5, $profile);
        $owner = $this->seedUser($pdo, 'stale_search_owner', 6, $profile);
        $id = $this->seedAccount($pdo, 'Stale Search Account', $owner->id, 6, 'private-synthetic-login');
        $pdo->prepare('UPDATE Account SET dateEdit = DATE_SUB(NOW(), INTERVAL 1 HOUR) WHERE id = ?')->execute([$id]);
        $context = $this->buildSessionContext($viewer, $profile);
        $context->setAccountsCache([$id => new AccountCacheDto($id, [new AccountItem(['id' => $viewer->id, 'isEdit' => 0])], [])]);

        $result = $this->dispatchAsUser('post', 'account/search', $viewer, $profile, [], [
            'search' => 'Stale Search Account', 'gsearch' => '1', 'isAjax' => '1',
            'start' => '0', 'skey' => '0', 'sorder' => '0',
        ], ['isGlobalSearch' => true], null, $context);
        $html = (string)($this->assertJsonOk($result)['data']['html'] ?? '');
        self::assertStringContainsString('Stale Search Account', $html);
        self::assertStringNotContainsString('private-synthetic-login', $html);
        self::assertStringContainsString('data-action-route="account/requestAccess"', $html);
        self::assertStringNotContainsString('data-action-route="account/view"', $html);
    }

    #[Test]
    public function equalTimestampCachedGrantCannotBypassLivePrivacyTransitions(): void
    {
        $pdo = getDbHandler()->getConnection();
        $profile = (new ProfileData())->setAccView(true);
        $owner = $this->seedUser($pdo, 'cache_transition_owner', 5, $profile);
        $viewer = $this->seedUser($pdo, 'cache_transition_viewer', 6, $profile);
        $accountId = $this->seedAccount($pdo, 'Cache Transition Account', $owner->id, 5, 'synthetic');
        $pdo->prepare('INSERT INTO AccountToUser (accountId, userId, isEdit) VALUES (?, ?, 0)')
            ->execute([$accountId, $viewer->id]);
        $timestamp = time() - 20;
        $pdo->prepare('UPDATE Account SET dateEdit = FROM_UNIXTIME(?) WHERE id = ?')->execute([$timestamp, $accountId]);
        $stale = new AccountPermission(AclActionsInterface::ACCOUNT_VIEW);
        $stale->setCompiledAccountAccess(true)->setResultView(true)->setTime($timestamp);
        $cache = $this->createStub(FileCacheService::class);
        $cache->method('load')->willReturn($stale);

        $allowed = $this->dispatchAsUser('get', 'account/view/' . $accountId, $viewer, $profile, [], [], [], $cache);
        self::assertStringContainsString('Cache Transition Account', $allowed['body']);
        foreach ([[1, 0], [0, 1]] as [$private, $privateGroup]) {
            $pdo->prepare('UPDATE Account SET isPrivate = ?, isPrivateGroup = ? WHERE id = ?')
                ->execute([$private, $privateGroup, $accountId]);
            $denied = $this->dispatchAsUser('get', 'account/view/' . $accountId, $viewer, $profile, [], [], [], $cache);
            self::assertStringContainsString(self::DENIED_PAGE, $denied['body']);
            self::assertStringNotContainsString('Cache Transition Account', $denied['body']);
        }
    }

    #[Test]
    public function accountCreationRejectsClientUsedOnlyByInaccessibleAccounts(): void
    {
        $pdo = getDbHandler()->getConnection();
        $profile = (new ProfileData())->setAccView(true)->setAccAdd(true)->setAccEdit(true);
        $user = $this->seedUser($pdo, 'web_client_visibility', 5, $profile);
        $pdo->exec("INSERT INTO Client (name, hash, description, isGlobal) VALUES ('Hidden Synthetic Client', 'hidden-client-hash', '', 0)");
        $clientId = (int)$pdo->lastInsertId();
        $hiddenId = $this->seedAccount($pdo, 'Hidden Client Owner', 1, 1, 'hidden-client-owner');
        $pdo->prepare('UPDATE Account SET clientId = ? WHERE id = ?')->execute([$clientId, $hiddenId]);

        $clientError = ['status' => 'ERROR', 'description' => 'A client is needed', 'data' => null];
        foreach (['account/saveCreate', 'account/saveCopy'] as $route) {
            foreach ([(string)$clientId, '999999'] as $requestedClientId) {
                $response = $this->dispatchAsUser('post', $route, $user, $profile, [], [
                    'name' => 'Denied Client Selection', 'login' => 'denied-client-selection',
                    'client_id' => $requestedClientId, 'category_id' => '1',
                    'password' => 'synthetic-password', 'password_repeat' => 'synthetic-password',
                ]);
                self::assertSame(400, $response['code'], $route);
                self::assertSame($clientError, $this->decodeJson($response['body']), $route);
                self::assertSame(0, (int)$this->fetchValue("SELECT COUNT(*) FROM Account WHERE name = 'Denied Client Selection'"), $route);
            }
        }

        $managerProfile = (new ProfileData())->setAccView(true)->setAccAdd(true)->setMgmCustomers(true);
        $manager = $this->seedUser($pdo, 'web_client_manager', 6, $managerProfile);
        $managerCreate = $this->dispatchAsUser('post', 'account/saveCreate', $manager, $managerProfile, [], [
            'name' => 'Manager Client Selection', 'login' => 'manager-client-selection',
            'client_id' => (string)$clientId, 'category_id' => '1',
            'password' => 'synthetic-password', 'password_repeat' => 'synthetic-password',
        ]);
        $this->assertJsonOk($managerCreate, 'Account created');

        $pdo->exec("INSERT INTO Client (name, hash, description, isGlobal) VALUES ('Unused Synthetic Client', 'unused-client-hash', '', 0)");
        $unusedId = (int)$pdo->lastInsertId();
        $allowed = $this->dispatchAsUser('post', 'account/saveCreate', $user, $profile, [], [
            'name' => 'Allowed Unused Client', 'login' => 'allowed-unused-client',
            'client_id' => (string)$unusedId, 'category_id' => '1',
            'password' => 'synthetic-password', 'password_repeat' => 'synthetic-password',
        ]);
        $created = $this->assertJsonOk($allowed, 'Account created');
        $accountId = (int)$created['data']['itemId'];
        self::assertSame($unusedId, (int)$pdo->query('SELECT clientId FROM Account WHERE id = ' . $accountId)->fetchColumn());

        $deniedEdit = $this->dispatchAsUser('post', 'account/saveEdit/' . $accountId, $user, $profile, [], [
            'name' => 'Denied Client Change', 'client_id' => (string)$clientId, 'category_id' => '1',
        ]);
        self::assertSame('ERROR', $this->decodeJson($deniedEdit['body'])['status'] ?? null);
        self::assertSame($unusedId, (int)$pdo->query('SELECT clientId FROM Account WHERE id = ' . $accountId)->fetchColumn());
        $sameClient = $this->dispatchAsUser('post', 'account/saveEdit/' . $accountId, $user, $profile, [], [
            'name' => 'Retained Current Client', 'client_id' => (string)$unusedId, 'category_id' => '1',
        ]);
        $this->assertJsonOk($sameClient, 'Account updated');

        $pdo->prepare('INSERT INTO AccountToUser (accountId, userId, isEdit) VALUES (?, ?, 0)')->execute([$hiddenId, $user->id]);
        $shared = $this->dispatchAsUser('post', 'account/saveCreate', $user, $profile, [], [
            'name' => 'Allowed Shared Client', 'login' => 'allowed-shared-client',
            'client_id' => (string)$clientId, 'category_id' => '1',
            'password' => 'synthetic-password', 'password_repeat' => 'synthetic-password',
        ]);
        $this->assertJsonOk($shared, 'Account created');
    }

    #[Test]
    public function readOnlyAccountToUserAndGroupAreDeniedOnEditFormAndAllSaveMutations(): void
    {
        $pdo = getDbHandler()->getConnection();

        $profile = (new ProfileData())
            ->setAccView(true)
            ->setAccViewPass(true)
            ->setAccViewHistory(true)
            ->setAccEdit(true)
            ->setAccEditPass(true)
            ->setAccDelete(true);

        $roUser = $this->seedUser($pdo, 'web_ro_user', 5, $profile);
        $userAccountId = $this->seedAccount($pdo, 'Admin RO User Target', 1, 1, 'ro-user-login');
        $groupAccountId = $this->seedAccount($pdo, 'Admin RO Group Target', 1, 1, 'ro-group-login');

        $pdo->prepare('INSERT INTO AccountToUser (accountId, userId, isEdit) VALUES (?, ?, 0)')
            ->execute([$userAccountId, $roUser->id]);
        $pdo->prepare('INSERT INTO AccountToUserGroup (accountId, userGroupId, isEdit) VALUES (?, ?, 0)')
            ->execute([$groupAccountId, 5]);

        $historyId = $this->seedAccountHistory($pdo, $userAccountId, 'Admin RO History Snapshot', 1, 1);

        // 1. View form renders (AccountAcl resultView=true), while Edit and Delete GET forms are denied (resultEdit=false)
        $viewRes = $this->dispatchAsUser('get', 'account/view/' . $userAccountId, $roUser, $profile);
        $this->assertResponseWasDispatched($viewRes);
        self::assertStringContainsString('Admin RO User Target', $viewRes['body']);

        $editFormUserRes = $this->dispatchAsUser('get', 'account/edit/' . $userAccountId, $roUser, $profile);
        self::assertStringContainsString(self::DENIED_PAGE, $editFormUserRes['body']);

        $deleteFormUserRes = $this->dispatchAsUser('get', 'account/delete/' . $userAccountId, $roUser, $profile);
        self::assertStringContainsString(self::DENIED_PAGE, $deleteFormUserRes['body']);

        $editFormGroupRes = $this->dispatchAsUser('get', 'account/edit/' . $groupAccountId, $roUser, $profile);
        self::assertStringContainsString(self::DENIED_PAGE, $editFormGroupRes['body']);

        // 2. SaveEdit / SaveEditPass / SaveEditRestore / SaveDelete must also deny read-only grants
        $saveEditUser = $this->dispatchAsUser(
            'post',
            'account/saveEdit/' . $userAccountId,
            $roUser,
            $profile,
            [],
            [
                'name' => 'Mutated By RO User',
                'login' => 'mutated-user',
                'client_id' => '1',
                'category_id' => '1',
                'owner_id' => '1',
                'main_usergroup_id' => '1',
                'notes' => 'mutated notes',
            ]
        );
        $this->assertJsonDenied($saveEditUser, self::DENIED_ACCOUNT);
        self::assertSame(
            'Admin RO User Target',
            $this->fetchValue('SELECT name FROM Account WHERE id = ' . $userAccountId)
        );

        $saveEditGroup = $this->dispatchAsUser(
            'post',
            'account/saveEdit/' . $groupAccountId,
            $roUser,
            $profile,
            [],
            [
                'name' => 'Mutated By RO Group',
                'login' => 'mutated-group',
                'client_id' => '1',
                'category_id' => '1',
                'owner_id' => '1',
                'main_usergroup_id' => '1',
                'notes' => 'mutated notes',
            ]
        );
        $this->assertJsonDenied($saveEditGroup, self::DENIED_ACCOUNT);
        self::assertSame(
            'Admin RO Group Target',
            $this->fetchValue('SELECT name FROM Account WHERE id = ' . $groupAccountId)
        );

        $oldPassHash = sha1((string)$this->fetchValue('SELECT pass FROM Account WHERE id = ' . $userAccountId));
        $saveEditPass = $this->dispatchAsUser(
            'post',
            'account/saveEditPass/' . $userAccountId,
            $roUser,
            $profile,
            [],
            [
                'password' => 'ro-new-password',
                'password_repeat' => 'ro-new-password',
                'owner_id' => '1',
            ]
        );
        self::assertSame(200, $saveEditPass['code']);
        self::assertSame(
            ['status' => 'ERROR', 'description' => self::DENIED_ACCOUNT, 'data' => null],
            $this->decodeJson($saveEditPass['body'])
        );
        $newPassHash = sha1((string)$this->fetchValue('SELECT pass FROM Account WHERE id = ' . $userAccountId));
        self::assertSame($oldPassHash, $newPassHash);

        $restoreRes = $this->dispatchAsUser(
            'post',
            'account/saveEditRestore/' . $historyId . '/' . $userAccountId,
            $roUser,
            $profile
        );
        self::assertSame(200, $restoreRes['code']);
        self::assertSame(
            ['status' => 'ERROR', 'description' => self::DENIED_ACCOUNT, 'data' => null],
            $this->decodeJson($restoreRes['body'])
        );

        $this->assertDeleteRejectedWithoutWrites($userAccountId, $roUser, $profile, self::DENIED_ACCOUNT);
        self::assertSame(1, (int)$this->fetchValue('SELECT COUNT(*) FROM Account WHERE id = ' . $userAccountId));

        $this->assertDeleteRejectedWithoutWrites($groupAccountId, $roUser, $profile, self::DENIED_ACCOUNT);
        self::assertSame(1, (int)$this->fetchValue('SELECT COUNT(*) FROM Account WHERE id = ' . $groupAccountId));
    }

    #[Test]
    public function accountAclAndFilterPrecedenceAndFullGroupAccessBehavior(): void
    {
        $pdo = getDbHandler()->getConnection();

        $profile = (new ProfileData())
            ->setAccView(true)
            ->setAccEdit(true);

        // User primary group = 5, secondary group = 4 & 6
        $user = $this->seedUser($pdo, 'web_prec_user', 5, $profile);
        $pdo->prepare('INSERT INTO UserToUserGroup (userId, userGroupId) VALUES (?, ?)')
            ->execute([$user->id, 4]);
        $pdo->prepare('INSERT INTO UserToUserGroup (userId, userGroupId) VALUES (?, ?)')
            ->execute([$user->id, 6]);

        // Case 1: Secondary UserToUserGroup(6) main group outranks AccountToUser(isEdit=0)
        $precAccountId = $this->seedAccount($pdo, 'Precedence Account', 1, 6, 'prec-login');
        $pdo->prepare('INSERT INTO AccountToUser (accountId, userId, isEdit) VALUES (?, ?, 0)')
            ->execute([$precAccountId, $user->id]);
        $pdo->prepare('INSERT INTO AccountToUserGroup (accountId, userGroupId, isEdit) VALUES (?, ?, 1)')
            ->execute([$precAccountId, 5]);

        $precView = $this->dispatchAsUser('get', 'account/view/' . $precAccountId, $user, $profile);
        $this->assertResponseWasDispatched($precView);
        self::assertStringContainsString('Precedence Account', $precView['body']);

        $precEditForm = $this->dispatchAsUser('get', 'account/edit/' . $precAccountId, $user, $profile);
        $this->assertResponseWasDispatched($precEditForm);
        self::assertStringContainsString('Precedence Account', $precEditForm['body']);
        self::assertStringContainsString('account/saveEdit', $precEditForm['body']);

        $precSaveEdit = $this->dispatchAsUser(
            'post',
            'account/saveEdit/' . $precAccountId,
            $user,
            $profile,
            [],
            [
                'name' => 'Precedence Mutated',
                'login' => 'prec-login',
                'client_id' => '1',
                'category_id' => '1',
                'owner_id' => '1',
                'main_usergroup_id' => '6',
            ]
        );
        $this->assertJsonOk($precSaveEdit, 'Account updated');

        // Case 2: Secondary AccountToUserGroup(4, isEdit=1) via UserToUserGroup(4) with isAccountFullGroupAccess=false vs true
        $secGroupAccountId = $this->seedAccount($pdo, 'Secondary Group FullAccess Account', 1, 1, 'secgrp-login');
        $pdo->prepare('INSERT INTO AccountToUserGroup (accountId, userGroupId, isEdit) VALUES (?, ?, 1)')
            ->execute([$secGroupAccountId, 4]);

        // With isAccountFullGroupAccess = false: both Edit form (AccountAcl) and SaveEdit (AccountFilter) deny
        $deniedEditForm = $this->dispatchAsUser(
            'get',
            'account/edit/' . $secGroupAccountId,
            $user,
            $profile,
            [],
            [],
            ['isAccountFullGroupAccess' => false]
        );
        self::assertStringContainsString(self::DENIED_PAGE, $deniedEditForm['body']);

        $deniedSave = $this->dispatchAsUser(
            'post',
            'account/saveEdit/' . $secGroupAccountId,
            $user,
            $profile,
            [],
            [
                'name' => 'Should Not Update',
                'login' => 'x',
                'client_id' => '1',
                'category_id' => '1',
                'owner_id' => '1',
                'main_usergroup_id' => '1',
            ],
            ['isAccountFullGroupAccess' => false]
        );
        $this->assertJsonDenied($deniedSave, self::DENIED_ACCOUNT);

        // With isAccountFullGroupAccess = true: both Edit form and SaveEdit succeed
        $allowedEditForm = $this->dispatchAsUser(
            'get',
            'account/edit/' . $secGroupAccountId,
            $user,
            $profile,
            [],
            [],
            ['isAccountFullGroupAccess' => true]
        );
        $this->assertResponseWasDispatched($allowedEditForm);
        self::assertStringContainsString('Secondary Group FullAccess Account', $allowedEditForm['body']);

        $allowedSave = $this->dispatchAsUser(
            'post',
            'account/saveEdit/' . $secGroupAccountId,
            $user,
            $profile,
            [],
            [
                'name' => 'Updated Via FullGroupAccess',
                'login' => 'secgrp-login',
                'client_id' => '1',
                'category_id' => '1',
                'owner_id' => '1',
                'main_usergroup_id' => '1',
            ],
            ['isAccountFullGroupAccess' => true]
        );
        $this->assertJsonOk($allowedSave, 'Account updated');

        // Case 3: Direct main-group secondary membership (Account.userGroupId=6 in UserToUserGroup)
        // grants view and edit even with isAccountFullGroupAccess=false
        $mainGrpSecAccountId = $this->seedAccount($pdo, 'Main Group Via Secondary Membership', 1, 6, 'maingrp-sec');
        $mainGrpEditForm = $this->dispatchAsUser(
            'get',
            'account/edit/' . $mainGrpSecAccountId,
            $user,
            $profile,
            [],
            [],
            ['isAccountFullGroupAccess' => false]
        );
        $this->assertResponseWasDispatched($mainGrpEditForm);
        self::assertStringContainsString('Main Group Via Secondary Membership', $mainGrpEditForm['body']);
    }

    #[Test]
    public function bothPrivacyFlagsRequireOwnerAndPrimaryGroupForWebAccountAccess(): void
    {
        $pdo = getDbHandler()->getConnection();
        $profile = (new ProfileData())->setAccView(true)->setAccEdit(true)->setAccGlobalSearch(true);
        $owner = $this->seedUser($pdo, 'web_both_private_owner', 5, $profile);
        $peer = $this->seedUser($pdo, 'web_both_private_peer', 6, $profile);
        $matching = $this->seedAccount($pdo, 'Both Flags Matching', $owner->id, 5, 'matching', 1, 1);
        $mismatching = $this->seedAccount($pdo, 'Both Flags Mismatch', $owner->id, 6, 'mismatch', 1, 1);
        foreach ([$matching, $mismatching] as $id) {
            $pdo->prepare('INSERT INTO AccountToTag (accountId, tagId) VALUES (?, 1)')->execute([$id]);
            $pdo->prepare('INSERT INTO AccountToFavorite (accountId, userId) VALUES (?, ?)')->execute([$id, $owner->id]);
        }

        $allowed = $this->dispatchAsUser('get', 'account/view/' . $matching, $owner, $profile);
        $this->assertResponseWasDispatched($allowed);
        self::assertStringContainsString('Both Flags Matching', $allowed['body']);
        $search = $this->dispatchAsUser('post', 'account/search', $owner, $profile, [], [
            'search' => 'is:private', 'isAjax' => '1', 'start' => '0', 'skey' => '0', 'sorder' => '0',
        ]);
        $searchJson = $this->assertJsonOk($search);
        $searchHtml = (string)($searchJson['data']['html'] ?? '');
        self::assertStringContainsString('Both Flags Matching', $searchHtml);
        self::assertStringNotContainsString('Both Flags Mismatch', $searchHtml);

        foreach (['is:private client:Google category:Web op:or', 'is:private client:Google category:Web op:and'] as $term) {
            foreach ([false, true] as $global) {
                $filtered = $this->dispatchAsUser('post', 'account/search', $owner, $profile, [], [
                    'search' => $term, 'tags' => ['1'], 'searchfav' => '1', 'gsearch' => $global ? '1' : '0',
                    'isAjax' => '1', 'start' => '0', 'skey' => '0', 'sorder' => '0',
                ], ['isGlobalSearch' => true]);
                $html = (string)($this->assertJsonOk($filtered)['data']['html'] ?? '');
                self::assertStringContainsString('Both Flags Matching', $html, $term);
                self::assertStringNotContainsString('Both Flags Mismatch', $html, $term);
            }
        }

        foreach ([[$owner, $mismatching], [$peer, $mismatching]] as [$actor, $id]) {
            $view = $this->dispatchAsUser('get', 'account/view/' . $id, $actor, $profile);
            self::assertStringContainsString(self::DENIED_PAGE, $view['body']);
            self::assertStringNotContainsString('Both Flags Mismatch', $view['body']);
            $edit = $this->dispatchAsUser('post', 'account/saveEdit/' . $id, $actor, $profile, [], [
                'name' => 'Denied Privacy Change', 'client_id' => '1', 'category_id' => '1',
            ]);
            $this->assertJsonDenied($edit, self::DENIED_ACCOUNT);
        }
        self::assertSame('Both Flags Mismatch', $this->fetchValue('SELECT name FROM Account WHERE id = ' . $mismatching));
    }

    #[Test]
    public function privateAndPrivateGroupEnforceOwnerAndPrimaryGroupAcrossAllWebEndpoints(): void
    {
        $pdo = getDbHandler()->getConnection();

        $profile = (new ProfileData())
            ->setAccView(true)
            ->setAccViewPass(true)
            ->setAccEdit(true)
            ->setAccDelete(true);

        $privAccountId = $this->seedAccount($pdo, 'Admin Private Secret', 1, 6, 'priv-secret-login', 1, 0);
        $privGrpAccountId = $this->seedAccount($pdo, 'Group6 PrivateGroup Secret', 1, 6, 'privgrp-secret-login', 0, 1);

        $sharedUser = $this->seedUser($pdo, 'web_shared_priv', 5, $profile);
        $pdo->prepare('INSERT INTO AccountToUser (accountId, userId, isEdit) VALUES (?, ?, 1)')
            ->execute([$privAccountId, $sharedUser->id]);
        $pdo->prepare('INSERT INTO AccountToUser (accountId, userId, isEdit) VALUES (?, ?, 1)')
            ->execute([$privGrpAccountId, $sharedUser->id]);
        $pdo->prepare('INSERT INTO UserToUserGroup (userId, userGroupId) VALUES (?, ?)')
            ->execute([$sharedUser->id, 6]);

        $adminAppUser = $this->seedUser($pdo, 'web_admin_app', 5, $profile, true, false);
        $adminAccUser = $this->seedUser($pdo, 'web_admin_acc', 5, $profile, false, true);

        foreach ([
            'shared user' => $sharedUser,
            'isAdminApp' => $adminAppUser,
            'isAdminAcc' => $adminAccUser,
        ] as $label => $actor) {
            foreach ([
                'isPrivate=1' => ['id' => $privAccountId, 'name' => 'Admin Private Secret', 'login' => 'priv-secret-login'],
                'isPrivateGroup=1' => ['id' => $privGrpAccountId, 'name' => 'Group6 PrivateGroup Secret', 'login' => 'privgrp-secret-login'],
            ] as $accLabel => $acc) {
                $id = $acc['id'];

                $viewRes = $this->dispatchAsUser('get', 'account/view/' . $id, $actor, $profile);
                self::assertStringContainsString(self::DENIED_PAGE, $viewRes['body'], "$label viewing $accLabel");
                self::assertStringNotContainsString($acc['name'], $viewRes['body'], "$label name leak on $accLabel");
                self::assertStringNotContainsString($acc['login'], $viewRes['body'], "$label login leak on $accLabel");

                $editRes = $this->dispatchAsUser('get', 'account/edit/' . $id, $actor, $profile);
                self::assertStringContainsString(self::DENIED_PAGE, $editRes['body'], "$label edit form on $accLabel");
                self::assertStringNotContainsString($acc['name'], $editRes['body'], "$label edit name leak on $accLabel");

                $delRes = $this->dispatchAsUser('get', 'account/delete/' . $id, $actor, $profile);
                self::assertStringContainsString(self::DENIED_PAGE, $delRes['body'], "$label delete form on $accLabel");
                self::assertStringNotContainsString($acc['name'], $delRes['body'], "$label delete name leak on $accLabel");

                $viewPassRes = $this->dispatchAsUser('post', 'account/viewPass/' . $id, $actor, $profile);
                $viewPassJson = $this->decodeJson($viewPassRes['body']);
                self::assertSame('ERROR', $viewPassJson['status'] ?? null, "$label viewPass on $accLabel");

                $saveEditRes = $this->dispatchAsUser(
                    'post',
                    'account/saveEdit/' . $id,
                    $actor,
                    $profile,
                    [],
                    [
                        'name' => 'ShouldFail',
                        'login' => 'x',
                        'client_id' => '1',
                        'category_id' => '1',
                        'owner_id' => '1',
                        'main_usergroup_id' => '6',
                    ]
                );
                $this->assertJsonDenied($saveEditRes, self::DENIED_ACCOUNT);

                $this->assertDeleteRejectedWithoutWrites($id, $actor, $profile, self::DENIED_ACCOUNT);
            }
        }

        // Verify same primary userGroupId user CAN access isPrivateGroup=1 without AccountToUser
        $samePrimaryGroupUser = $this->seedUser($pdo, 'web_same_primary_grp', 6, $profile);
        $sameGrpView = $this->dispatchAsUser('get', 'account/view/' . $privGrpAccountId, $samePrimaryGroupUser, $profile);
        $this->assertResponseWasDispatched($sameGrpView);
        self::assertStringContainsString('Group6 PrivateGroup Secret', $sameGrpView['body']);

        $sameGrpEdit = $this->dispatchAsUser('get', 'account/edit/' . $privGrpAccountId, $samePrimaryGroupUser, $profile);
        $this->assertResponseWasDispatched($sameGrpEdit);
        self::assertStringContainsString('account/saveEdit', $sameGrpEdit['body']);

        $sameGrpPass = $this->dispatchAsUser('post', 'account/viewPass/' . $privGrpAccountId, $samePrimaryGroupUser, $profile);
        $this->assertJsonOk($sameGrpPass);
    }

    #[Test]
    public function copyFormRequiresProfilePermissionsAndSourceAccess(): void
    {
        $pdo = getDbHandler()->getConnection();
        $copyProfile = (new ProfileData())->setAccView(true)->setAccAdd(true);
        $owner = $this->seedUser($pdo, 'web_copy_owner', 5, $copyProfile);
        $peer = $this->seedUser($pdo, 'web_copy_peer', 5, $copyProfile);
        $name = 'Synthetic Private Copy Source';
        $login = 'synthetic-private-copy-login';
        $sourceId = $this->seedAccount($pdo, $name, $owner->id, 5, $login, 1);
        $route = 'account/copy/' . $sourceId;
        $ajax = ['isAjax' => '1'];

        $allowed = $this->dispatchAsUser('get', $route, $owner, $copyProfile, $ajax);
        self::assertSame(200, $allowed['code']);
        self::assertStringContainsString('data-action-route="account/saveCopy"', $allowed['body']);
        self::assertStringContainsString($name, $allowed['body']);
        self::assertStringContainsString($login, $allowed['body']);

        foreach ([
            'missing create permission' => [$owner, (new ProfileData())->setAccView(true)],
            'missing view permission' => [$owner, (new ProfileData())->setAccAdd(true)],
            'private source owned by another user' => [$peer, $copyProfile],
        ] as $case => [$actor, $profile]) {
            $denied = $this->dispatchAsUser('get', $route, $actor, $profile, $ajax);
            self::assertSame(403, $denied['code'], $case);
            self::assertStringContainsString(self::DENIED_PAGE, $denied['body'], $case);
            self::assertStringNotContainsString('id="frmAccount"', $denied['body'], $case);
            self::assertStringNotContainsString($name, $denied['body'], $case);
            self::assertStringNotContainsString($login, $denied['body'], $case);
        }
    }

    #[Test]
    public function multiSecondaryGroupGrantAllowsEditWhenSecondGrantHasEditFlag(): void
    {
        $pdo = getDbHandler()->getConnection();

        $profile = (new ProfileData())
            ->setAccView(true)
            ->setAccEdit(true);

        $user = $this->seedUser($pdo, 'web_multi_grp_user', 5, $profile);
        $pdo->prepare('INSERT INTO UserToUserGroup (userId, userGroupId) VALUES (?, ?)')
            ->execute([$user->id, 4]);
        $pdo->prepare('INSERT INTO UserToUserGroup (userId, userGroupId) VALUES (?, ?)')
            ->execute([$user->id, 6]);

        $accountId = $this->seedAccount($pdo, 'Multi Group Edit Target', 1, 1, 'multi-grp-login');
        $pdo->prepare('INSERT INTO AccountToUserGroup (accountId, userGroupId, isEdit) VALUES (?, ?, 0)')
            ->execute([$accountId, 4]);
        $pdo->prepare('INSERT INTO AccountToUserGroup (accountId, userGroupId, isEdit) VALUES (?, ?, 1)')
            ->execute([$accountId, 6]);

        $editForm = $this->dispatchAsUser(
            'get',
            'account/edit/' . $accountId,
            $user,
            $profile,
            [],
            [],
            ['isAccountFullGroupAccess' => true]
        );
        $this->assertResponseWasDispatched($editForm);
        self::assertStringContainsString('account/saveEdit', $editForm['body']);

        $saveEdit = $this->dispatchAsUser(
            'post',
            'account/saveEdit/' . $accountId,
            $user,
            $profile,
            [],
            [
                'name' => 'Multi Group Updated',
                'login' => 'multi-grp-login',
                'client_id' => '1',
                'category_id' => '1',
            ],
            ['isAccountFullGroupAccess' => true]
        );
        $this->assertJsonOk($saveEdit, 'Account updated');
        self::assertSame('Multi Group Updated', $this->fetchValue('SELECT name FROM Account WHERE id = ' . $accountId));
    }

    #[Test]
    public function nonOwnerAndAccAdminCannotChangePrivacyFlagsOnEdit(): void
    {
        $pdo = getDbHandler()->getConnection();

        $ownerProfile = (new ProfileData())
            ->setAccView(true)
            ->setAccEdit(true)
            ->setAccPrivate(true)
            ->setAccPrivateGroup(true);

        $owner = $this->seedUser($pdo, 'web_priv_owner', 5, $ownerProfile);
        $sharedEditor = $this->seedUser($pdo, 'web_priv_shared_editor', 6, $ownerProfile);
        $accAdmin = $this->seedUser($pdo, 'web_priv_acc_admin', 6, $ownerProfile, false, true);

        $accountId = $this->seedAccount($pdo, 'Privacy Lock Target', $owner->id, 5, 'priv-lock');
        $pdo->prepare('INSERT INTO AccountToUser (accountId, userId, isEdit) VALUES (?, ?, 1)')
            ->execute([$accountId, $sharedEditor->id]);
        $before = $this->seedPrivacyEditRelatedState($pdo, $accountId, $owner->id);
        foreach ([$sharedEditor, $accAdmin] as $actor) {
            $res = $this->dispatchAsUser(
                'post',
                'account/saveEdit/' . $accountId,
                $actor,
                $ownerProfile,
                [],
                [
                    'name' => 'Should Not Set Private',
                    'client_id' => '1',
                    'category_id' => '1',
                    'private_enabled' => '1',
                ]
            );
            $json = $this->decodeJson($res['body']);
            self::assertSame('ERROR', $json['status'] ?? null);
            self::assertSame($before, $this->accountDeleteState($accountId));
            self::assertSame(0, (int)$this->fetchValue('SELECT isPrivate FROM Account WHERE id = ' . $accountId));
            self::assertSame('Privacy Lock Target', $this->fetchValue('SELECT name FROM Account WHERE id = ' . $accountId));

            $resGrp = $this->dispatchAsUser(
                'post',
                'account/saveEdit/' . $accountId,
                $actor,
                $ownerProfile,
                [],
                [
                    'name' => 'Should Not Set PrivateGroup',
                    'client_id' => '1',
                    'category_id' => '1',
                    'private_group_enabled' => '1',
                ]
            );
            $jsonGrp = $this->decodeJson($resGrp['body']);
            self::assertSame('ERROR', $jsonGrp['status'] ?? null);
            self::assertSame($before, $this->accountDeleteState($accountId));
            self::assertSame(0, (int)$this->fetchValue('SELECT isPrivateGroup FROM Account WHERE id = ' . $accountId));
        }

        // Owner CAN toggle isPrivate and isPrivateGroup on their own account
        $ownerSetRes = $this->dispatchAsUser(
            'post',
            'account/saveEdit/' . $accountId,
            $owner,
            $ownerProfile,
            [],
            [
                'name' => 'Owner Set Private',
                'client_id' => '1',
                'category_id' => '1',
                'private_enabled' => '1',
                'private_group_enabled' => '1',
            ]
        );
        $this->assertJsonOk($ownerSetRes, 'Account updated');
        self::assertSame(1, (int)$this->fetchValue('SELECT isPrivate FROM Account WHERE id = ' . $accountId));
        self::assertSame(1, (int)$this->fetchValue('SELECT isPrivateGroup FROM Account WHERE id = ' . $accountId));

        // Owner submitting with hidden false input ('0') clears isPrivate & isPrivateGroup
        $ownerClearRes = $this->dispatchAsUser(
            'post',
            'account/saveEdit/' . $accountId,
            $owner,
            $ownerProfile,
            [],
            [
                'name' => 'Owner Cleared Private',
                'client_id' => '1',
                'category_id' => '1',
                'private_enabled' => '0',
                'private_group_enabled' => '0',
            ]
        );
        $this->assertJsonOk($ownerClearRes, 'Account updated');
        self::assertSame(0, (int)$this->fetchValue('SELECT isPrivate FROM Account WHERE id = ' . $accountId));
        self::assertSame(0, (int)$this->fetchValue('SELECT isPrivateGroup FROM Account WHERE id = ' . $accountId));
    }

    #[Test]
    public function globalSearchMatchesNameClientCategoryWhileRedactingDetailsExcludingPrivateAndPreventingHiddenFilterLeaks(): void
    {
        $pdo = getDbHandler()->getConnection();

        $profile = (new ProfileData())
            ->setAccView(true)
            ->setAccViewPass(true)
            ->setAccEdit(true)
            ->setAccGlobalSearch(true);

        $searcher = $this->seedUser($pdo, 'web_gsearch_user', 5, $profile);

        // Accessible account with tags, notes, login, url
        $accessibleId = $this->seedAccount(
            $pdo,
            'Visible Search Account',
            $searcher->id,
            5,
            'visible-secret-login',
            0,
            0,
            'https://visible-secret.example.test',
            'visible-secret-notes-token'
        );
        $pdo->prepare('INSERT INTO AccountToTag (accountId, tagId) VALUES (?, 2)')->execute([$accessibleId]);

        // Inaccessible non-private account with parentId > 0, tag 1, file attachment, and expired password
        $parentId = $this->seedAccount($pdo, 'Hidden Parent Source', 1, 1, 'hidden-parent-login');
        $nonPrivId = $this->seedAccount(
            $pdo,
            'Hidden Inaccessible Account',
            1,
            1,
            'gsearch-secret-login',
            0,
            0,
            'https://gsearch-secret.example.test',
            'gsearch-secret-notes-token',
            'parent-secret-pass',
            $parentId,
            time() - 600
        );
        $pdo->prepare('INSERT INTO AccountToTag (accountId, tagId) VALUES (?, 1)')->execute([$nonPrivId]);
        $pdo->prepare(
            "INSERT INTO AccountFile (accountId, name, size, content, extension, type, thumb)
             VALUES (?, 'secret-attachment.pdf', 4, 'test', 'pdf', 'application/pdf', '')"
        )->execute([$nonPrivId]);

        $this->seedAccount(
            $pdo,
            'Hidden Private Should Exclude',
            1,
            1,
            'gsearch-priv-login',
            1,
            0,
            'https://gsearch-priv.example.test',
            'gsearch-secret-notes-token'
        );
        $this->seedAccount(
            $pdo,
            'Hidden PrivateGroup Should Exclude',
            1,
            1,
            'gsearch-privgrp-login',
            0,
            1,
            'https://gsearch-privgrp.example.test',
            'gsearch-secret-notes-token'
        );

        // 1. Name, client:, category:, name_regex: match inaccessible non-private account, with strict redaction
        foreach (['Hidden Inaccessible', 'client:Google', 'category:Web'] as $term) {
            $res = $this->dispatchAsUser(
                'post',
                'account/search',
                $searcher,
                $profile,
                [],
                [
                    'search' => $term,
                    'gsearch' => '1',
                    'isAjax' => '1',
                    'start' => '0',
                    'skey' => '0',
                    'sorder' => '0',
                ],
                ['isGlobalSearch' => true]
            );

            $json = $this->assertJsonOk($res);
            $html = (string)($json['data']['html'] ?? '');

            self::assertStringContainsString('Hidden Inaccessible Account', $html, "Term: $term");
            self::assertStringNotContainsString('gsearch-secret-login', $html);
            self::assertStringNotContainsString('https://gsearch-secret.example.test', $html);
            self::assertStringNotContainsString('data-parent-id="' . $parentId . '"', $html);

            $hiddenRow = (new Crawler($html))->filterXPath(
                '//div[@id="data-search"]/div[contains(concat(" ", normalize-space(@class), " "), " account-label ")]'
                . '[.//*[contains(concat(" ", normalize-space(@class), " "), " sp-account-title ")'
                . ' and normalize-space(.) = "Hidden Inaccessible Account"]]'
            );
            self::assertCount(1, $hiddenRow, "Expected one row for Hidden Inaccessible Account on term: $term");
            $hiddenRowHtml = $hiddenRow->html();
            self::assertStringContainsString('Google', $hiddenRowHtml);
            self::assertStringContainsString('Web', $hiddenRowHtml);
            self::assertStringNotContainsString('data-tag-id="1"', $hiddenRowHtml);
            self::assertStringContainsString('data-action-route="account/requestAccess"', $hiddenRowHtml);
            self::assertStringNotContainsString('data-action-route="account/view"', $hiddenRowHtml);
            self::assertStringNotContainsString('data-action-route="account/viewPass"', $hiddenRowHtml);
            self::assertStringNotContainsString('data-action-route="account/edit"', $hiddenRowHtml);

            // Private / group-private excluded
            self::assertStringNotContainsString('Hidden Private Should Exclude', $html);
            self::assertStringNotContainsString('Hidden PrivateGroup Should Exclude', $html);
        }

        // 2. Hidden-field text queries & sensitive SQL filters do NOT reveal inaccessible accounts
        foreach ([
            ['search' => 'gsearch-secret-notes-token'],
            ['search' => 'gsearch-secret-login'],
            ['search' => 'gsearch-secret.example.test'],
            ['search' => 'file:secret-attachment.pdf'],
            ['search' => 'owner:admin'],
            ['search' => 'user:admin'],
            ['search' => 'group:Admins'],
            ['search' => 'maingroup:Admins'],
            ['search' => 'is:expired'],
            ['search' => 'Hidden Inaccessible', 'tags' => ['1']],
        ] as $postOverrides) {
            $res = $this->dispatchAsUser(
                'post',
                'account/search',
                $searcher,
                $profile,
                [],
                array_merge([
                    'gsearch' => '1',
                    'isAjax' => '1',
                    'start' => '0',
                    'skey' => '0',
                    'sorder' => '0',
                ], $postOverrides),
                ['isGlobalSearch' => true]
            );

            $json = $this->assertJsonOk($res);
            $html = (string)($json['data']['html'] ?? '');
            self::assertStringNotContainsString(
                'Hidden Inaccessible Account',
                $html,
                'Filter should not match inaccessible account: ' . json_encode($postOverrides)
            );
        }

        // 3. Accessible account still matches hidden notes & tags in global search, and renders its tags
        $visRes = $this->dispatchAsUser(
            'post',
            'account/search',
            $searcher,
            $profile,
            [],
            [
                'search' => 'visible-secret-notes-token',
                'tags' => ['2'],
                'gsearch' => '1',
                'isAjax' => '1',
                'start' => '0',
                'skey' => '3',
                'sorder' => '0',
            ],
            ['isGlobalSearch' => true]
        );
        $visJson = $this->assertJsonOk($visRes);
        $visHtml = (string)($visJson['data']['html'] ?? '');
        self::assertStringContainsString('Visible Search Account', $visHtml);
        self::assertStringContainsString('data-tag-id="2"', $visHtml);

        // 4. Sorting by login (skey=3) or url (skey=4) in global search executes safely without SQL error
        $sortRes = $this->dispatchAsUser(
            'post',
            'account/search',
            $searcher,
            $profile,
            [],
            [
                'search' => 'Hidden Inaccessible',
                'gsearch' => '1',
                'isAjax' => '1',
                'start' => '0',
                'skey' => '3',
                'sorder' => '0',
            ],
            ['isGlobalSearch' => true]
        );
        $sortJson = $this->assertJsonOk($sortRes);
        self::assertStringContainsString('Hidden Inaccessible Account', (string)($sortJson['data']['html'] ?? ''));
    }

    #[Test]
    public function linkedParentEnforcesAuthorizationInheritanceValidationAndRevokesPublicLinks(): void
    {
        $pdo = getDbHandler()->getConnection();

        $profile = (new ProfileData())
            ->setAccAdd(true)
            ->setAccView(true)
            ->setAccViewPass(true)
            ->setAccEdit(true)
            ->setAccEditPass(true);

        $user = $this->seedUser($pdo, 'web_child_creator', 5, $profile);

        $privateParentId = $this->seedAccount($pdo, 'Private Parent Account', 1, 1, 'priv-parent-login', 1, 0);
        $sharedParentId = $this->seedAccount(
            $pdo,
            'Shared Parent Account',
            1,
            1,
            'shared-parent-login',
            0,
            0,
            'https://parent.test',
            'parent notes',
            'parent-secret-pass'
        );
        $otherOwnedId = $this->seedAccount($pdo, 'Other Owned Account', $user->id, 5, 'other-owned-login');

        // 1. Rejects creating child linked to inaccessible parent
        foreach (['account/saveCreate', 'account/saveCopy'] as $route) {
            $denied = $this->dispatchAsUser('post', $route, $user, $profile, [], [
                'name' => 'Denied Private Child',
                'login' => 'child-login',
                'client_id' => '1',
                'category_id' => '1',
                'parent_account_id' => (string)$privateParentId,
            ]);
            self::assertSame(403, $denied['code'], $route);
            self::assertSame(
                [
                    'status' => 'ERROR',
                    'description' => self::DENIED_ACCOUNT,
                    'data' => 'Please contact to the administrator',
                ],
                $this->decodeJson($denied['body']),
                $route
            );
            self::assertSame(0, (int)$this->fetchValue("SELECT COUNT(*) FROM Account WHERE name = 'Denied Private Child'"), $route);
        }

        // 2. Rejects whitespace-only name and notes > 5000 chars
        $blankNameRes = $this->dispatchAsUser(
            'post',
            'account/saveCreate',
            $user,
            $profile,
            [],
            [
                'name' => "  \t  ",
                'login' => 'blank-name',
                'client_id' => '1',
                'category_id' => '1',
                'password' => 'valid-pass-1',
                'password_repeat' => 'valid-pass-1',
            ]
        );
        self::assertSame('ERROR', $this->decodeJson($blankNameRes['body'])['status'] ?? null);

        $longNotesRes = $this->dispatchAsUser(
            'post',
            'account/saveCreate',
            $user,
            $profile,
            [],
            [
                'name' => 'Long Notes',
                'login' => 'long-notes',
                'client_id' => '1',
                'category_id' => '1',
                'notes' => str_repeat('n', 5001),
                'password' => 'valid-pass-1',
                'password_repeat' => 'valid-pass-1',
            ]
        );
        self::assertSame('ERROR', $this->decodeJson($longNotesRes['body'])['status'] ?? null);

        // 3. Grant view access to sharedParentId -> passwordless linked create succeeds & trims padded name
        $pdo->prepare('INSERT INTO AccountToUser (accountId, userId, isEdit) VALUES (?, ?, 0)')
            ->execute([$sharedParentId, $user->id]);

        $createRes = $this->dispatchAsUser(
            'post',
            'account/saveCreate',
            $user,
            $profile,
            [],
            [
                'name' => '  Child Linked Shared  ',
                'login' => 'child-login',
                'client_id' => '1',
                'category_id' => '1',
                'parent_account_id' => (string)$sharedParentId,
                'password' => '',
                'password_repeat' => '',
            ]
        );
        $createJson = $this->assertJsonOk($createRes, 'Account created');
        $childId = (int)($createJson['data']['itemId'] ?? 0);
        self::assertGreaterThan(0, $childId);
        self::assertSame('Child Linked Shared', $this->fetchValue('SELECT name FROM Account WHERE id = ' . $childId));
        self::assertSame($sharedParentId, (int)$this->fetchValue('SELECT parentId FROM Account WHERE id = ' . $childId));

        // 4. Rejects chained parent on create and cycle/self-link on edit
        $chainedRes = $this->dispatchAsUser(
            'post',
            'account/saveCreate',
            $user,
            $profile,
            [],
            [
                'name' => 'Grandchild Account',
                'login' => 'grandchild-login',
                'client_id' => '1',
                'category_id' => '1',
                'parent_account_id' => (string)$childId,
            ]
        );
        self::assertSame('ERROR', $this->decodeJson($chainedRes['body'])['status'] ?? null);

        $selfLinkRes = $this->dispatchAsUser(
            'post',
            'account/saveEdit/' . $otherOwnedId,
            $user,
            $profile,
            [],
            [
                'name' => 'Other Owned Account',
                'client_id' => '1',
                'category_id' => '1',
                'parent_account_id' => (string)$otherOwnedId,
            ]
        );
        self::assertSame('ERROR', $this->decodeJson($selfLinkRes['body'])['status'] ?? null);

        // Make user admin owner of sharedParentId momentarily? No, user cannot edit sharedParentId, so test cycle with user's own parent->child
        $userParentId = $this->seedAccount($pdo, 'User Owned Parent', $user->id, 5, 'u-parent');
        $userChildId = $this->seedAccount($pdo, 'User Owned Child', $user->id, 5, 'u-child', 0, 0, 'https://example.test', 'notes', 'p', $userParentId);
        self::assertGreaterThan(0, $userChildId);
        $cycleRes = $this->dispatchAsUser(
            'post',
            'account/saveEdit/' . $userParentId,
            $user,
            $profile,
            [],
            [
                'name' => 'User Owned Parent',
                'client_id' => '1',
                'category_id' => '1',
                'parent_account_id' => (string)$userChildId,
            ]
        );
        self::assertSame('ERROR', $this->decodeJson($cycleRes['body'])['status'] ?? null);

        // 5. viewPass & copyPass reveal inherited parent password regardless of URL parentId param
        $childPassRes = $this->dispatchAsUser('post', 'account/viewPass/' . $childId . '/0', $user, $profile);
        $childPassJson = $this->assertJsonOk($childPassRes);
        $passHtml = (string)($childPassJson['data']['html'] ?? '');
        self::assertStringContainsString('child-login', $passHtml);
        self::assertStringContainsString('parent-secret-pass', $passHtml);
        self::assertStringContainsString('Linked Account', $passHtml);

        $spoofedParentPassRes = $this->dispatchAsUser('post', 'account/viewPass/' . $childId . '/999999', $user, $profile);
        $spoofedJson = $this->assertJsonOk($spoofedParentPassRes);
        self::assertStringContainsString('parent-secret-pass', (string)($spoofedJson['data']['html'] ?? ''));

        $copyPassRes = $this->dispatchAsUser('post', 'account/copyPass/' . $childId, $user, $profile);
        $copyJson = $this->assertJsonOk($copyPassRes);
        self::assertSame('parent-secret-pass', $copyJson['data']['accpass'] ?? null);

        // 6. Create PublicLink on linked child
        $pdo->prepare('INSERT INTO AccountToUser (accountId, userId, isEdit) VALUES (?, ?, 0)')
            ->execute([$childId, $user->id]); // already owner, no-op or skip; grant publicLink ACL via profile override:
        $linkProfile = (clone $profile)->setAccPublicLinks(true);
        $createLinkRes = $this->dispatchAsUser(
            'post',
            'publicLink/saveCreateFromAccount/' . $childId . '/0',
            $user,
            $linkProfile
        );
        $this->assertJsonOk($createLinkRes);
        $childLinkId = (int)$this->fetchValue('SELECT id FROM PublicLink WHERE itemId = ' . $childId);
        $childLinkHash = (string)$this->fetchValue('SELECT hash FROM PublicLink WHERE id = ' . $childLinkId);
        self::assertNotSame('', $childLinkHash);

        // 7. Revoke user's access to parent -> viewPass, copyPass, publicLink/refresh fail closed,
        //    while already issued account/viewLink/{hash} remains usable
        $pdo->prepare('DELETE FROM AccountToUser WHERE accountId = ? AND userId = ?')
            ->execute([$sharedParentId, $user->id]);

        $lostViewPass = $this->dispatchAsUser('post', 'account/viewPass/' . $childId, $user, $profile);
        self::assertSame('ERROR', $this->decodeJson($lostViewPass['body'])['status'] ?? null);
        self::assertStringNotContainsString('parent-secret-pass', $lostViewPass['body']);

        $lostCopyPass = $this->dispatchAsUser('post', 'account/copyPass/' . $childId, $user, $profile);
        self::assertSame('ERROR', $this->decodeJson($lostCopyPass['body'])['status'] ?? null);
        self::assertStringNotContainsString('parent-secret-pass', $lostCopyPass['body']);

        $lostRefresh = $this->dispatchAsUser('post', 'publicLink/refresh/' . $childLinkId, $user, $linkProfile);
        self::assertSame('ERROR', $this->decodeJson($lostRefresh['body'])['status'] ?? null);

        $anonContext = self::createStub(SessionContext::class);
        $anonContext->method('isLoggedIn')->willReturn(false);
        $anonContext->method('getAuthCompleted')->willReturn(false);
        $anonContext->method('getUserData')->willReturn(new UserDto());
        $anonContext->method('getUserProfile')->willReturn(null);
        $anonConfigData = self::createConfiguredStub(ConfigDataInterface::class, $this->getConfigData());
        $anonConfigService = $this->createStub(ConfigFileService::class);
        $anonConfigService->method('getConfigData')->willReturn($anonConfigData);

        $anonLinkRes = $this->dispatch(
            'get',
            'account/viewLink/' . $childLinkHash,
            [],
            [],
            [
                Context::class => $anonContext,
                ConfigFileService::class => $anonConfigService,
                ConfigDataInterface::class => $anonConfigData,
            ]
        );
        self::assertStringContainsString('parent-secret-pass', $anonLinkRes['body']);
        self::assertStringContainsString('Child Linked Shared', $anonLinkRes['body']);
        self::assertStringContainsString('child-login', $anonLinkRes['body']);
        $publicView = new \Symfony\Component\DomCrawler\Crawler($anonLinkRes['body']);
        self::assertCount(1, $publicView->filterXPath('//input[@id="password" and @type="password"]'));

        // 8. Re-grant parent access & admin updates parent password -> child's revealed pass updates & child PublicLink is revoked
        $pdo->prepare('INSERT INTO AccountToUser (accountId, userId, isEdit) VALUES (?, ?, 0)')
            ->execute([$sharedParentId, $user->id]);
        $adminProfile = (new ProfileData())
            ->setAccView(true)
            ->setAccViewPass(true)
            ->setAccEdit(true)
            ->setAccEditPass(true);
        $adminUser = UserDto::fromModel(UserDataGenerator::factory()->buildUserData()->mutate([
            'id' => 1,
            'userGroupId' => 1,
            'lastUpdateMPass' => 1528236611,
            'isAdminApp' => true,
            'isAdminAcc' => true,
        ]));
        $parentEditPassRes = $this->dispatchAsUser(
            'post',
            'account/saveEditPass/' . $sharedParentId,
            $adminUser,
            $adminProfile,
            [],
            [
                'password' => 'parent-rotated-pass',
                'password_repeat' => 'parent-rotated-pass',
            ]
        );
        $this->assertJsonOk($parentEditPassRes);
        self::assertSame(0, (int)$this->fetchValue('SELECT COUNT(*) FROM PublicLink WHERE itemId = ' . $childId));

        $afterRotatePass = $this->dispatchAsUser('post', 'account/viewPass/' . $childId, $user, $profile);
        $this->assertJsonOk($afterRotatePass);
        self::assertStringContainsString('parent-rotated-pass', $afterRotatePass['body']);

        // 9. Re-issue child PublicLink, then test unlink requirements & link revocation
        $this->assertJsonOk(
            $this->dispatchAsUser('post', 'publicLink/saveCreateFromAccount/' . $childId . '/0', $user, $linkProfile)
        );
        self::assertSame(1, (int)$this->fetchValue('SELECT COUNT(*) FROM PublicLink WHERE itemId = ' . $childId));

        $noEditPassProfile = (clone $profile)->setAccEditPass(false);
        $unlinkNoPerm = $this->dispatchAsUser(
            'post',
            'account/saveEdit/' . $childId,
            $user,
            $noEditPassProfile,
            [],
            [
                'name' => 'Child Linked Shared',
                'client_id' => '1',
                'category_id' => '1',
                'parent_account_id' => '0',
                'password' => 'independent-pass',
                'password_repeat' => 'independent-pass',
            ]
        );
        self::assertSame('ERROR', $this->decodeJson($unlinkNoPerm['body'])['status'] ?? null);
        self::assertSame($sharedParentId, (int)$this->fetchValue('SELECT parentId FROM Account WHERE id = ' . $childId));
        self::assertSame(1, (int)$this->fetchValue('SELECT COUNT(*) FROM PublicLink WHERE itemId = ' . $childId));

        $unlinkEmptyPass = $this->dispatchAsUser(
            'post',
            'account/saveEdit/' . $childId,
            $user,
            $profile,
            [],
            [
                'name' => 'Child Linked Shared',
                'client_id' => '1',
                'category_id' => '1',
                'parent_account_id' => '0',
                'password' => '',
                'password_repeat' => '',
            ]
        );
        self::assertSame('ERROR', $this->decodeJson($unlinkEmptyPass['body'])['status'] ?? null);
        self::assertSame($sharedParentId, (int)$this->fetchValue('SELECT parentId FROM Account WHERE id = ' . $childId));

        $unlinkOk = $this->dispatchAsUser(
            'post',
            'account/saveEdit/' . $childId,
            $user,
            $profile,
            [],
            [
                'name' => 'Child Unlinked',
                'client_id' => '1',
                'category_id' => '1',
                'parent_account_id' => '0',
                'password' => 'independent-pass',
                'password_repeat' => 'independent-pass',
            ]
        );
        $this->assertJsonOk($unlinkOk, 'Account updated');
        self::assertSame(0, (int)$this->fetchValue('SELECT parentId FROM Account WHERE id = ' . $childId));
        self::assertSame(0, (int)$this->fetchValue('SELECT COUNT(*) FROM PublicLink WHERE itemId = ' . $childId));

        $independentPassRes = $this->dispatchAsUser('post', 'account/viewPass/' . $childId, $user, $profile);
        $this->assertJsonOk($independentPassRes);
        self::assertStringContainsString('independent-pass', $independentPassRes['body']);
    }

    /**
     * @param array<string, mixed> $paramsGet
     * @param array<string, mixed> $paramsPost
     * @param array<string, mixed> $configOverrides
     * @return array{body: string, code: int}
     */
    private function dispatchAsUser(
        string      $method,
        string      $route,
        UserDto     $user,
        ProfileData $profile,
        array       $paramsGet = [],
        array       $paramsPost = [],
        array       $configOverrides = [],
        ?FileCacheService $fileCache = null,
        ?SessionContext $sessionContext = null
    ): array {
        $context = $sessionContext ?? $this->buildSessionContext($user, $profile);
        $configData = self::createConfiguredStub(
            ConfigDataInterface::class,
            array_merge($this->getConfigData(), $configOverrides)
        );
        $configFileService = $this->createStub(ConfigFileService::class);
        $configFileService->method('getConfigData')->willReturn($configData);

        return $this->dispatch(
            $method,
            $route,
            $paramsGet,
            $paramsPost,
            [
                Context::class => $context,
                ConfigFileService::class => $configFileService,
                ConfigDataInterface::class => $configData,
                AclInterface::class => autowire(Acl::class)
                    ->constructorParameter('actions', get(ActionsInterface::class)),
                AccountAclService::class => autowire(AccountAcl::class)
                    ->constructorParameter('fileCache', $fileCache),
            ]
        );
    }

    private function buildSessionContext(UserDto $user, ProfileData $profile, ?string $csrf = null): SessionContext
    {
        $sidStartTime = time();
        $vault = self::createStub(\SP\Domain\Core\Crypt\VaultInterface::class);
        $vault->method('getData')->willReturn(self::MASTER_PASS);
        $vault->method('reKey')->willReturnSelf();
        $accountsCache = null;
        $transient = ['_masterpass' => self::MASTER_PASS];

        $context = self::createStub(SessionContext::class);
        $context->method('isLoggedIn')->willReturn(true);
        $context->method('getAuthCompleted')->willReturn(true);
        $context->method('getUserData')->willReturn($user);
        $context->method('getUserProfile')->willReturn($profile);
        $context->method('getCSRF')->willReturn($csrf);
        $context->method('getSearchFilters')->willReturn(null);
        $context->method('getSidStartTime')->willReturn($sidStartTime);
        $context->method('getVault')->willReturn($vault);
        $context->method('getAccountsCache')->willReturnCallback(static function () use (&$accountsCache) {
            return $accountsCache;
        });
        $context->method('setAccountsCache')->willReturnCallback(static function (array $cache) use (&$accountsCache): void {
            $accountsCache = $cache;
        });
        $context->method('getTrasientKey')->willReturnCallback(
            static fn(string $key, mixed $default = null) => $transient[$key] ?? $default
        );
        $context->method('setTrasientKey')->willReturnCallback(
            static function (string $key, mixed $value) use (&$transient) {
                $transient[$key] = $value;

                return $value;
            }
        );

        return $context;
    }

    private function seedUser(
        PDO         $pdo,
        string      $login,
        int         $userGroupId,
        ProfileData $profile,
        bool        $isAdminApp = false,
        bool        $isAdminAcc = false
    ): UserDto {
        $profileStmt = $pdo->prepare('INSERT INTO UserProfile (name, profile) VALUES (?, ?)');
        $profileStmt->execute(['Profile ' . $login, Serde::serialize($profile)]);
        $profileId = (int)$pdo->lastInsertId();

        $userStmt = $pdo->prepare(
            'INSERT INTO User (name, userGroupId, login, pass, email, userProfileId, isAdminApp, isAdminAcc, isDisabled, hashSalt, isChangePass, isChangedPass, isLdap, isMigrate, lastUpdateMPass, preferences)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, ?, 0, 0, 0, 0, 1528236611, ?)'
        );
        $userStmt->execute([
            'Synthetic ' . $login,
            $userGroupId,
            $login,
            Hash::hashKey('synthetic-pass-' . $login),
            $login . '@example.test',
            $profileId,
            $isAdminApp ? 1 : 0,
            $isAdminAcc ? 1 : 0,
            sha1($login),
            Serde::serialize(new UserPreferences(['lang' => 'en_US'])),
        ]);
        $userId = (int)$pdo->lastInsertId();

        return UserDto::fromModel(UserDataGenerator::factory()->buildUserData())->mutate([
            'id' => $userId,
            'userGroupId' => $userGroupId,
            'userProfileId' => $profileId,
            'login' => $login,
            'ssoLogin' => $login,
            'name' => 'Synthetic ' . $login,
            'email' => $login . '@example.test',
            'lastUpdateMPass' => 1528236611,
            'isAdminApp' => $isAdminApp,
            'isAdminAcc' => $isAdminAcc,
            'isDisabled' => false,
            'isChangePass' => false,
            'isChangedPass' => false,
            'isLdap' => false,
            'isMigrate' => false,
            'preferences' => new UserPreferences(['lang' => 'en_US']),
        ]);
    }

    private function seedAccount(
        PDO    $pdo,
        string $name,
        int    $userId,
        int    $userGroupId,
        string $login,
        int    $isPrivate = 0,
        int    $isPrivateGroup = 0,
        string $url = 'https://example.test',
        string $notes = 'synthetic notes',
        string $plainPass = 'parent-secret-pass',
        int    $parentId = 0,
        int    $passDateChange = 0
    ): int {
        $crypt = new Crypt();
        $key = $crypt->makeSecuredKey(self::MASTER_PASS);
        $encPass = $crypt->encrypt($plainPass, $key, self::MASTER_PASS);

        $stmt = $pdo->prepare(
            'INSERT INTO Account (userGroupId, userId, userEditId, clientId, name, categoryId, login, url, pass, `key`, notes, dateAdd, isPrivate, isPrivateGroup, passDate, passDateChange, parentId)
             VALUES (?, ?, ?, 1, ?, 1, ?, ?, ?, ?, ?, NOW(), ?, ?, UNIX_TIMESTAMP(), ?, ?)'
        );
        $stmt->execute([
            $userGroupId,
            $userId,
            $userId,
            $name,
            $login,
            $url,
            $encPass,
            $key,
            $notes,
            $isPrivate,
            $isPrivateGroup,
            $passDateChange,
            $parentId,
        ]);

        return (int)$pdo->lastInsertId();
    }

    private function seedAccountHistory(
        PDO    $pdo,
        int    $accountId,
        string $name,
        int    $userId,
        int    $userGroupId
    ): int {
        $crypt = new Crypt();
        $key = $crypt->makeSecuredKey(self::MASTER_PASS);
        $encPass = $crypt->encrypt('history-pass', $key, self::MASTER_PASS);

        $stmt = $pdo->prepare(
            'INSERT INTO AccountHistory (accountId, userGroupId, userId, userEditId, clientId, name, categoryId, login, url, pass, `key`, notes, dateAdd, dateEdit, isModify, isDeleted, mPassHash, passDate)
             VALUES (?, ?, ?, ?, 1, ?, 1, ?, ?, ?, ?, ?, NOW(), NOW(), 1, 0, ?, UNIX_TIMESTAMP())'
        );
        $stmt->execute([
            $accountId,
            $userGroupId,
            $userId,
            $userId,
            $name,
            'hist-login',
            'https://hist.example.test',
            $encPass,
            $key,
            'hist notes',
            Hash::hashKey(self::MASTER_PASS),
        ]);

        return (int)$pdo->lastInsertId();
    }

    #[Test]
    public function saveEditPersistsAuditEventForEditedAccount(): void
    {
        $pdo = getDbHandler()->getConnection();
        $profile = (new ProfileData())->setAccView(true)->setAccEdit(true);
        $owner = $this->seedUser($pdo, 'edit_audit_owner', 5, $profile);
        $name = 'Synthetic Edited Audit Target';
        $id = $this->seedAccount($pdo, 'Synthetic Original Audit Target', $owner->id, 5, 'edit-audit-target');

        $auditQuery = $pdo->prepare(
            "SELECT id, userId, login, level, description FROM EventLog WHERE action = 'edit.account' ORDER BY id"
        );
        $auditQuery->execute();
        $auditBefore = $auditQuery->fetchAll(PDO::FETCH_ASSOC);

        $response = $this->dispatchAsUser(
            'post',
            'account/saveEdit/' . $id,
            $owner,
            $profile,
            [],
            [
                'name' => $name,
                'login' => 'edit-audit-target',
                'client_id' => '1',
                'category_id' => '1',
            ],
            ['isLogEnabled' => true, 'getLogEvents' => ['edit.account']]
        );

        self::assertSame(200, $response['code']);
        self::assertSame(
            [
                'status' => 'OK',
                'description' => 'Account updated',
                'data' => ['itemId' => $id, 'nextAction' => 'account/view'],
            ],
            $this->decodeJson($response['body'])
        );

        $auditQuery->execute();
        $auditAfter = $auditQuery->fetchAll(PDO::FETCH_ASSOC);
        self::assertCount(count($auditBefore) + 1, $auditAfter);
        self::assertTrue(
            $auditBefore === array_slice($auditAfter, 0, count($auditBefore)),
            'Existing edit audit rows should be unchanged'
        );
        $event = $auditAfter[count($auditBefore)];
        self::assertSame($owner->id, (int)$event['userId']);
        self::assertSame($owner->login, $event['login']);
        self::assertSame('INFO', $event['level']);
        self::assertTrue(
            implode(PHP_EOL, ['Account updated', 'Account: ' . $name, 'Client: Google']) === $event['description'],
            'The edit audit description should contain only the update message, edited account name and client'
        );
    }

    private function seedPrivacyEditRelatedState(PDO $pdo, int $id, int $ownerId): array
    {
        $this->seedAccountHistory($pdo, $id, 'Earlier Privacy Lock Target', $ownerId, 5);
        $pdo->prepare('INSERT INTO AccountToTag (accountId, tagId) VALUES (?, 1)')->execute([$id]);
        $pdo->prepare(
            "INSERT INTO PublicLink (itemId, hash, userId, typeId, dateAdd, dateExpire)
             VALUES (?, 'synthetic-denied-edit-link', ?, 1, UNIX_TIMESTAMP(), UNIX_TIMESTAMP() + 600)"
        )->execute([$id, $ownerId]);

        return $this->accountDeleteState($id);
    }

    #[Test]
    public function saveEditReturnsValidationErrorForMissingName(): void
    {
        $pdo = getDbHandler()->getConnection();
        $profile = (new ProfileData())->setAccView(true)->setAccEdit(true);
        $owner = $this->seedUser($pdo, 'edit_validation_owner', 5, $profile);
        $id = $this->seedAccount($pdo, 'Synthetic Validation Target', $owner->id, 5, 'edit-validation');

        $response = $this->dispatchAsUser('post', 'account/saveEdit/' . $id, $owner, $profile, [], [
            'name' => '',
            'client_id' => '1',
            'category_id' => '1',
        ]);

        self::assertSame(400, $response['code']);
        self::assertSame(
            ['status' => 'ERROR', 'description' => 'An account name needed', 'data' => null],
            $this->decodeJson($response['body'])
        );
    }

    #[Test]
    public function saveEditReturnsErrorsForActionResourceAndCsrfDenials(): void
    {
        $pdo = getDbHandler()->getConnection();
        $viewOnly = (new ProfileData())->setAccView(true);
        $edit = (new ProfileData())->setAccView(true)->setAccEdit(true);
        $owner = $this->seedUser($pdo, 'edit_http_owner', 5, $edit);
        $reader = $this->seedUser($pdo, 'edit_http_reader', 6, $edit);
        $id = $this->seedAccount($pdo, 'Synthetic HTTP Authorization Target', $owner->id, 5, 'edit-http');
        $pdo->prepare('INSERT INTO AccountToUser (accountId, userId, isEdit) VALUES (?, ?, 0)')
            ->execute([$id, $reader->id]);

        foreach ([
            'action' => [$owner, $viewOnly, null, 200, "You don't have permission to do this operation"],
            'resource' => [$reader, $edit, null, 200, self::DENIED_ACCOUNT],
            'csrf' => [$owner, $edit, $this->buildSessionContext($owner, $edit, 'synthetic-edit-csrf'), 500,
                'Invalid request token'],
        ] as $boundary => [$actor, $profile, $session, $code, $description]) {
            $response = $this->dispatchAsUser(
                'post',
                'account/saveEdit/' . $id,
                $actor,
                $profile,
                [],
                ['name' => 'Synthetic Proposed Edit', 'client_id' => '1', 'category_id' => '1'],
                sessionContext: $session
            );

            self::assertSame($code, $response['code'], $boundary);
            self::assertSame(
                ['status' => 'ERROR', 'description' => $description, 'data' => null],
                $this->decodeJson($response['body']),
                $boundary
            );
        }
    }
}
