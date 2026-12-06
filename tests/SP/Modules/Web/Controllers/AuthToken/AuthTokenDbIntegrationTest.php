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

namespace SP\Tests\Modules\Web\Controllers\AuthToken;

use Klein\Response;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use SP\Core\Acl\Acl;
use SP\Core\Crypt\Csrf;
use SP\Domain\Config\Adapters\ConfigData;
use SP\Domain\Config\Ports\ConfigDataInterface;
use SP\Domain\Config\Ports\ConfigFileService;
use SP\Domain\Core\Acl\AclActionsInterface;
use SP\Domain\Core\Acl\AclInterface;
use SP\Domain\Core\Acl\ActionsInterface;
use SP\Domain\Core\Context\Context;
use SP\Domain\Core\Context\SessionContext;
use SP\Domain\Core\Crypt\CsrfHandler;
use SP\Domain\Crypt\Ports\MasterKeyStore;
use SP\Domain\Crypt\Services\Hash;
use SP\Domain\User\Dtos\UserDto;
use SP\Domain\User\Models\ProfileData;
use SP\Domain\User\Models\User as UserModel;
use SP\Tests\DatabaseIntegrationTestCase;
use SP\Tests\Generators\UserDataGenerator;
use Symfony\Component\DomCrawler\Crawler;

use function DI\autowire;
use function DI\get;
use function SP\Tests\getDbHandler;

/**
 * DB-backed target tests for Web AuthToken ownership, one-time bearer exposure,
 * SQL precedence on multi-action token creation, metadata-preserving edits, and single-token refresh.
 */
#[Group('integration')]
final class AuthTokenDbIntegrationTest extends DatabaseIntegrationTestCase
{
    private const SYNTHETIC_MASTER_KEY = 'synthetic-master-key-authtoken-2026';

    protected function setUp(): void
    {
        parent::setUp();

        self::truncateTable('AuthToken');
        getDbHandler()->getConnection()->exec(
            'DELETE FROM CustomFieldData WHERE moduleId = ' . AclActionsInterface::AUTHTOKEN
        );
    }

    #[Test]
    public function mixedDeleteAuditsOnlySuccessfullyDeletedTokenIds(): void
    {
        $pdo = getDbHandler()->getConnection();
        $owner = $this->seedUser($pdo, 'synthetic_audit_owner', false);
        $other = $this->seedUser($pdo, 'synthetic_audit_other', false);
        $ownId = $this->insertAuthTokenRow($pdo, (int)$owner->id, 'synthetic-audit-token', AclActionsInterface::ACCOUNT_SEARCH, (int)$owner->id);
        $otherId = $this->insertAuthTokenRow($pdo, (int)$other->id, 'synthetic-other-token', AclActionsInterface::TAG_SEARCH, (int)$other->id);
        $config = self::createConfiguredStub(ConfigDataInterface::class, array_merge($this->getConfigData(), [
            'isLogEnabled' => true,
            'getLogEvents' => ['delete.authToken.selection', 'delete.authToken'],
        ]));
        $configFile = self::createStub(ConfigFileService::class);
        $configFile->method('getConfigData')->willReturn($config);
        $audit = static fn() => $pdo->query("SELECT id, action, userId, login, level, description FROM EventLog WHERE action IN ('delete.authToken.selection', 'delete.authToken') ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
        $before = $audit();
        $overrides = [
            Context::class => $this->buildSessionContext($owner),
            MasterKeyStore::class => $this->buildMasterKeyStore(),
            ConfigDataInterface::class => $config,
            ConfigFileService::class => $configFile,
        ];
        $this->insertAuthTokenCustomField($pdo, $ownId, 'synthetic-own-field');
        $this->insertAuthTokenCustomField($pdo, $otherId, 'synthetic-other-field');
        $stateBefore = $this->tokenStateDigest($pdo);
        $denied = $this->dispatch('get', 'authToken/delete', ['items' => [$otherId]], [], $overrides);
        self::assertSame(403, $denied['code']);
        self::assertTrue($before === $audit(), 'Denied selection must preserve audit events');
        self::assertTrue(hash_equals($stateBefore, $this->tokenStateDigest($pdo)), 'Denied selection must preserve token and custom-field state');
        $response = $this->dispatch('get', 'authToken/delete', ['items' => [$ownId, $otherId, 999999]], [], $overrides);
        $json = json_decode($response['body'], true);
        self::assertTrue(($json['status'] ?? null) === 'WARNING', 'Mixed selection must return WARNING');
        self::assertTrue(($json['data']['deleted'] ?? null) === [$ownId], 'Mixed selection must report only the deleted token ID');
        $failed = $json['data']['failed'] ?? null;
        self::assertTrue(
            is_array($failed) && count($failed) === 2,
            'Mixed selection must report exactly two failures'
        );
        self::assertTrue(
            ($failed[$otherId] ?? null) === "You don't have permission to do this operation",
            'Mixed selection must report permission denied for the other user token'
        );
        self::assertTrue(
            ($failed[999999] ?? null) === 'Token not found',
            'Mixed selection must report the missing token ID'
        );
        self::assertSame(0, (int)$pdo->query('SELECT COUNT(*) FROM AuthToken WHERE id = ' . $ownId)->fetchColumn());
        self::assertSame(1, (int)$pdo->query('SELECT COUNT(*) FROM AuthToken WHERE id = ' . $otherId)->fetchColumn());
        $cf = $pdo->prepare('SELECT COUNT(*) FROM CustomFieldData WHERE moduleId = ? AND itemId = ?');
        $cf->execute([AclActionsInterface::AUTHTOKEN, $ownId]);
        self::assertSame(0, (int)$cf->fetchColumn());
        $cf->execute([AclActionsInterface::AUTHTOKEN, $otherId]);
        self::assertSame(1, (int)$cf->fetchColumn());
        $after = $audit();
        self::assertCount(count($before) + 1, $after);
        self::assertTrue($before === array_slice($after, 0, count($before)), 'Existing audit events must be preserved');
        $event = $after[count($before)];
        self::assertTrue($event['action'] === 'delete.authToken.selection', 'Mixed selection must emit only the selection event');
        self::assertSame($owner->id, (int)$event['userId']);
        self::assertTrue($owner->login === $event['login'], 'Audit must identify the actor login');
        self::assertTrue($event['description'] === implode(PHP_EOL, ['Authorizations deleted', 'Authorization IDs: ' . $ownId]), 'Audit must contain only the successfully deleted ID');
        $singleId = $this->insertAuthTokenRow($pdo, (int)$owner->id, 'synthetic-single-token', AclActionsInterface::ACCOUNT_SEARCH, (int)$owner->id);
        $single = $this->dispatch('get', 'authToken/delete/' . $singleId, [], [], $overrides);
        $singleJson = json_decode($single['body'], true);
        self::assertTrue(
            $single['code'] < 400 && ($singleJson['status'] ?? null) === 'OK'
                && ($singleJson['description'] ?? null) === 'Authorization deleted',
            'Single deletion must return the expected success response'
        );
        self::assertSame(0, (int)$pdo->query('SELECT COUNT(*) FROM AuthToken WHERE id = ' . $singleId)->fetchColumn());
        $singleAfter = $audit();
        self::assertCount(count($after) + 1, $singleAfter);
        self::assertTrue($after === array_slice($singleAfter, 0, count($after)), 'Existing single audit rows must be unchanged');
        $event = $singleAfter[count($after)];
        self::assertTrue($event['action'] === 'delete.authToken', 'Single deletion must emit only the row event');
        self::assertSame($owner->id, (int)$event['userId']);
        self::assertTrue($owner->login === $event['login'], 'Audit must identify the actor login');
        self::assertTrue($event['description'] === implode(PHP_EOL, ['Authorization deleted', 'Authorization: ' . $singleId]), 'Single audit must identify the deleted token');
    }

    #[Test]
    public function deleteGetEnforcesOwnershipAclAndSessionBeforeWriting(): void
    {
        $pdo = getDbHandler()->getConnection();
        $owner = $this->seedUser($pdo, 'token_delete_owner', false);
        $other = $this->seedUser($pdo, 'token_delete_other', false);
        $admin = $this->seedUser($pdo, 'token_delete_admin', true);
        $rowId = $this->insertAuthTokenRow($pdo, $owner->id, 'synthetic-row-token', AclActionsInterface::ACCOUNT_SEARCH, $owner->id);
        $selectionId = $this->insertAuthTokenRow($pdo, $owner->id, 'synthetic-selection-token', AclActionsInterface::TAG_SEARCH, $owner->id);
        $this->insertAuthTokenCustomField($pdo, $rowId, 'synthetic-row-field');
        $this->insertAuthTokenCustomField($pdo, $selectionId, 'synthetic-selection-field');

        $stateBefore = $this->tokenStateDigest($pdo);
        $denialMessage = "You don't have permission to do this operation";
        $routes = [
            ['authToken/delete/' . $rowId, []],
            ['authToken/delete', ['items' => [$selectionId]]],
        ];
        $overrides = [
            AclInterface::class => autowire(Acl::class)->constructorParameter('actions', get(ActionsInterface::class)),
            MasterKeyStore::class => $this->buildMasterKeyStore(),
        ];
        $managerProfile = (new ProfileData())->setMgmApiTokens(true);
        $crossUser = $this->buildSessionContext($other, $managerProfile);
        $withoutPermission = $this->buildSessionContext($owner);
        $anonymous = self::createStub(SessionContext::class);
        $anonymous->method('getUserData')->willReturn(new UserDto());
        $incomplete = $this->buildSessionContext($owner, $managerProfile, authCompleted: false);
        $adminContext = $this->buildSessionContext($admin);
        $jsonRequest = ['HTTP_ACCEPT' => 'application/json'];

        foreach ($routes as [$route, $query]) {
            foreach ([[403, $crossUser], [200, $withoutPermission]] as [$status, $context]) {
                $result = $this->dispatch('get', $route, $query, [], $overrides + [Context::class => $context], $jsonRequest);
                $json = json_decode($result['body'], true);
                self::assertSame($status, $result['code']);
                self::assertTrue(
                    ($json['status'] ?? null) === 'ERROR' && ($json['description'] ?? null) === $denialMessage,
                    'GET deletion must report access denied'
                );
                self::assertTrue(
                    hash_equals($stateBefore, $this->tokenStateDigest($pdo)),
                    'Denied role must preserve tokens and custom fields'
                );
            }

            $loggedIn = true;
            $expired = $this->createMock(SessionContext::class);
            $expired->method('getUserData')->willReturn($owner);
            $expired->method('getUserProfile')->willReturn($managerProfile);
            $expired->method('getAuthCompleted')->willReturn(true);
            $expired->method('isLoggedIn')->willReturnCallback(static function () use (&$loggedIn): bool {
                return $loggedIn;
            });
            $expired->method('getLastActivity')->willReturn(time() - 120);
            $expired->method('getSessionTimeout')->willReturn(60);
            $expired->expects(self::once())->method('restart')->willReturnCallback(static function () use (&$loggedIn): void {
                $loggedIn = false;
            });

            foreach ([$anonymous, $incomplete, $expired] as $context) {
                $result = $this->dispatch('get', $route, $query, [], $overrides + [Context::class => $context], $jsonRequest);
                $json = json_decode($result['body'], true);
                self::assertSame(200, $result['code']);
                self::assertTrue(
                    ($json['status'] ?? null) === 10
                        && ($json['description'] ?? null) === 'Session not started or timed out',
                    'Invalid session must return the session-timeout response'
                );
                self::assertTrue(
                    hash_equals($stateBefore, $this->tokenStateDigest($pdo)),
                    'Invalid session must preserve tokens and custom fields'
                );
            }
        }

        foreach ($routes as $index => [$route, $query]) {
            $result = $this->dispatch('get', $route, $query, [], $overrides + [Context::class => $adminContext], $jsonRequest);
            $json = json_decode($result['body'], true);
            $description = $index === 0 ? 'Authorization deleted' : 'Authorizations deleted';
            self::assertSame(200, $result['code']);
            self::assertTrue(
                ($json['status'] ?? null) === 'OK' && ($json['description'] ?? null) === $description,
                'Application administrator must be able to delete another user token'
            );
        }
        $tokens = $pdo->prepare('SELECT COUNT(*) FROM AuthToken WHERE id IN (?, ?)');
        $tokens->execute([$rowId, $selectionId]);
        self::assertSame(0, (int)$tokens->fetchColumn());
        $fields = $pdo->prepare('SELECT COUNT(*) FROM CustomFieldData WHERE moduleId = ? AND itemId IN (?, ?)');
        $fields->execute([AclActionsInterface::AUTHTOKEN, $rowId, $selectionId]);
        self::assertSame(0, (int)$fields->fetchColumn());
    }

    private function tokenStateDigest(PDO $pdo): string
    {
        $snapshot = [];
        foreach (['AuthToken', 'CustomFieldData'] as $table) {
            $rows = array_map('serialize', $pdo->query('SELECT * FROM ' . $table)->fetchAll(PDO::FETCH_ASSOC));
            sort($rows);
            $snapshot[$table] = $rows;
        }
        return hash('sha256', serialize($snapshot));
    }

    #[Test]
    public function nonAdminIsScopedAndDeniedCrossUserAccessWhileAdminCanManageAnyTokenInMariaDb(): void
    {
        $pdo = getDbHandler()->getConnection();

        $userA = $this->seedUser($pdo, 'synthetic_tok_a_' . bin2hex(random_bytes(4)), false);
        $userB = $this->seedUser($pdo, 'synthetic_tok_b_' . bin2hex(random_bytes(4)), false);
        $admin = $this->seedUser($pdo, 'synthetic_tok_adm_' . bin2hex(random_bytes(4)), true);

        $bearerA1 = 'synthetic-bearer-a1-' . bin2hex(random_bytes(12));
        $bearerB1 = 'synthetic-bearer-b1-' . bin2hex(random_bytes(12));
        $bearerB2 = 'synthetic-bearer-b2-' . bin2hex(random_bytes(12));

        $tokenA1Id = $this->insertAuthTokenRow(
            $pdo,
            (int)$userA->id,
            $bearerA1,
            AclActionsInterface::ACCOUNT_SEARCH,
            (int)$userA->id
        );
        $tokenB1Id = $this->insertAuthTokenRow(
            $pdo,
            (int)$userB->id,
            $bearerB1,
            AclActionsInterface::TAG_SEARCH,
            (int)$userB->id
        );
        $tokenB2Id = $this->insertAuthTokenRow(
            $pdo,
            (int)$userB->id,
            $bearerB2,
            AclActionsInterface::CATEGORY_SEARCH,
            (int)$userB->id
        );

        $this->insertAuthTokenCustomField($pdo, $tokenA1Id, 'cf-a1');
        $this->insertAuthTokenCustomField($pdo, $tokenB2Id, 'cf-b2');

        $overridesA = [
            Context::class => $this->buildSessionContext($userA),
            MasterKeyStore::class => $this->buildMasterKeyStore(),
        ];

        // 1. Cross-user view is denied with 403 and never leaks bearer secret; own view masks secret as '***'
        $crossView = $this->dispatch('get', 'authToken/view/' . $tokenB1Id, [], [], $overridesA);
        self::assertSame(403, $crossView['code']);
        self::assertStringNotContainsString($bearerB1, $crossView['body']);

        $ownView = $this->dispatch('get', 'authToken/view/' . $tokenA1Id, [], [], $overridesA);
        $ownViewJson = $this->assertJsonOk($ownView);
        $ownViewHtml = (string)($ownViewJson['data']['html'] ?? '');
        self::assertStringContainsString('***', $ownViewHtml);
        self::assertStringNotContainsString($bearerA1, $ownViewHtml);

        // 2. Non-admin search isolates own rows, renders login column without warnings, and never leaks secrets
        $searchResult = $this->dispatch('get', 'authToken/search', [], [], $overridesA);
        $searchJson = $this->assertJsonOk($searchResult);
        $searchHtml = (string)($searchJson['data']['html'] ?? '');
        self::assertStringContainsString('data-item-id="' . $tokenA1Id . '"', $searchHtml);
        self::assertStringContainsString($userA->login, $searchHtml);
        self::assertStringNotContainsString('data-item-id="' . $tokenB1Id . '"', $searchHtml);
        self::assertStringNotContainsString('data-item-id="' . $tokenB2Id . '"', $searchHtml);
        self::assertStringNotContainsString($bearerA1, $searchHtml);
        self::assertStringNotContainsString($bearerB1, $searchHtml);

        // Parenthesized OR check: searching for userB's login still returns 0 rows for non-admin userA
        $otherSearch = $this->dispatch('get', 'authToken/search', ['search' => $userB->login], [], $overridesA);
        $otherSearchJson = $this->assertJsonOk($otherSearch);
        self::assertStringNotContainsString('data-item-id="' . $tokenB1Id . '"', (string)($otherSearchJson['data']['html'] ?? ''));

        // 3. Cross-user edit and saveEdit are denied (both users=B 400 and users=A 403), leaving MariaDB intact
        $crossEdit = $this->dispatch('get', 'authToken/edit/' . $tokenB1Id, [], [], $overridesA);
        self::assertSame(403, $crossEdit['code']);

        $saveEditOther = $this->dispatch(
            'post',
            'authToken/saveEdit/' . $tokenB1Id,
            [],
            [
                'users' => $userB->id,
                'actions' => AclActionsInterface::CLIENT_SEARCH,
                'pass' => '',
            ],
            $overridesA
        );
        self::assertSame(400, $saveEditOther['code']);

        $saveEditReassign = $this->dispatch(
            'post',
            'authToken/saveEdit/' . $tokenB1Id,
            [],
            [
                'users' => $userA->id,
                'actions' => AclActionsInterface::CLIENT_SEARCH,
                'pass' => '',
            ],
            $overridesA
        );
        self::assertSame(403, $saveEditReassign['code']);

        $rowStmt = $pdo->prepare('SELECT userId, actionId, token FROM AuthToken WHERE id = :id');
        $rowStmt->execute(['id' => $tokenB1Id]);
        $intactRow = $rowStmt->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($intactRow);
        self::assertSame((int)$userB->id, (int)$intactRow['userId']);
        self::assertSame(AclActionsInterface::TAG_SEARCH, (int)$intactRow['actionId']);
        self::assertSame($bearerB1, $intactRow['token']);

        // 4. Cross-user single delete & unauthorized-only batch are denied (403);
        //    mixed batch deletes authorized token + its custom fields while leaving unauthorized ones intact (200 WARNING)
        $crossDelete = $this->dispatch('post', 'authToken/delete/' . $tokenB2Id, [], [], $overridesA);
        self::assertSame(403, $crossDelete['code']);

        $unauthOnlyBatch = $this->dispatch(
            'post',
            'authToken/delete',
            [],
            ['items' => [$tokenB2Id]],
            $overridesA
        );
        self::assertSame(403, $unauthOnlyBatch['code']);

        $mixedBatchDelete = $this->dispatch(
            'post',
            'authToken/delete',
            [],
            ['items' => [$tokenA1Id, $tokenB2Id, 999999]],
            $overridesA
        );
        self::assertSame(200, $mixedBatchDelete['code']);
        $mixedJson = $this->decodeJson($mixedBatchDelete['body']);
        self::assertSame('WARNING', $mixedJson['status'] ?? null);
        self::assertSame([$tokenA1Id], $mixedJson['data']['deleted'] ?? null);
        self::assertArrayHasKey((string)$tokenB2Id, $mixedJson['data']['failed'] ?? []);
        self::assertArrayHasKey('999999', $mixedJson['data']['failed'] ?? []);

        $countTokenA1 = $pdo->prepare('SELECT COUNT(*) FROM AuthToken WHERE id = ?');
        $countTokenA1->execute([$tokenA1Id]);
        self::assertSame(0, (int)$countTokenA1->fetchColumn());

        $countCfA1 = $pdo->prepare('SELECT COUNT(*) FROM CustomFieldData WHERE moduleId = ? AND itemId = ?');
        $countCfA1->execute([AclActionsInterface::AUTHTOKEN, $tokenA1Id]);
        self::assertSame(0, (int)$countCfA1->fetchColumn());

        $countTokenB2 = $pdo->prepare('SELECT COUNT(*) FROM AuthToken WHERE id = ?');
        $countTokenB2->execute([$tokenB2Id]);
        self::assertSame(1, (int)$countTokenB2->fetchColumn());

        $countCfB2 = $pdo->prepare('SELECT COUNT(*) FROM CustomFieldData WHERE moduleId = ? AND itemId = ?');
        $countCfB2->execute([AclActionsInterface::AUTHTOKEN, $tokenB2Id]);
        self::assertSame(1, (int)$countCfB2->fetchColumn());

        // 5. Application admin can view (redacted), search, and delete any user's token (cleaning up its custom fields)
        $overridesAdmin = [
            Context::class => $this->buildSessionContext($admin),
            MasterKeyStore::class => $this->buildMasterKeyStore(),
        ];

        $adminView = $this->dispatch('get', 'authToken/view/' . $tokenB1Id, [], [], $overridesAdmin);
        $adminViewJson = $this->assertJsonOk($adminView);
        self::assertStringContainsString('***', (string)($adminViewJson['data']['html'] ?? ''));
        self::assertStringNotContainsString($bearerB1, (string)($adminViewJson['data']['html'] ?? ''));

        $adminSearch = $this->dispatch('get', 'authToken/search', [], [], $overridesAdmin);
        $adminSearchJson = $this->assertJsonOk($adminSearch);
        self::assertStringNotContainsString('data-item-id="' . $tokenA1Id . '"', (string)($adminSearchJson['data']['html'] ?? ''));
        self::assertStringContainsString('data-item-id="' . $tokenB1Id . '"', (string)($adminSearchJson['data']['html'] ?? ''));

        $adminDelete = $this->dispatch('post', 'authToken/delete/' . $tokenB2Id, [], [], $overridesAdmin);
        $this->assertJsonOk($adminDelete, 'Authorization deleted');
        $countCfB2->execute([AclActionsInterface::AUTHTOKEN, $tokenB2Id]);
        self::assertSame(0, (int)$countCfB2->fetchColumn());
    }

    #[Test]
    public function multiActionTokenCreationGeneratesIndependentSecretsAndRejectsDuplicateScope(): void
    {
        $pdo = getDbHandler()->getConnection();

        $userA = $this->seedUser($pdo, 'synthetic_dup_a_' . bin2hex(random_bytes(4)), false);
        $userB = $this->seedUser($pdo, 'synthetic_dup_b_' . bin2hex(random_bytes(4)), false);

        $overridesA = [
            Context::class => $this->buildSessionContext($userA),
            MasterKeyStore::class => $this->buildMasterKeyStore(),
        ];

        $first = $this->dispatch(
            'post',
            'authToken/saveCreate',
            [],
            [
                'users' => $userA->id,
                'actions' => AclActionsInterface::ACCOUNT_SEARCH,
                'pass' => '',
            ],
            $overridesA
        );
        $firstJson = $this->assertJsonOk($first, 'Authorization added');
        $token1 = (string)($firstJson['data']['token'] ?? '');
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $token1);

        // Second token for user A on a different actionId succeeds with an independent token
        $second = $this->dispatch(
            'post',
            'authToken/saveCreate',
            [],
            [
                'users' => $userA->id,
                'actions' => AclActionsInterface::TAG_SEARCH,
                'pass' => '',
            ],
            $overridesA
        );
        $secondJson = $this->assertJsonOk($second, 'Authorization added');
        $token2 = (string)($secondJson['data']['token'] ?? '');
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $token2);
        self::assertNotSame($token1, $token2);

        // Key-dependent action (ACCOUNT_VIEW) rejects blank password (400) and requires vault when password provided
        $rejectedView = $this->dispatch(
            'post',
            'authToken/saveCreate',
            [],
            [
                'users' => $userA->id,
                'actions' => AclActionsInterface::ACCOUNT_VIEW,
                'pass' => '',
            ],
            $overridesA
        );
        self::assertSame(400, $rejectedView['code']);
        self::assertStringContainsString('Password cannot be blank', $rejectedView['body']);

        $third = $this->dispatch(
            'post',
            'authToken/saveCreate',
            [],
            [
                'users' => $userA->id,
                'actions' => AclActionsInterface::ACCOUNT_VIEW,
                'pass' => 'synthetic-view-pass-2026',
            ],
            $overridesA
        );
        $thirdJson = $this->assertJsonOk($third, 'Authorization added');
        $token3 = (string)($thirdJson['data']['token'] ?? '');
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $token3);
        self::assertNotSame($token2, $token3);

        $vaultStmt = $pdo->prepare('SELECT vault, hash FROM AuthToken WHERE token = :tok');
        $vaultStmt->execute(['tok' => $token3]);
        $viewRow = $vaultStmt->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($viewRow);
        self::assertNotEmpty($viewRow['vault']);
        self::assertNotEmpty($viewRow['hash']);

        // Duplicate (userA, TAG_SEARCH) is rejected with HTTP 400 and no leaked secrets
        $duplicate = $this->dispatch(
            'post',
            'authToken/saveCreate',
            [],
            [
                'users' => $userA->id,
                'actions' => AclActionsInterface::TAG_SEARCH,
                'pass' => '',
            ],
            $overridesA
        );
        self::assertSame(400, $duplicate['code']);
        $dupJson = $this->decodeJson($duplicate['body']);
        self::assertSame('ERROR', $dupJson['status'] ?? null);
        self::assertSame('Authorization already exist', $dupJson['description'] ?? null);
        self::assertNull($dupJson['data']);

        $tokStmt = $pdo->prepare('SELECT token FROM AuthToken WHERE userId = :uid');
        $tokStmt->execute(['uid' => $userA->id]);
        $storedTokens = $tokStmt->fetchAll(PDO::FETCH_COLUMN);
        self::assertCount(3, $storedTokens);
        foreach ($storedTokens as $storedToken) {
            self::assertStringNotContainsString((string)$storedToken, $duplicate['body']);
        }

        // User B can create TAG_SEARCH independently
        $overridesB = [
            Context::class => $this->buildSessionContext($userB),
            MasterKeyStore::class => $this->buildMasterKeyStore(),
        ];
        $otherUserCreate = $this->dispatch(
            'post',
            'authToken/saveCreate',
            [],
            [
                'users' => $userB->id,
                'actions' => AclActionsInterface::TAG_SEARCH,
                'pass' => '',
            ],
            $overridesB
        );
        $this->assertJsonOk($otherUserCreate, 'Authorization added');
    }

    #[Test]
    public function refreshAndScopeChangeRotateOnlyTargetTokenWhileMetadataEditPreservesItInMariaDb(): void
    {
        $pdo = getDbHandler()->getConnection();

        $userA = $this->seedUser($pdo, 'synthetic_ref_a_' . bin2hex(random_bytes(4)), false);
        $userB = $this->seedUser($pdo, 'synthetic_ref_b_' . bin2hex(random_bytes(4)), false);

        $initialTokenA1 = bin2hex(random_bytes(32));
        $initialTokenA2 = bin2hex(random_bytes(32));
        $initialTokenA3 = bin2hex(random_bytes(32));
        $initialTokenB = bin2hex(random_bytes(32));
        $initialHashA = Hash::hashKey('initial-token-pass-a');
        $initialVaultA1 = 'synthetic-initial-vault-1';
        $initialVaultA2 = 'synthetic-initial-vault-2';

        $tokenA1Id = $this->insertAuthTokenRow(
            $pdo,
            (int)$userA->id,
            $initialTokenA1,
            AclActionsInterface::ACCOUNT_VIEW_PASS,
            (int)$userA->id,
            $initialVaultA1,
            $initialHashA
        );
        $tokenA2Id = $this->insertAuthTokenRow(
            $pdo,
            (int)$userA->id,
            $initialTokenA2,
            AclActionsInterface::ACCOUNT_CREATE,
            (int)$userA->id,
            $initialVaultA2,
            $initialHashA
        );
        $tokenA3Id = $this->insertAuthTokenRow(
            $pdo,
            (int)$userA->id,
            $initialTokenA3,
            AclActionsInterface::ACCOUNT_SEARCH,
            (int)$userA->id
        );
        $tokenBId = $this->insertAuthTokenRow(
            $pdo,
            (int)$userB->id,
            $initialTokenB,
            AclActionsInterface::TAG_SEARCH,
            (int)$userB->id
        );

        $overridesA = [
            Context::class => $this->buildSessionContext($userA),
            MasterKeyStore::class => $this->buildMasterKeyStore(),
        ];

        // 1. Metadata-only edit (same actionId, no refresh) preserves existing token and returns data: null
        $metadataEdit = $this->dispatch(
            'post',
            'authToken/saveEdit/' . $tokenA3Id,
            [],
            [
                'users' => $userA->id,
                'actions' => AclActionsInterface::ACCOUNT_SEARCH,
                'pass' => '',
            ],
            $overridesA
        );
        $metadataJson = $this->assertJsonOk($metadataEdit, 'Authorization updated');
        self::assertNull($metadataJson['data']);

        // 2. Scope change rotates only the target token and reveals new secret once
        $scopeEdit = $this->dispatch(
            'post',
            'authToken/saveEdit/' . $tokenA3Id,
            [],
            [
                'users' => $userA->id,
                'actions' => AclActionsInterface::CLIENT_SEARCH,
                'pass' => '',
            ],
            $overridesA
        );
        $scopeJson = $this->assertJsonOk($scopeEdit, 'Authorization updated');
        $rotatedScopeToken = (string)($scopeJson['data']['token'] ?? '');
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $rotatedScopeToken);
        self::assertNotSame($initialTokenA3, $rotatedScopeToken);

        // 3. Explicit refresh rotates ONLY tokenA1, leaving tokenA2 (same user!) and tokenB untouched
        $config = self::createConfiguredStub(ConfigDataInterface::class, array_merge($this->getConfigData(), [
            'isLogEnabled' => true,
            'getLogEvents' => ['edit.authToken', 'refresh.authToken'],
        ]));
        $configFile = self::createStub(ConfigFileService::class);
        $configFile->method('getConfigData')->willReturn($config);
        $readEvents = static fn(): array => $pdo->query(
            "SELECT id, action, userId, login, level, description FROM EventLog
             WHERE action IN ('edit.authToken', 'refresh.authToken') ORDER BY id"
        )->fetchAll(PDO::FETCH_ASSOC);
        $eventsBefore = $readEvents();

        $newTokenPass = 'synthetic-rotated-pass-2026';
        $refreshResult = $this->dispatch(
            'post',
            'authToken/saveEdit/' . $tokenA1Id,
            [],
            [
                'users' => $userA->id,
                'actions' => AclActionsInterface::ACCOUNT_VIEW_PASS,
                'pass' => $newTokenPass,
                'refreshtoken' => 'on',
            ],
            $overridesA + [
                ConfigDataInterface::class => $config,
                ConfigFileService::class => $configFile,
            ]
        );
        $refreshJson = $this->assertJsonOk($refreshResult, 'Authorization updated');
        $rotatedRefreshToken = (string)($refreshJson['data']['token'] ?? '');
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $rotatedRefreshToken);

        $eventsAfter = $readEvents();
        self::assertCount(count($eventsBefore) + 1, $eventsAfter);
        self::assertTrue($eventsBefore === array_slice($eventsAfter, 0, count($eventsBefore)), 'Prior audit rows must be preserved');
        $event = $eventsAfter[count($eventsBefore)];
        self::assertSame('refresh.authToken', $event['action']);
        self::assertSame($userA->id, (int)$event['userId']);
        self::assertSame($userA->login, $event['login']);
        self::assertSame('INFO', $event['level']);
        self::assertTrue(
            $event['description'] === implode(PHP_EOL, ['Authorization updated', 'Authorization: ' . $tokenA1Id]),
            'The refresh event description must identify only the refreshed authorization'
        );

        $fetchStmt = $pdo->prepare('SELECT id, actionId, token, vault, hash FROM AuthToken WHERE id IN (?, ?, ?, ?) ORDER BY id ASC');
        $fetchStmt->execute([$tokenA1Id, $tokenA2Id, $tokenA3Id, $tokenBId]);
        $rows = [];
        foreach ($fetchStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $rows[(int)$row['id']] = $row;
        }

        // tokenA1 was rotated
        self::assertSame($rotatedRefreshToken, $rows[$tokenA1Id]['token']);
        self::assertNotSame($initialTokenA1, $rows[$tokenA1Id]['token']);
        self::assertNotSame($initialVaultA1, $rows[$tokenA1Id]['vault']);
        self::assertTrue(Hash::checkHashKey($newTokenPass, (string)$rows[$tokenA1Id]['hash']));

        // tokenA2 (userA's 2nd token) was NOT affected by refreshing tokenA1
        self::assertSame($initialTokenA2, $rows[$tokenA2Id]['token']);
        self::assertSame($initialVaultA2, $rows[$tokenA2Id]['vault']);
        self::assertSame($initialHashA, $rows[$tokenA2Id]['hash']);

        // tokenA3 reflects scope change + rotated token
        self::assertSame(AclActionsInterface::CLIENT_SEARCH, (int)$rows[$tokenA3Id]['actionId']);
        self::assertSame($rotatedScopeToken, $rows[$tokenA3Id]['token']);

        // User B's token was unaffected
        self::assertSame($initialTokenB, $rows[$tokenBId]['token']);
    }

    #[Test]
    public function expiryDefaultsCapsAdminNoExpiryAndScopeValidationInMariaDb(): void
    {
        $pdo = getDbHandler()->getConnection();
        $user = $this->seedUser($pdo, 'synthetic_exp_u_' . bin2hex(random_bytes(4)), false);
        $admin = $this->seedUser($pdo, 'synthetic_exp_a_' . bin2hex(random_bytes(4)), true);

        $overridesUser = [
            Context::class => $this->buildSessionContext($user),
            MasterKeyStore::class => $this->buildMasterKeyStore(),
        ];
        $overridesAdmin = [
            Context::class => $this->buildSessionContext($admin),
            MasterKeyStore::class => $this->buildMasterKeyStore(),
        ];

        // 1. Default 90-day expiry persisted when omitted
        $before = time();
        $defaultCreate = $this->dispatch(
            'post',
            'authToken/saveCreate',
            [],
            [
                'users' => $user->id,
                'actions' => AclActionsInterface::ACCOUNT_SEARCH,
                'pass' => '',
            ],
            $overridesUser
        );
        $defaultJson = $this->assertJsonOk($defaultCreate, 'Authorization added');
        $after = time();

        $defaultStmt = $pdo->prepare('SELECT id, expireDate FROM AuthToken WHERE token = :tok');
        $defaultStmt->execute(['tok' => $defaultJson['data']['token']]);
        $defaultRow = $defaultStmt->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($defaultRow);
        $defaultExp = (int)$defaultRow['expireDate'];
        self::assertGreaterThanOrEqual($before + 7776000, $defaultExp);
        self::assertLessThanOrEqual($after + 7776000, $defaultExp);

        // 2. Over-max expiry (>365d) rejected (400) for both non-admin and admin
        foreach ([$overridesUser, $overridesAdmin] as $overrides) {
            $overMax = $this->dispatch(
                'post',
                'authToken/saveCreate',
                [],
                [
                    'users' => $user->id,
                    'actions' => AclActionsInterface::TAG_SEARCH,
                    'pass' => '',
                    'expire_date' => date('Y-m-d', strtotime('+366 days')),
                    'expire_date_initial' => '__new__',
                ],
                $overrides
            );
            self::assertSame(400, $overMax['code']);
            self::assertStringContainsString('Expiration date exceeds the maximum allowed lifetime', $overMax['body']);
        }

        // 3. No-expiry denied (403) for non-admin, allowed (200, expireDate IS NULL) for admin
        $userNoExpiry = $this->dispatch(
            'post',
            'authToken/saveCreate',
            [],
            [
                'users' => $user->id,
                'actions' => AclActionsInterface::TAG_SEARCH,
                'pass' => '',
                'no_expiry' => 'on',
            ],
            $overridesUser
        );
        self::assertSame(403, $userNoExpiry['code']);

        $adminNoExpiry = $this->dispatch(
            'post',
            'authToken/saveCreate',
            [],
            [
                'users' => $admin->id,
                'actions' => AclActionsInterface::TAG_SEARCH,
                'pass' => '',
                'no_expiry' => 'on',
            ],
            $overridesAdmin
        );
        $adminNoExpiryJson = $this->assertJsonOk($adminNoExpiry, 'Authorization added');
        $nullStmt = $pdo->prepare('SELECT id, expireDate FROM AuthToken WHERE token = :tok');
        $nullStmt->execute(['tok' => $adminNoExpiryJson['data']['token']]);
        $nullRow = $nullStmt->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($nullRow);
        self::assertNull($nullRow['expireDate']);

        // 4. Lowered system max lifetime (30d) affects new tokens only, while existing 120d token preserves expiry on metadata edit
        $legacyExpireDate = time() + 120 * 86400;
        $legacyId = $this->insertAuthTokenRow(
            $pdo,
            (int)$user->id,
            bin2hex(random_bytes(32)),
            AclActionsInterface::CLIENT_SEARCH,
            (int)$user->id,
            null,
            null,
            $legacyExpireDate
        );

        $loweredConfigOverrides = array_merge($overridesUser, [
            ConfigFileService::class => $this->buildConfigFileServiceOverride(15 * 86400, 30 * 86400),
        ]);

        $newAbove30 = $this->dispatch(
            'post',
            'authToken/saveCreate',
            [],
            [
                'users' => $user->id,
                'actions' => AclActionsInterface::CATEGORY_SEARCH,
                'pass' => '',
                'expire_date' => date('Y-m-d', strtotime('+45 days')),
                'expire_date_initial' => '__new__',
            ],
            $loweredConfigOverrides
        );
        self::assertSame(400, $newAbove30['code']);

        $metadataEditLegacy = $this->dispatch(
            'post',
            'authToken/saveEdit/' . $legacyId,
            [],
            [
                'users' => $user->id,
                'actions' => AclActionsInterface::CLIENT_SEARCH,
                'pass' => '',
            ],
            $loweredConfigOverrides
        );
        $this->assertJsonOk($metadataEditLegacy, 'Authorization updated');

        $legacyStmt = $pdo->prepare('SELECT expireDate FROM AuthToken WHERE id = ?');
        $legacyStmt->execute([$legacyId]);
        self::assertSame($legacyExpireDate, (int)$legacyStmt->fetchColumn());

        // 5. Scope change on legacy 120d token re-applies fresh 30d cap -> rejected (400)
        $scopeChangeLegacy = $this->dispatch(
            'post',
            'authToken/saveEdit/' . $legacyId,
            [],
            [
                'users' => $user->id,
                'actions' => AclActionsInterface::CATEGORY_SEARCH,
                'pass' => '',
            ],
            $loweredConfigOverrides
        );
        self::assertSame(400, $scopeChangeLegacy['code']);

        // 6. Expired tokens remain visible as non-secret audit metadata in search
        $expiredBearer = 'synthetic-expired-audit-' . bin2hex(random_bytes(8));
        $expiredId = $this->insertAuthTokenRow(
            $pdo,
            (int)$user->id,
            $expiredBearer,
            AclActionsInterface::TAG_SEARCH,
            (int)$user->id,
            null,
            null,
            time() - 3600
        );

        $searchRes = $this->dispatch('get', 'authToken/search', [], [], $overridesUser);
        $searchJson = $this->assertJsonOk($searchRes);
        $searchHtml = (string)($searchJson['data']['html'] ?? '');
        self::assertStringContainsString('data-item-id="' . $expiredId . '"', $searchHtml);
        self::assertStringContainsString('Expired', $searchHtml);
        self::assertStringNotContainsString($expiredBearer, $searchHtml);
    }

    #[Test]
    public function saveCreateEnforcesAuthorizationAndReturnsExactSuccessResponse(): void
    {
        $pdo = getDbHandler()->getConnection();
        $actor = $this->seedUser($pdo, 'synthetic_create_actor', false);
        $recipient = $this->seedUser($pdo, 'synthetic_create_target', false);
        $csrf = 'v2.' . bin2hex(random_bytes(32));
        $profile = (new ProfileData())->setMgmApiTokens(true)->setAccView(true);
        $allowed = $this->buildSessionContext($actor, $profile, csrf: $csrf);
        $withoutCreate = $this->buildSessionContext($actor, (new ProfileData())->setAccView(true), csrf: $csrf);
        $incomplete = $this->buildSessionContext($actor, $profile, authCompleted: false, csrf: $csrf);
        $anonymous = self::createStub(SessionContext::class);
        $anonymous->method('getUserData')->willReturn(new UserDto());

        $expired = $this->buildExpiredSessionContext($actor, $profile);

        $overrides = [
            AclInterface::class => autowire(Acl::class)->constructorParameter('actions', get(ActionsInterface::class)),
            CsrfHandler::class => autowire(Csrf::class)->constructorParameter('context', get(Context::class)),
            MasterKeyStore::class => $this->buildMasterKeyStore(),
        ];
        $ajax = ['HTTP_ACCEPT' => 'application/json', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'];
        $headers = $ajax + ['HTTP_X_CSRF' => $csrf];
        $fields = ['users' => $actor->id, 'actions' => AclActionsInterface::ACCOUNT_SEARCH, 'pass' => ''];
        $route = 'authToken/saveCreate';
        $denied = "You don't have permission to do this operation";
        $timeout = ['status' => 10, 'description' => 'Session not started or timed out', 'data' => [], 'messages' => []];
        $error = static fn(string $description, ?string $hint = null): array => [
            'status' => 'ERROR', 'description' => $description, 'data' => $hint,
        ];
        $before = $this->tokenStateDigest($pdo);

        foreach ([
            'anonymous' => [$anonymous, $fields, $headers, 200, $timeout],
            'incomplete authentication' => [$incomplete, $fields, $headers, 200, $timeout],
            'expired session' => [$expired, $fields, $headers, 200, $timeout],
            'missing CSRF' => [$allowed, $fields, $ajax, 500, $error('Invalid request token')],
            'invalid CSRF' => [
                $allowed, $fields, $ajax + ['HTTP_X_CSRF' => 'v2.synthetic-invalid'], 500, $error('Invalid request token'),
            ],
            'missing create permission' => [$withoutCreate, $fields, $headers, 200, $error($denied)],
            'other recipient' => [
                $allowed, array_replace($fields, ['users' => $recipient->id]), $headers, 400, $error($denied),
            ],
            'ungranted action' => [
                $allowed, array_replace($fields, ['actions' => AclActionsInterface::TAG_SEARCH]), $headers, 400, $error($denied),
            ],
            'non-admin no-expiry' => [
                $allowed, $fields + ['no_expiry' => 'on'], $headers, 403, $error($denied, 'Please contact to the administrator'),
            ],
        ] as $case => [$context, $post, $server, $code, $expected]) {
            $result = $this->dispatch('post', $route, [], $post, $overrides + [Context::class => $context], $server);
            self::assertSame($code, $result['code'], $case);
            self::assertTrue($expected === json_decode($result['body'], true), "Unexpected denial response for $case");
            self::assertTrue(hash_equals($before, $this->tokenStateDigest($pdo)), "Denied request wrote state for $case");
        }

        $response = new Response();
        $result = $this->dispatch(
            'post',
            $route,
            [],
            $fields,
            $overrides + [Context::class => $allowed, Response::class => $response],
            $headers
        );
        self::assertSame(200, $result['code']);
        self::assertSame('application/json; charset=utf-8', $response->headers()->get('Content-Type'));
        $json = json_decode($result['body'], true);
        $token = $json['data']['token'] ?? null;
        self::assertTrue(is_string($token) && preg_match('/^[0-9a-f]{64}$/', $token) === 1, 'Expected a generated bearer');
        self::assertTrue(
            ['status' => 'OK', 'description' => 'Authorization added', 'data' => ['token' => $token]] === $json,
            'Successful creation must return only the expected envelope and bearer'
        );
    }

    #[Test]
    #[TestWith([21], 'short actor login')]
    #[TestWith([50], 'maximum-width actor login')]
    public function createPersistsTokenAndCustomFieldAndAuditsOnlySuccessfulCreation(int $loginLength): void
    {
        $pdo = getDbHandler()->getConnection();
        $admin = $this->seedUser($pdo, str_pad('synthetic_token_admin', $loginLength, 'x'), true);
        $recipient = $this->seedUser($pdo, 'synthetic_create_token_recipient', false);
        $definition = $pdo->prepare(
            "INSERT INTO CustomFieldDefinition (name, moduleId, typeId, isEncrypted) VALUES ('Synthetic token field', ?, 1, 0)"
        );
        $definition->execute([AclActionsInterface::AUTHTOKEN]);
        $definitionId = (int)$pdo->lastInsertId();
        $config = self::createConfiguredStub(ConfigDataInterface::class, array_merge($this->getConfigData(), [
            'isLogEnabled' => true,
            'getLogEvents' => ['create.authToken'],
        ]));
        $configFile = self::createStub(ConfigFileService::class);
        $configFile->method('getConfigData')->willReturn($config);
        $overrides = [
            Context::class => $this->buildSessionContext($admin),
            MasterKeyStore::class => $this->buildMasterKeyStore(),
            ConfigDataInterface::class => $config,
            ConfigFileService::class => $configFile,
        ];
        $readEvents = static fn(): array => $pdo->query(
            "SELECT id, action, userId, login, level, description FROM EventLog WHERE action = 'create.authToken' ORDER BY id"
        )->fetchAll(PDO::FETCH_ASSOC);
        $eventsBefore = $readEvents();
        $fields = [
            'users' => $recipient->id,
            'actions' => AclActionsInterface::ACCOUNT_SEARCH,
            'pass' => '',
            'customfield' => [$definitionId => 'Synthetic saved token field'],
        ];

        $before = time();
        $created = $this->dispatch('post', 'authToken/saveCreate', [], $fields, $overrides);
        $after = time();
        self::assertSame(200, $created['code']);
        $json = $this->assertJsonOk($created, 'Authorization added');
        $bearer = $json['data']['token'] ?? null;
        self::assertTrue(is_string($bearer) && preg_match('/^[0-9a-f]{64}$/', $bearer) === 1, 'Expected one generated bearer');

        self::assertSame(1, (int)$pdo->query('SELECT COUNT(*) FROM AuthToken')->fetchColumn());
        $readToken = $pdo->prepare('SELECT * FROM AuthToken WHERE userId = ? AND actionId = ?');
        $readToken->execute([$recipient->id, AclActionsInterface::ACCOUNT_SEARCH]);
        $stored = $readToken->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($stored);
        self::assertSame($recipient->id, (int)$stored['userId']);
        self::assertSame(AclActionsInterface::ACCOUNT_SEARCH, (int)$stored['actionId']);
        self::assertSame($admin->id, (int)$stored['createdBy']);
        self::assertGreaterThanOrEqual($before, (int)$stored['startDate']);
        self::assertLessThanOrEqual($after, (int)$stored['startDate']);
        self::assertGreaterThan((int)$stored['startDate'], (int)$stored['expireDate']);
        self::assertTrue(hash_equals($bearer, (string)$stored['token']), 'Stored bearer must match the generated bearer');
        self::assertTrue($stored['vault'] === null && $stored['hash'] === null, 'Key-independent scope must omit vault data');

        $readFields = $pdo->prepare('SELECT itemId, definitionId, data, `key` FROM CustomFieldData WHERE moduleId = ?');
        $readFields->execute([AclActionsInterface::AUTHTOKEN]);
        self::assertSame([[
            'itemId' => (int)$stored['id'],
            'definitionId' => $definitionId,
            'data' => 'Synthetic saved token field',
            'key' => null,
        ]], $readFields->fetchAll(PDO::FETCH_ASSOC));

        $eventsAfter = $readEvents();
        self::assertCount(count($eventsBefore) + 1, $eventsAfter);
        self::assertSame($eventsBefore, array_slice($eventsAfter, 0, count($eventsBefore)));
        $event = $eventsAfter[count($eventsBefore)];
        self::assertSame('create.authToken', $event['action']);
        self::assertSame($admin->id, (int)$event['userId']);
        self::assertSame($admin->login, $event['login']);
        self::assertSame('INFO', $event['level']);
        self::assertTrue($event['description'] === null, 'Creation event has no description payload');

        $storedState = $this->tokenStateDigest($pdo);
        $fields['customfield'][$definitionId] = 'Synthetic rejected token field';
        $duplicate = $this->dispatch('post', 'authToken/saveCreate', [], $fields, $overrides);
        self::assertSame(400, $duplicate['code']);
        self::assertTrue([
            'status' => 'ERROR',
            'description' => 'Authorization already exist',
            'data' => null,
        ] === $this->decodeJson($duplicate['body']), 'Duplicate scope must produce the expected error without a bearer');
        self::assertTrue(hash_equals($storedState, $this->tokenStateDigest($pdo)), 'Rejected creation must preserve persisted tokens and custom fields');
        self::assertTrue($eventsAfter === $readEvents(), 'Rejected creation must preserve the create audit events');
    }

    #[Test]
    public function createGetRequiresCompleteSessionAndTokenManagementPermission(): void
    {
        $pdo = getDbHandler()->getConnection();
        $actor = $this->seedUser($pdo, 'synthetic_create_form_actor', false);
        $admin = $this->seedUser($pdo, 'synthetic_create_form_admin', true);
        $csrf = 'v2.' . bin2hex(random_bytes(32));
        $profile = (new ProfileData())->setMgmApiTokens(true);
        $manager = $this->buildSessionContext($actor, $profile, csrf: $csrf);
        $inactive = $this->buildExpiredSessionContext($actor, $profile);
        $incomplete = $this->buildSessionContext($actor, $profile, authCompleted: false, csrf: $csrf);
        $withoutPermission = $this->buildSessionContext($actor, csrf: $csrf);
        $administrator = $this->buildSessionContext($admin, csrf: $csrf);
        $anonymous = self::createStub(SessionContext::class);
        $anonymous->method('getUserData')->willReturn(new UserDto());

        $route = 'authToken/create';
        $overrides = [
            AclInterface::class => autowire(Acl::class)->constructorParameter('actions', get(ActionsInterface::class)),
            CsrfHandler::class => autowire(Csrf::class)->constructorParameter('context', get(Context::class)),
            MasterKeyStore::class => $this->buildMasterKeyStore(),
        ];
        $ajax = ['HTTP_ACCEPT' => 'application/json', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'];
        $validHeaders = $ajax + ['HTTP_X_CSRF' => $csrf];
        $timeout = ['status' => 10, 'description' => 'Session not started or timed out', 'data' => [], 'messages' => []];
        $denied = ['status' => 'ERROR', 'description' => "You don't have permission to do this operation", 'data' => null];
        $invalidCsrf = ['status' => 'ERROR', 'description' => 'Invalid request token', 'data' => null];

        foreach ([
            'anonymous' => [$anonymous, $validHeaders, 200, $timeout],
            'incomplete authentication' => [$incomplete, $validHeaders, 200, $timeout],
            'expired session' => [$inactive, $validHeaders, 200, $timeout],
            'missing management permission' => [$withoutPermission, $validHeaders, 200, $denied],
            'missing CSRF' => [$manager, $ajax, 500, $invalidCsrf],
            'invalid CSRF' => [$manager, $ajax + ['HTTP_X_CSRF' => 'v2.synthetic-invalid'], 500, $invalidCsrf],
        ] as $case => [$context, $headers, $code, $expected]) {
            $result = $this->dispatch('get', $route, [], [], $overrides + [Context::class => $context], $headers);
            self::assertSame($code, $result['code'], $case);
            self::assertTrue($expected === json_decode($result['body'], true), "Unexpected denial response for $case");
        }

        foreach ([$anonymous, $incomplete] as $context) {
            $response = new Response();
            $result = $this->dispatch(
                'get', $route, [], [], $overrides + [Context::class => $context, Response::class => $response]
            );
            self::assertSame(302, $result['code']);
            $location = (string)$response->headers()->get('Location');
            parse_str((string)parse_url($location, PHP_URL_QUERY), $query);
            self::assertSame('login', $query['r'] ?? null);
            self::assertStringNotContainsString('frmTokens', $result['body']);
        }

        foreach ([
            'manager' => [$manager, $validHeaders],
            'administrator' => [$administrator, $validHeaders],
            'manager without AJAX header' => [$manager, ['HTTP_ACCEPT' => 'application/json']],
        ] as $case => [$context, $headers]) {
            $response = new Response();
            $result = $this->dispatch(
                'get', $route, [], [], $overrides + [Context::class => $context, Response::class => $response], $headers
            );
            self::assertSame(200, $result['code'], $case);
            self::assertSame('application/json; charset=utf-8', $response->headers()->get('Content-Type'), $case);
            $json = $this->decodeJson($result['body']);
            $html = $json['data']['html'] ?? null;
            self::assertIsString($html, $case);
            self::assertTrue(
                ['status' => 'OK', 'description' => '', 'data' => ['html' => $html]] === $json,
                "Unexpected create form envelope for $case"
            );

            $popup = (new Crawler($html))->filterXPath('//div[@id="box-popup"]');
            self::assertCount(1, $popup, $case);
            $form = $popup->filterXPath(
                './/form[@id="frmTokens" and @method="post"'
                . ' and @data-onsubmit="appMgmt/save" and @data-action-route="authToken/saveCreate"]'
            );
            self::assertCount(1, $form, $case);
            self::assertCount(1, $form->filterXPath(
                './/select[@name="users" and @required and not(@disabled)]/option[@value="' . $actor->id . '"]'
            ), $case);
            self::assertCount(1, $form->filterXPath(
                './/select[@name="actions" and @required and not(@disabled)]'
                . '/option[@value="' . AclActionsInterface::ACCOUNT_SEARCH . '"]'
            ), $case);
            self::assertCount(1, $form->filterXPath('.//input[@name="pass" and @type="password" and not(@value)]'), $case);
            self::assertCount(1, $form->filterXPath('.//input[@name="expire_date" and @type="date" and @value=""]'), $case);
            self::assertCount(
                1, $form->filterXPath('.//input[@name="expire_date_initial" and @type="hidden" and @value="__new__"]'), $case
            );
            self::assertCount(1, $form->filterXPath('.//input[@name="isAjax" and @type="hidden" and @value="1"]'), $case);
            $noExpiry = $form->filterXPath('.//input[@name="no_expiry"]');
            self::assertCount($context->getUserData()->isAdminApp ? 1 : 0, $noExpiry, $case);
            self::assertCount(0, $noExpiry->filterXPath('self::input[@checked or not(@type="checkbox")]'), $case);
            self::assertCount(
                1, $popup->filterXPath('.//button[@form="frmTokens" and not(@disabled) and (not(@type) or @type="submit")]'),
                $case
            );
        }
    }

    #[Test]
    public function editGetEnforcesAuthorizationAndReturnsExactEditForm(): void
    {
        $pdo = getDbHandler()->getConnection();
        $actor = $this->seedUser($pdo, 'synthetic_edit_form_actor', false);
        $other = $this->seedUser($pdo, 'synthetic_edit_form_other', false);
        $admin = $this->seedUser($pdo, 'synthetic_edit_form_admin', true);
        $ownBearer = bin2hex(random_bytes(32));
        $otherBearer = bin2hex(random_bytes(32));
        $expiry = strtotime('2035-09-17 12:00:00 UTC');
        $ownId = $this->insertAuthTokenRow(
            $pdo, $actor->id, $ownBearer, AclActionsInterface::ACCOUNT_SEARCH, $actor->id, expireDate: $expiry
        );
        $otherId = $this->insertAuthTokenRow($pdo, $other->id, $otherBearer, AclActionsInterface::TAG_SEARCH, $other->id);

        $csrf = 'v2.' . bin2hex(random_bytes(32));
        $profile = (new ProfileData())->setMgmApiTokens(true);
        $manager = $this->buildSessionContext($actor, $profile, csrf: $csrf);
        $incomplete = $this->buildSessionContext($actor, $profile, authCompleted: false, csrf: $csrf);
        $expired = $this->buildExpiredSessionContext($actor, $profile);
        $withoutPermission = $this->buildSessionContext($actor, csrf: $csrf);
        $administrator = $this->buildSessionContext($admin, csrf: $csrf);
        $anonymous = self::createStub(SessionContext::class);
        $anonymous->method('getUserData')->willReturn(new UserDto());

        $overrides = [
            AclInterface::class => autowire(Acl::class)->constructorParameter('actions', get(ActionsInterface::class)),
            CsrfHandler::class => autowire(Csrf::class)->constructorParameter('context', get(Context::class)),
            MasterKeyStore::class => $this->buildMasterKeyStore(),
        ];
        $ajax = ['HTTP_ACCEPT' => 'application/json', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'];
        $validHeaders = $ajax + ['HTTP_X_CSRF' => $csrf];
        $timeout = ['status' => 10, 'description' => 'Session not started or timed out', 'data' => [], 'messages' => []];
        $denied = ['status' => 'ERROR', 'description' => "You don't have permission to do this operation", 'data' => null];
        $ownershipDenied = [
            'status' => 'ERROR',
            'description' => "You don't have permission to do this operation",
            'data' => 'Please contact to the administrator',
        ];
        $invalidCsrf = ['status' => 'ERROR', 'description' => 'Invalid request token', 'data' => null];
        $route = 'authToken/edit/';

        foreach ([
            'anonymous' => [$ownId, $anonymous, $validHeaders, 200, $timeout],
            'incomplete authentication' => [$ownId, $incomplete, $validHeaders, 200, $timeout],
            'expired session' => [$ownId, $expired, $validHeaders, 200, $timeout],
            'missing management permission' => [$ownId, $withoutPermission, $validHeaders, 200, $denied],
            'other owner' => [$otherId, $manager, $validHeaders, 403, $ownershipDenied],
            'missing CSRF' => [$ownId, $manager, $ajax, 500, $invalidCsrf],
            'invalid CSRF' => [$ownId, $manager, $ajax + ['HTTP_X_CSRF' => 'v2.synthetic-invalid'], 500, $invalidCsrf],
        ] as $case => [$id, $context, $headers, $code, $expected]) {
            $result = $this->dispatch('get', $route . $id, [], [], $overrides + [Context::class => $context], $headers);
            self::assertSame($code, $result['code'], $case);
            self::assertTrue($expected === json_decode($result['body'], true), "Unexpected denial response for $case");
        }

        foreach ([$anonymous, $incomplete] as $context) {
            $response = new Response();
            $result = $this->dispatch(
                'get', $route . $ownId, [], [], $overrides + [Context::class => $context, Response::class => $response]
            );
            self::assertSame(302, $result['code']);
            parse_str((string)parse_url((string)$response->headers()->get('Location'), PHP_URL_QUERY), $query);
            self::assertSame('login', $query['r'] ?? null);
            self::assertFalse(str_contains($result['body'], 'frmTokens'));
        }

        foreach ([
            'manager editing own token' => [
                $manager, $validHeaders, $ownId, $actor->id, AclActionsInterface::ACCOUNT_SEARCH, '2035-09-17',
            ],
            'administrator editing another user token' => [
                $administrator, $validHeaders, $otherId, $other->id, AclActionsInterface::TAG_SEARCH, '',
            ],
            'manager without AJAX header' => [
                $manager, ['HTTP_ACCEPT' => 'application/json'],
                $ownId, $actor->id, AclActionsInterface::ACCOUNT_SEARCH, '2035-09-17',
            ],
        ] as $case => [$context, $headers, $id, $userId, $actionId, $date]) {
            $response = new Response();
            $result = $this->dispatch(
                'get', $route . $id, [], [], $overrides + [Context::class => $context, Response::class => $response], $headers
            );
            self::assertSame(200, $result['code'], $case);
            self::assertSame('application/json; charset=utf-8', $response->headers()->get('Content-Type'), $case);
            self::assertFalse(str_contains($result['body'], $ownBearer) || str_contains($result['body'], $otherBearer), $case);
            $json = $this->decodeJson($result['body']);
            $html = $json['data']['html'] ?? null;
            self::assertIsString($html, $case);
            self::assertTrue(
                ['status' => 'OK', 'description' => '', 'data' => ['html' => $html]] === $json,
                "Unexpected edit form envelope for $case"
            );

            $popup = (new Crawler($html))->filterXPath('//div[@id="box-popup"]');
            self::assertCount(1, $popup, $case);
            $form = $popup->filterXPath(
                './/form[@id="frmTokens" and @method="post" and @data-onsubmit="appMgmt/save"'
                . ' and @data-action-route="authToken/saveEdit/' . $id . '"]'
            );
            self::assertCount(1, $form, $case);
            foreach (['users' => $userId, 'actions' => $actionId] as $name => $value) {
                $selected = $form->filterXPath(
                    './/select[@name="' . $name . '" and @required and not(@disabled)]/option[@selected]'
                );
                self::assertCount(1, $selected, $case);
                self::assertSame((string)$value, $selected->attr('value'), $case);
            }

            $initialDate = $date === '' ? 'never' : $date;
            self::assertCount(1, $form->filterXPath('.//input[@name="pass" and @type="password" and not(@value)]'), $case);
            self::assertCount(1, $form->filterXPath(
                './/input[@name="expire_date" and @type="date" and @value="' . $date . '"]'
            ), $case);
            self::assertCount(1, $form->filterXPath(
                './/input[@name="expire_date_initial" and @type="hidden" and @value="' . $initialDate . '"]'
            ), $case);
            self::assertCount(1, $form->filterXPath('.//input[@name="refreshtoken" and @type="checkbox" and not(@checked)]'), $case);
            self::assertCount(1, $form->filterXPath('.//input[@name="isAjax" and @type="hidden" and @value="1"]'), $case);
            self::assertCount(
                $context->getUserData()->isAdminApp ? 1 : 0,
                $form->filterXPath('.//input[@name="no_expiry"]'),
                $case
            );
            self::assertCount(
                $date === '' ? 1 : 0,
                $form->filterXPath('.//input[@name="no_expiry" and @type="checkbox" and @checked]'),
                $case
            );
            self::assertCount(
                1, $popup->filterXPath('.//button[@form="frmTokens" and not(@disabled) and (not(@type) or @type="submit")]'),
                $case
            );
        }
    }

    #[Test]
    public function editGetRejectsMissingTokenWithExactResponse(): void
    {
        $admin = $this->seedUser(getDbHandler()->getConnection(), 'synthetic_missing_edit_token', true);
        $csrf = 'v2.' . bin2hex(random_bytes(32));
        $response = new Response();

        $result = $this->dispatch('get', 'authToken/edit/999999', [], [], [
            Context::class => $this->buildSessionContext($admin, csrf: $csrf),
            AclInterface::class => autowire(Acl::class)->constructorParameter('actions', get(ActionsInterface::class)),
            CsrfHandler::class => autowire(Csrf::class)->constructorParameter('context', get(Context::class)),
            MasterKeyStore::class => $this->buildMasterKeyStore(),
            Response::class => $response,
        ], [
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
            'HTTP_X_CSRF' => $csrf,
        ]);

        self::assertSame(500, $result['code']);
        self::assertSame('application/json; charset=utf-8', $response->headers()->get('Content-Type'));
        self::assertSame(
            ['status' => 'ERROR', 'description' => 'Token not found', 'data' => null],
            $this->decodeJson($result['body'])
        );
    }

    #[Test]
    public function saveEditPreservesRejectedStateAndAuditsSuccessfulEdit(): void
    {
        $pdo = getDbHandler()->getConnection();
        $admin = $this->seedUser($pdo, 'synthetic_edit_auditor', true);
        $recipient = $this->seedUser($pdo, 'synthetic_edit_audit_recipient', false);
        $action = AclActionsInterface::ACCOUNT_SEARCH;
        $now = time();
        $bearer = bin2hex(random_bytes(32));
        $id = $this->insertAuthTokenRow(
            $pdo, $recipient->id, $bearer, $action, $admin->id, expireDate: $now + 5 * 86400
        );
        $this->insertAuthTokenRow(
            $pdo, $recipient->id, bin2hex(random_bytes(32)), AclActionsInterface::TAG_SEARCH, $admin->id
        );
        $definition = $pdo->prepare(
            "INSERT INTO CustomFieldDefinition (name, moduleId, typeId, isEncrypted) VALUES ('Synthetic edit audit field', ?, 1, 0)"
        );
        $definition->execute([AclActionsInterface::AUTHTOKEN]);
        $definitionId = (int)$pdo->lastInsertId();
        $field = $pdo->prepare(
            'INSERT INTO CustomFieldData (moduleId, itemId, definitionId, data) VALUES (?, ?, ?, ?)'
        );
        $field->execute([AclActionsInterface::AUTHTOKEN, $id, $definitionId, 'Synthetic initial edit value']);

        $config = self::createConfiguredStub(ConfigDataInterface::class, array_merge($this->getConfigData(), [
            'isLogEnabled' => true,
            'getLogEvents' => ['edit.authToken', 'refresh.authToken'],
            'getAuthTokenDefaultTime' => 15 * 86400,
            'getAuthTokenMaxTime' => 30 * 86400,
        ]));
        $configFile = self::createStub(ConfigFileService::class);
        $configFile->method('getConfigData')->willReturn($config);
        $csrf = 'v2.' . bin2hex(random_bytes(32));
        $overrides = [
            MasterKeyStore::class => $this->buildMasterKeyStore(),
            AclInterface::class => autowire(Acl::class)->constructorParameter('actions', get(ActionsInterface::class)),
            CsrfHandler::class => autowire(Csrf::class)->constructorParameter('context', get(Context::class)),
            ConfigDataInterface::class => $config,
            ConfigFileService::class => $configFile,
        ];
        $ajax = ['HTTP_ACCEPT' => 'application/json', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'];
        $headers = $ajax + ['HTTP_X_CSRF' => $csrf];
        $route = 'authToken/saveEdit/' . $id;
        $readEvents = static fn(): array => $pdo->query(
            "SELECT id, action, userId, login, level, description FROM EventLog
             WHERE action IN ('edit.authToken', 'refresh.authToken') ORDER BY id"
        )->fetchAll(PDO::FETCH_ASSOC);
        $eventsBefore = $readEvents();
        $stateBefore = $this->tokenStateDigest($pdo);

        $updatedExpiry = $now + 10 * 86400;
        $fields = [
            'users' => $recipient->id,
            'actions' => $action,
            'pass' => '',
            'expire_date_unix' => (string)$updatedExpiry,
            'customfield' => [$definitionId => 'Synthetic accepted edit value'],
        ];
        $administrator = $this->buildSessionContext($admin, csrf: $csrf);
        $anonymous = self::createStub(SessionContext::class);
        $anonymous->method('getUserData')->willReturn(new UserDto());
        $sessionError = ['status' => 10, 'description' => 'Session not started or timed out', 'data' => [], 'messages' => []];
        $csrfError = ['status' => 'ERROR', 'description' => 'Invalid request token', 'data' => null];
        $denied = ['status' => 'ERROR', 'description' => "You don't have permission to do this operation", 'data' => null];
        foreach ([
            'anonymous' => [$anonymous, $headers, 200, $sessionError],
            'incomplete authentication' => [$this->buildSessionContext($admin, authCompleted: false, csrf: $csrf), $headers, 200, $sessionError],
            'missing management permission' => [$this->buildSessionContext($recipient, csrf: $csrf), $headers, 200, $denied],
            'missing CSRF' => [$administrator, $ajax, 500, $csrfError],
            'invalid CSRF' => [$administrator, $ajax + ['HTTP_X_CSRF' => 'v2.synthetic-invalid'], 500, $csrfError],
        ] as $case => [$context, $requestHeaders, $status, $expected]) {
            $result = $this->dispatch('post', $route, [], $fields, $overrides + [Context::class => $context], $requestHeaders);
            self::assertSame($status, $result['code'], $case);
            self::assertTrue($expected === $this->decodeJson($result['body']), "Unexpected denial response for $case");
            self::assertTrue(hash_equals($stateBefore, $this->tokenStateDigest($pdo)), "Unexpected token state change for $case");
        }

        $overrides[Context::class] = $administrator;
        $rejectedFields = array_replace($fields, [
            'expire_date_unix' => (string)($now + 45 * 86400),
            'customfield' => [$definitionId => 'Synthetic rejected edit value'],
        ]);
        $rejected = $this->dispatch('post', $route, [], $rejectedFields, $overrides, $headers);
        self::assertSame(400, $rejected['code']);
        self::assertTrue(
            ['status' => 'ERROR', 'description' => 'Expiration date exceeds the maximum allowed lifetime', 'data' => null]
                === $this->decodeJson($rejected['body']),
            'The over-limit expiry must be rejected without returning a bearer'
        );
        self::assertTrue(hash_equals($stateBefore, $this->tokenStateDigest($pdo)), 'Rejection must preserve tokens and custom fields');
        self::assertTrue($eventsBefore === $readEvents(), 'Rejection must preserve edit and refresh audit rows');

        $response = new Response();
        $edited = $this->dispatch('post', $route, [], $fields, $overrides + [Response::class => $response], $headers);
        self::assertSame(200, $edited['code']);
        self::assertSame('application/json; charset=utf-8', $response->headers()->get('Content-Type'));
        self::assertTrue(
            ['status' => 'OK', 'description' => 'Authorization updated', 'data' => null] === $this->decodeJson($edited['body']),
            'Metadata edit must return the success envelope without a bearer'
        );

        $readToken = $pdo->prepare('SELECT userId, actionId, expireDate, token FROM AuthToken WHERE id = ?');
        $readToken->execute([$id]);
        $token = $readToken->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($token);
        self::assertSame($recipient->id, (int)$token['userId']);
        self::assertSame($action, (int)$token['actionId']);
        self::assertSame($updatedExpiry, (int)$token['expireDate']);
        self::assertTrue(hash_equals($bearer, (string)$token['token']), 'Metadata edit must preserve the bearer');
        $readField = $pdo->prepare('SELECT data FROM CustomFieldData WHERE moduleId = ? AND itemId = ? AND definitionId = ?');
        $readField->execute([AclActionsInterface::AUTHTOKEN, $id, $definitionId]);
        self::assertSame('Synthetic accepted edit value', $readField->fetchColumn());

        $eventsAfter = $readEvents();
        self::assertCount(count($eventsBefore) + 1, $eventsAfter);
        self::assertTrue($eventsBefore === array_slice($eventsAfter, 0, count($eventsBefore)), 'Prior audit rows must be preserved');
        $event = $eventsAfter[count($eventsBefore)];
        self::assertSame('edit.authToken', $event['action']);
        self::assertSame($admin->id, (int)$event['userId']);
        self::assertSame($admin->login, $event['login']);
        self::assertSame('INFO', $event['level']);
        self::assertTrue(
            $event['description'] === implode(PHP_EOL, ['Authorization updated', 'Authorization: ' . $id]),
            'The edit event description must identify only the updated authorization'
        );
    }

    private function seedUser(PDO $pdo, string $login, bool $isAdminApp): UserDto
    {
        $stmt = $pdo->prepare(
            'INSERT INTO User (name, userGroupId, login, pass, email, userProfileId, isAdminApp, isAdminAcc, isDisabled, hashSalt, isChangePass, isChangedPass, isLdap, isMigrate)
             VALUES (:name, 1, :login, :pass, :email, 1, :isAdminApp, 0, 0, :salt, 0, 0, 0, 0)'
        );
        $stmt->execute([
            'name' => 'Synthetic ' . $login,
            'login' => $login,
            'pass' => Hash::hashKey('synthetic-user-pass-' . $login),
            'email' => $login . '@example.test',
            'isAdminApp' => $isAdminApp ? 1 : 0,
            'salt' => sha1($login),
        ]);
        $userId = (int)$pdo->lastInsertId();

        return UserDto::fromModel(new UserModel([
            'id' => $userId,
            'userGroupId' => 1,
            'userProfileId' => 1,
            'login' => $login,
            'ssoLogin' => $login,
            'name' => 'Synthetic ' . $login,
            'email' => $login . '@example.test',
            'isAdminApp' => $isAdminApp,
            'isAdminAcc' => false,
            'isDisabled' => false,
            'preferences' => serialize(UserDataGenerator::factory()->buildUserPreferencesData()),
        ]));
    }

    private function insertAuthTokenRow(
        PDO     $pdo,
        int     $userId,
        string  $token,
        int     $actionId,
        int     $createdBy,
        ?string $vault = null,
        ?string $hash = null,
        ?int    $expireDate = null
    ): int {
        $stmt = $pdo->prepare(
            'INSERT INTO AuthToken (userId, token, actionId, createdBy, startDate, expireDate, vault, hash)
             VALUES (:userId, :token, :actionId, :createdBy, UNIX_TIMESTAMP(), :expireDate, :vault, :hash)'
        );
        $stmt->execute([
            'userId' => $userId,
            'token' => $token,
            'actionId' => $actionId,
            'createdBy' => $createdBy,
            'expireDate' => $expireDate,
            'vault' => $vault,
            'hash' => $hash,
        ]);

        return (int)$pdo->lastInsertId();
    }

    private function insertAuthTokenCustomField(PDO $pdo, int $itemId, string $data): void
    {
        $stmt = $pdo->prepare(
            'INSERT INTO CustomFieldData (moduleId, itemId, definitionId, data, `key`)
             VALUES (:moduleId, :itemId, 1, :data, NULL)'
        );
        $stmt->execute([
            'moduleId' => AclActionsInterface::AUTHTOKEN,
            'itemId' => $itemId,
            'data' => $data,
        ]);
    }

    private function buildConfigFileServiceOverride(int $defaultTime, int $maxTime): ConfigFileService
    {
        $configData = self::createConfiguredStub(
            ConfigDataInterface::class,
            array_merge(
                $this->getConfigData(),
                [
                    'getAuthTokenDefaultTime' => $defaultTime,
                    'getAuthTokenMaxTime' => $maxTime,
                ]
            )
        );

        $configFileService = $this->createStub(ConfigFileService::class);
        $configFileService->method('getConfigData')->willReturn($configData);

        return $configFileService;
    }

    private function buildSessionContext(
        UserDto $userDto,
        ?ProfileData $profile = null,
        bool $authCompleted = true,
        ?string $csrf = null
    ): SessionContext {
        $context = self::createStub(SessionContext::class);
        $context->method('isLoggedIn')->willReturn(true);
        $context->method('getAuthCompleted')->willReturn($authCompleted);
        $context->method('getUserData')->willReturn($userDto);
        $context->method('getUserProfile')->willReturn($profile ?? new ProfileData());
        $context->method('getCSRF')->willReturn($csrf);

        return $context;
    }

    private function buildExpiredSessionContext(UserDto $actor, ProfileData $profile): SessionContext
    {
        $loggedIn = true;
        $context = $this->createMock(SessionContext::class);
        $context->method('getUserData')->willReturn($actor);
        $context->method('getUserProfile')->willReturn($profile);
        $context->method('getAuthCompleted')->willReturn(true);
        $context->method('isLoggedIn')->willReturnCallback(static function () use (&$loggedIn): bool {
            return $loggedIn;
        });
        $context->method('getLastActivity')->willReturn(time() - 120);
        $context->method('getSessionTimeout')->willReturn(60);
        $context->expects(self::once())->method('restart')->willReturnCallback(static function () use (&$loggedIn): void {
            $loggedIn = false;
        });

        return $context;
    }

    private function buildMasterKeyStore(): MasterKeyStore
    {
        return new class (self::SYNTHETIC_MASTER_KEY) implements MasterKeyStore {
            public function __construct(private string $key)
            {
            }

            public function get(): string
            {
                return $this->key;
            }

            public function set(string $masterKey): void
            {
                $this->key = $masterKey;
            }

            public function clear(): void
            {
                $this->key = '';
            }
        };
    }
}
