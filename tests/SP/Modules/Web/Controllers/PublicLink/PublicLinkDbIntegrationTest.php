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

namespace SP\Tests\Modules\Web\Controllers\PublicLink;

use Error;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use SP\Core\Acl\Acl;
use SP\Core\Crypt\Csrf;
use SP\Domain\Account\Dtos\PublicLinkKey;
use SP\Domain\Account\Ports\AccountAclService;
use SP\Domain\Account\Ports\PublicLinkRepository;
use SP\Domain\Account\PublickLinkType;
use SP\Domain\Account\Services\AccountAcl;
use SP\Domain\Account\Services\PublicLink as PublicLinkServiceImpl;
use SP\Domain\Common\Adapters\Serde;
use SP\Domain\Common\Models\Simple;
use SP\Domain\Config\Ports\ConfigDataInterface;
use SP\Domain\Config\Ports\ConfigFileService;
use SP\Domain\Core\Acl\AclInterface;
use SP\Domain\Core\Acl\ActionsInterface;
use SP\Domain\Core\Context\Context;
use SP\Domain\Core\Context\SessionContext;
use SP\Domain\Core\Crypt\Crypt;
use SP\Domain\Core\Crypt\CsrfHandler;
use SP\Domain\Core\Crypt\Vault;
use SP\Domain\Core\Exceptions\QueryException;
use SP\Domain\Crypt\Ports\MasterKeyStore;
use SP\Domain\User\Dtos\UserDto;
use SP\Domain\User\Models\ProfileData;
use SP\Tests\DatabaseIntegrationTestCase;
use SP\Tests\Generators\AccountDataGenerator;
use SP\Tests\Generators\UserDataGenerator;
use Symfony\Component\DomCrawler\Crawler;

use function DI\autowire;
use function DI\get;
use function SP\Tests\getDbHandler;

/**
 * DB-backed Web dispatch characterization tests for creator, other-user, and
 * administrator Public Link management with real ACLs, real Account ACLs, and
 * real MariaDB persistence.
 */
#[Group('integration')]
final class PublicLinkDbIntegrationTest extends DatabaseIntegrationTestCase
{
    private const DENIED_OP = 'You don\'t have permission to do this operation';
    private const MASTER_KEY = 'synthetic-master-key-2026';
    private const ACCOUNT_SECRET = 'synthetic-account-secret-2026';

    protected function getConfigData(): array
    {
        return array_merge(
            parent::getConfigData(),
            [
                'isPublinksEnabled' => true,
                'getPublinksMaxTime' => 600,
                'getPublinksMaxViews' => 3,
                'getApplicationUrl' => 'https://example.test/subpath',
            ]
        );
    }

    /**
     * With nullable PublicLink::getUserId(): ?int, both publicLink/saveCreate and
     * publicLink/saveCreateFromAccount fall back to the authenticated creator's userId
     * and persist valid PublicLink rows in MariaDB.
     */
    #[Test]
    public function saveCreateAndSaveCreateFromAccountPersistWithCreatorUserId(): void
    {
        $pdo = getDbHandler()->getConnection();
        $pdo->exec('TRUNCATE TABLE PublicLink');
        $this->seedRealEncryptedPasswordForAccount(1, self::ACCOUNT_SECRET);
        $this->seedRealEncryptedPasswordForAccount(2, self::ACCOUNT_SECRET . '-2');

        $creatorOverrides = $this->realActorOverrides(
            3,
            (new ProfileData())
                ->setAccView(true)
                ->setAccViewPass(true)
                ->setAccPublicLinks(true)
                ->setMgmPublicLinks(true)
        );

        $createResult = $this->dispatch(
            'post',
            'publicLink/saveCreate',
            [],
            ['accountId' => '1', 'notify' => '0'],
            $creatorOverrides
        );
        $this->assertJsonOk($createResult, 'Link created');

        $fromAccResult = $this->dispatch(
            'get',
            'publicLink/saveCreateFromAccount/2/1',
            [],
            [],
            $creatorOverrides
        );
        $this->assertJsonOk($fromAccResult, 'Link created');

        self::assertSame(2, (int) $this->fetchValue('SELECT COUNT(*) FROM PublicLink'));
        self::assertSame(3, (int) $this->fetchValue('SELECT userId FROM PublicLink WHERE itemId = 1'));
        self::assertSame(3, (int) $this->fetchValue('SELECT userId FROM PublicLink WHERE itemId = 2'));

        $createdHash = (string) $this->fetchValue('SELECT hash FROM PublicLink WHERE itemId = 1');
        $visitorResult = $this->dispatch(
            'get',
            'account/viewLink/' . $createdHash,
            [],
            [],
            [Context::class => $this->getUnauthenticatedContext()]
        );
        self::assertSame(200, $visitorResult['code']);
        self::assertStringContainsString(self::ACCOUNT_SECRET, $visitorResult['body']);
        $visitorView = new \Symfony\Component\DomCrawler\Crawler($visitorResult['body']);
        self::assertSame('Google', $visitorView->filterXPath('//input[@id="name"]')->attr('value'));
        self::assertCount(1, $visitorView->filterXPath('//input[@id="password" and @type="password"]'));
        self::assertSame(1, (int) $this->fetchValue('SELECT countViews FROM PublicLink WHERE itemId = 1'));
    }

    /**
     * With real Acl + AccountAcl and real MariaDB persistence:
     * - A non-admin user without mgmPublicLinks (even with accPublicLinks) is denied
     *   publicLink/{search,view,edit,delete} and cannot remove the link in DB.
     * - Another non-admin user (user_b, id=4) holding mgmPublicLinks is scoped to their own
     *   links in search and denied view, edit, refresh, and delete for user_a's link.
     * - The creator (user_a, id=3) holding mgmPublicLinks can search, view, edit, refresh,
     *   and delete their own link.
     * - An admin (id=1) can search, view, edit, refresh, and delete any user's link.
     */
    #[Test]
    public function creatorOtherUserAndAdminManagementAccessWithRealPersistence(): void
    {
        $pdo = getDbHandler()->getConnection();
        $pdo->exec('TRUNCATE TABLE PublicLink');
        $this->seedRealEncryptedPasswordForAccount(1, self::ACCOUNT_SECRET);
        $this->seedRealEncryptedPasswordForAccount(2, self::ACCOUNT_SECRET . '-2');

        [$linkId, $initialHash] = $this->seedRealPublicLinkRow(1, 3, self::ACCOUNT_SECRET);
        [$otherUserLinkId, $otherUserHash] = $this->seedRealPublicLinkRow(2, 4, self::ACCOUNT_SECRET . '-2');

        // Other non-admin user (user_b, id=4) WITHOUT mgmPublicLinks (only accPublicLinks) is denied management routes
        $limitedUserOverrides = $this->realActorOverrides(
            4,
            (new ProfileData())
                ->setAccView(true)
                ->setAccViewPass(true)
                ->setAccPublicLinks(true)
                ->setMgmPublicLinks(false)
        );

        $this->assertJsonDenied($this->dispatch('get', 'publicLink/search', [], [], $limitedUserOverrides), self::DENIED_OP);
        $this->assertJsonDenied($this->dispatch('get', 'publicLink/view/' . $linkId, [], [], $limitedUserOverrides), self::DENIED_OP);
        $this->assertJsonDenied($this->dispatch('get', 'publicLink/edit/' . $linkId, [], [], $limitedUserOverrides), self::DENIED_OP);
        $this->assertJsonDenied($this->dispatch('get', 'publicLink/delete/' . $linkId, [], [], $limitedUserOverrides), self::DENIED_OP);
        self::assertSame(1, (int) $this->fetchValue('SELECT COUNT(*) FROM PublicLink WHERE id = ' . $linkId));

        // Other non-admin user (user_b, id=4) WITH mgmPublicLinks only sees own links and cannot manage user_a's link
        $otherManagerOverrides = $this->realActorOverrides(
            4,
            (new ProfileData())
                ->setAccView(true)
                ->setAccViewPass(true)
                ->setAccPublicLinks(false)
                ->setMgmPublicLinks(true)
        );

        $otherSearchJson = $this->assertJsonOk(
            $this->dispatch('get', 'publicLink/search', [], [], $otherManagerOverrides)
        );
        $otherSearchHtml = (string) ($otherSearchJson['data']['html'] ?? '');
        self::assertStringContainsString('data-item-id="' . $otherUserLinkId . '"', $otherSearchHtml);
        self::assertStringNotContainsString('data-item-id="' . $linkId . '"', $otherSearchHtml);

        // Even a search matching user_a's login or Account 1 name must not bypass userId filter via OR
        $orBypassSearchJson = $this->assertJsonOk(
            $this->dispatch('get', 'publicLink/search', ['search' => 'Google'], [], $otherManagerOverrides)
        );
        self::assertStringNotContainsString('data-item-id="' . $linkId . '"', (string) ($orBypassSearchJson['data']['html'] ?? ''));

        $this->assertJsonDenied($this->dispatch('get', 'publicLink/view/' . $linkId, [], [], $otherManagerOverrides), self::DENIED_OP);
        $this->assertJsonDenied($this->dispatch('get', 'publicLink/edit/' . $linkId, [], [], $otherManagerOverrides), self::DENIED_OP);
        $this->assertJsonDenied($this->dispatch('get', 'publicLink/refresh/' . $linkId, [], [], $otherManagerOverrides), self::DENIED_OP);
        self::assertSame($initialHash, (string) $this->fetchValue('SELECT hash FROM PublicLink WHERE id = ' . $linkId));
        self::assertSame(2, (int) $this->fetchValue('SELECT countViews FROM PublicLink WHERE id = ' . $linkId));

        $this->assertJsonDenied($this->dispatch('get', 'publicLink/delete/' . $linkId, [], [], $otherManagerOverrides), self::DENIED_OP);
        self::assertSame(1, (int) $this->fetchValue('SELECT COUNT(*) FROM PublicLink WHERE id = ' . $linkId));

        // Creator (user_a, id=3) WITH mgmPublicLinks can search (own only), view, edit, refresh, and delete own link
        $creatorOverrides = $this->realActorOverrides(
            3,
            (new ProfileData())
                ->setAccView(true)
                ->setAccViewPass(true)
                ->setAccPublicLinks(true)
                ->setMgmPublicLinks(true)
        );

        $creatorSearchJson = $this->assertJsonOk(
            $this->dispatch('get', 'publicLink/search', [], [], $creatorOverrides)
        );
        $creatorSearchHtml = (string) ($creatorSearchJson['data']['html'] ?? '');
        self::assertStringContainsString('data-item-id="' . $linkId . '"', $creatorSearchHtml);
        self::assertStringNotContainsString('data-item-id="' . $otherUserLinkId . '"', $creatorSearchHtml);

        $creatorViewJson = $this->assertJsonOk(
            $this->dispatch('get', 'publicLink/view/' . $linkId, [], [], $creatorOverrides)
        );
        self::assertStringContainsString($initialHash, (string) ($creatorViewJson['data']['html'] ?? ''));

        $creatorEditJson = $this->assertJsonOk(
            $this->dispatch('get', 'publicLink/edit/' . $linkId, [], [], $creatorOverrides)
        );
        self::assertStringContainsString('saveEdit/' . $linkId, (string) ($creatorEditJson['data']['html'] ?? ''));

        $this->assertJsonOk(
            $this->dispatch('get', 'publicLink/refresh/' . $linkId, [], [], $creatorOverrides),
            'Link updated'
        );
        $refreshedHash = (string) $this->fetchValue('SELECT hash FROM PublicLink WHERE id = ' . $linkId);
        self::assertNotSame($initialHash, $refreshedHash);
        self::assertMatchesRegularExpression('/^[0-9a-f]{60}$/', $refreshedHash);
        self::assertSame(0, (int) $this->fetchValue('SELECT countViews FROM PublicLink WHERE id = ' . $linkId));

        $this->assertJsonOk(
            $this->dispatch('get', 'publicLink/delete/' . $linkId, [], [], $creatorOverrides),
            'Link deleted'
        );
        self::assertSame(0, (int) $this->fetchValue('SELECT COUNT(*) FROM PublicLink WHERE id = ' . $linkId));

        // Creator (user_a, id=3) owns link on Account 1; Admin (id=1) manages, refreshes & deletes it with real ACLs
        $pdo->exec('DELETE FROM PublicLink WHERE id = ' . $otherUserLinkId);
        [$link2Id, $link2Hash] = $this->seedRealPublicLinkRow(2, 3, self::ACCOUNT_SECRET . '-2');

        $adminOverrides = $this->realActorOverrides(1, null);
        $adminSearchJson = $this->assertJsonOk(
            $this->dispatch('get', 'publicLink/search', [], [], $adminOverrides)
        );
        self::assertStringContainsString('data-item-id="' . $link2Id . '"', (string) ($adminSearchJson['data']['html'] ?? ''));

        $adminViewJson = $this->assertJsonOk(
            $this->dispatch('get', 'publicLink/view/' . $link2Id, [], [], $adminOverrides)
        );
        self::assertStringContainsString($link2Hash, (string) ($adminViewJson['data']['html'] ?? ''));

        $this->assertJsonOk(
            $this->dispatch('get', 'publicLink/refresh/' . $link2Id, [], [], $adminOverrides),
            'Link updated'
        );
        self::assertNotSame($link2Hash, (string) $this->fetchValue('SELECT hash FROM PublicLink WHERE id = ' . $link2Id));

        $this->assertJsonOk(
            $this->dispatch('get', 'publicLink/delete/' . $link2Id, [], [], $adminOverrides),
            'Link deleted'
        );
        self::assertSame(0, (int) $this->fetchValue('SELECT COUNT(*) FROM PublicLink WHERE id = ' . $link2Id));
    }

    /**
     * Verify the routed refresh response, persisted changes and audit, then
     * revoke Account access and verify that the rejected refresh preserves state.
     */
    #[Test]
    public function creatorLosingAccountAccessCannotRefreshButRetainsProfileBasedManagement(): void
    {
        $pdo = getDbHandler()->getConnection();
        $pdo->exec('TRUNCATE TABLE PublicLink');
        $this->seedRealEncryptedPasswordForAccount(1, self::ACCOUNT_SECRET);

        $profile = (new ProfileData())
            ->setAccView(true)
            ->setAccViewPass(true)
            ->setAccPublicLinks(true)
            ->setMgmPublicLinks(true);
        $token = 'v2.' . bin2hex(random_bytes(32));
        $creator = $this->realActorOverrides(3, $profile, $token);
        $incomplete = $this->realActorOverrides(3, $profile, $token, false);
        $otherManager = $this->realActorOverrides(4, $profile, $token);
        $limitedProfile = (clone $profile)->setMgmPublicLinks(false)->setAccPublicLinks(false);
        $limited = $this->realActorOverrides(3, $limitedProfile, $token);

        [$linkId] = $this->seedRealPublicLinkRow(1, 3, self::ACCOUNT_SECRET);
        [$otherLinkId] = $this->seedRealPublicLinkRow(2, 4, self::ACCOUNT_SECRET);
        $pdo->exec('UPDATE PublicLink SET dateExpire = 1, maxCountViews = 5 WHERE id = ' . $linkId);

        $config = self::createConfiguredStub(ConfigDataInterface::class, array_replace($this->getConfigData(), [
            'isLogEnabled' => true,
            'getLogEvents' => ['edit.publicLink.refresh'],
        ]));
        $configFile = self::createConfiguredStub(ConfigFileService::class, ['getConfigData' => $config]);
        $dispatch = fn(string $route, array $actor) => $this->dispatch(
            'get',
            $route,
            [],
            [],
            $actor + [
                ConfigFileService::class => $configFile,
                ConfigDataInterface::class => $config,
                CsrfHandler::class => autowire(Csrf::class)->constructorParameter('context', get(Context::class)),
            ],
            ['HTTP_ACCEPT' => 'application/json', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest', 'HTTP_X_CSRF' => $token]
        );

        $reader = getDbHandler()->getConnection();
        $readLinks = static fn() => $reader->query('SELECT * FROM PublicLink ORDER BY id')->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
        $readAccounts = static fn() => $reader->query('SELECT * FROM Account ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        $readAudit = static fn() => $reader->query('SELECT * FROM EventLog ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        $linksBefore = $readLinks();
        $accountsBefore = $readAccounts();
        $auditBefore = $readAudit();

        $route = 'publicLink/refresh/' . $linkId;
        foreach ([
            [$route, [Context::class => $this->getUnauthenticatedContext()], 10, 'Session not started or timed out'],
            [$route, $incomplete, 10, 'Session not started or timed out'],
            [$route, $limited, 'ERROR', self::DENIED_OP],
            [$route, $otherManager, 'ERROR', self::DENIED_OP],
            ['publicLink/refresh/' . ($otherLinkId + 1), $creator, 'ERROR', 'Link not found'],
        ] as [$rejectedRoute, $actor, $status, $message]) {
            self::assertActionResponse($dispatch($rejectedRoute, $actor), 200, $message, $status);
            self::assertTrue($linksBefore === $readLinks(), 'Rejected refresh must preserve all links');
            self::assertTrue($accountsBefore === $readAccounts(), 'Rejected refresh must preserve accounts');
            self::assertTrue($auditBefore === $readAudit(), 'Rejected refresh must preserve audit rows');
        }

        $earliestExpiry = time() + $config->getPublinksMaxTime();
        self::assertActionResponse($dispatch($route, $creator), 200, 'Link updated', 'OK');
        $latestExpiry = time() + $config->getPublinksMaxTime();
        $refreshedLinks = $readLinks();
        self::assertSame(array_keys($linksBefore), array_keys($refreshedLinks));
        $current = $refreshedLinks[$linkId];
        $original = $linksBefore[$linkId];
        self::assertTrue(preg_match('/^[0-9a-f]{60}$/D', $current['hash']) === 1 && $original['hash'] !== $current['hash'], 'Refresh must rotate the link hash');
        self::assertTrue($current['data'] !== null && $original['data'] !== $current['data'], 'Refresh must replace the encrypted payload');
        self::assertGreaterThanOrEqual($earliestExpiry, (int) $current['dateExpire']);
        self::assertLessThanOrEqual($latestExpiry, (int) $current['dateExpire']);
        self::assertSame(0, (int) $current['countViews']);
        self::assertSame($config->getPublinksMaxViews(), (int) $current['maxCountViews']);
        $changed = array_flip(['hash', 'data', 'dateExpire', 'countViews', 'maxCountViews']);
        self::assertTrue(array_diff_key($original, $changed) === array_diff_key($current, $changed), 'Refresh must preserve other link fields');
        self::assertTrue($linksBefore[$otherLinkId] === $refreshedLinks[$otherLinkId], 'Refresh must preserve the unrelated link');
        self::assertTrue($accountsBefore === $readAccounts(), 'Refresh must preserve accounts');

        $auditAfter = $readAudit();
        self::assertCount(count($auditBefore) + 1, $auditAfter);
        self::assertTrue($auditBefore === array_slice($auditAfter, 0, count($auditBefore)), 'Existing audit rows must be unchanged');
        $event = $auditAfter[count($auditBefore)];
        $user = $creator[Context::class]->getUserData();
        self::assertTrue(
            $event['action'] === 'edit.publicLink.refresh' && (int) $event['userId'] === $user->id
            && $event['login'] === $user->login && $event['level'] === 'INFO' && $event['description'] === null,
            'Refresh audit must record the action and actor without link data'
        );

        // Revoke the creator's access to Account 1 before retrying the refresh.
        $pdo->exec('UPDATE Account SET isPrivate = 1, isPrivateGroup = 1, userId = 1, userGroupId = 1 WHERE id = 1');
        $privateAccounts = $readAccounts();
        self::assertActionResponse($dispatch($route, $creator), 200, "You don't have permission to access this account", 'ERROR');
        self::assertTrue($refreshedLinks === $readLinks(), 'Account denial must preserve the refreshed and unrelated links');
        self::assertTrue($privateAccounts === $readAccounts(), 'Account denial must preserve accounts');
        self::assertTrue($auditAfter === $readAudit(), 'Account denial must preserve audit rows');

        // The creator retains profile-based management access after losing Account access.
        $view = $dispatch('publicLink/view/' . $linkId, $creator);
        $viewJson = json_decode($view['body'], true);
        self::assertSame(200, $view['code']);
        self::assertTrue(
            ($viewJson['status'] ?? null) === 'OK' && str_contains((string) ($viewJson['data']['html'] ?? ''), $current['hash']),
            'Management view must render the refreshed link'
        );
        self::assertActionResponse($dispatch('publicLink/delete/' . $linkId, $creator), 200, 'Link deleted', 'OK');
        self::assertSame(0, (int) $this->fetchValue('SELECT COUNT(*) FROM PublicLink WHERE id = ' . $linkId));
    }

    #[Test]
    public function batchDeleteIsTransactionalOwnershipCheckedAndDeduplicated(): void
    {
        $pdo = getDbHandler()->getConnection();
        $pdo->exec('TRUNCATE TABLE PublicLink');
        [$unrelatedId] = $this->seedRealPublicLinkRow(1, 1, self::ACCOUNT_SECRET);
        [$rowId] = $this->seedRealPublicLinkRow(2, 3, self::ACCOUNT_SECRET);
        [$firstSelectionId] = $this->seedRealPublicLinkRow(3, 3, self::ACCOUNT_SECRET);
        [$secondSelectionId] = $this->seedRealPublicLinkRow(4, 3, self::ACCOUNT_SECRET);
        $missingId = $secondSelectionId + 1;
        $token = 'v2.' . bin2hex(random_bytes(32));
        $creator = $this->realActorOverrides(3, (new ProfileData())->setMgmPublicLinks(true), $token);
        $limited = $this->realActorOverrides(3, (new ProfileData())->setAccPublicLinks(true), $token);
        $incomplete = $this->realActorOverrides(3, (new ProfileData())->setMgmPublicLinks(true), $token, false);

        $config = self::createConfiguredStub(ConfigDataInterface::class, array_replace($this->getConfigData(), [
            'isLogEnabled' => true,
            'getLogEvents' => ['delete.publicLink', 'delete.publicLink.selection'],
        ]));
        $configFile = self::createConfiguredStub(ConfigFileService::class, ['getConfigData' => $config]);
        $dispatch = fn(string $route, array $query, array $actor, ?string $headerToken) => $this->dispatch(
            'get',
            $route,
            $query,
            [],
            $actor + [
                ConfigFileService::class => $configFile,
                ConfigDataInterface::class => $config,
                CsrfHandler::class => autowire(Csrf::class)->constructorParameter('context', get(Context::class)),
            ],
            ['HTTP_ACCEPT' => 'application/json', 'HTTP_X_CSRF' => $headerToken ?? '']
        );

        $reader = getDbHandler()->getConnection();
        $readLinks = static function () use ($reader): array {
            $digests = [];
            foreach ($reader->query('SELECT * FROM PublicLink ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $digests[(int) $row['id']] = hash('sha256', serialize($row));
            }

            return $digests;
        };
        $readAccounts = static fn() => hash('sha256', serialize(
            $reader->query('SELECT * FROM Account ORDER BY id')->fetchAll(PDO::FETCH_ASSOC)
        ));
        $readAudit = static fn() => $reader->query('SELECT * FROM EventLog ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        $expectedLinks = $readLinks();
        $expectedAccounts = $readAccounts();
        $expectedAudit = $readAudit();

        $selectionRoute = 'publicLink/delete';
        foreach ([
            [$selectionRoute . '/' . $rowId, [], [$rowId], 'delete.publicLink', 'Link deleted'],
            [$selectionRoute, ['items' => [$firstSelectionId, $firstSelectionId, $secondSelectionId]],
                [$firstSelectionId, $secondSelectionId], 'delete.publicLink.selection', 'Links deleted'],
        ] as [$route, $query, $deletedIds, $action, $description]) {
            $rejections = [
                [$route, $query, [Context::class => $this->getUnauthenticatedContext()], $token, 200, 'Session not started or timed out', 10],
                [$route, $query, $incomplete, $token, 200, 'Session not started or timed out', 10],
                [$route, $query, $creator, null, 403, 'Invalid request token', 'ERROR'],
                [$route, $query, $creator, 'v2.' . bin2hex(random_bytes(32)), 403, 'Invalid request token', 'ERROR'],
                [$route, $query, $limited, $token, 200, self::DENIED_OP, 'ERROR'],
            ];
            if ($route === $selectionRoute) {
                $rejections[] = [$route, ['items' => []], $creator, $token, 200, 'Error while removing the links', 'ERROR'];
                $rejections[] = [$route, ['items' => [$firstSelectionId, $firstSelectionId, $missingId]], $creator, $token, 200, 'Link not found', 'ERROR'];
                $rejections[] = [$route, ['items' => [$firstSelectionId, $firstSelectionId, $unrelatedId]], $creator, $token, 200, self::DENIED_OP, 'ERROR'];
            } else {
                $rejections[] = [$selectionRoute . '/' . $missingId, [], $creator, $token, 200, 'Link not found', 'ERROR'];
                $rejections[] = [$selectionRoute . '/' . $unrelatedId, [], $creator, $token, 200, self::DENIED_OP, 'ERROR'];
            }

            foreach ($rejections as [$rejectedRoute, $rejectedQuery, $actor, $headerToken, $code, $message, $status]) {
                self::assertActionResponse(
                    $dispatch($rejectedRoute, $rejectedQuery, $actor, $headerToken),
                    $code,
                    $message,
                    $status
                );
                self::assertTrue($expectedLinks === $readLinks(), 'Rejected deletion must preserve every link');
                self::assertTrue($expectedAccounts === $readAccounts(), 'Rejected deletion must preserve accounts');
                self::assertTrue($expectedAudit === $readAudit(), 'Rejected deletion must preserve audit rows');
            }

            self::assertActionResponse($dispatch($route, $query, $creator, $token), 200, $description, 'OK');
            foreach ($deletedIds as $deletedId) {
                unset($expectedLinks[$deletedId]);
            }
            self::assertTrue($expectedLinks === $readLinks(), 'Only requested links must be deleted');
            self::assertTrue($expectedAccounts === $readAccounts(), 'Deletion must preserve accounts');

            $audit = $readAudit();
            self::assertCount(count($expectedAudit) + 1, $audit);
            self::assertTrue($expectedAudit === array_slice($audit, 0, count($expectedAudit)), 'Existing audit rows must be unchanged');
            $event = $audit[count($expectedAudit)];
            $actor = $creator[Context::class]->getUserData();
            self::assertTrue(
                $event['action'] === $action && (int) $event['userId'] === $actor->id
                && $event['login'] === $actor->login && $event['level'] === 'INFO',
                'Deletion audit must identify the action and actor'
            );
            $auditDescription = $route === $selectionRoute ? $description : $description . PHP_EOL . 'Link: ' . $rowId;
            self::assertTrue($event['description'] === $auditDescription, 'Unexpected deletion audit description');
            $expectedAudit = $audit;
        }
    }

    private static function assertActionResponse(array $response, int $code, string $description, int|string $status): void
    {
        self::assertSame($code, $response['code'], $description);
        $expected = ['status' => $status, 'description' => $description, 'data' => $status === 10 ? [] : null];
        if ($status === 10) {
            $expected['messages'] = [];
        }
        self::assertTrue(json_decode($response['body'], true) === $expected, 'Unexpected envelope for: ' . $description);
    }

    /**
     * End-to-end check of the generated URL and management view against MariaDB:
     * - publicLink/view/<id> succeeds with rendered HTML (no SelectItemAdapter error),
     * - PublicLink::getLinkForHash('https://example.test/subpath', $hash) points to
     *   index.php?r=account/viewLink/<hash>,
     * - dispatching the generated URL as an anonymous visitor discloses the decrypted
     *   synthetic secret and increments countViews in MariaDB.
     */
    #[Test]
    public function endToEndGeneratedPublicLinkUrlVsAccountViewLink(): void
    {
        $pdo = getDbHandler()->getConnection();
        $pdo->exec('TRUNCATE TABLE PublicLink');
        $this->seedRealEncryptedPasswordForAccount(1, self::ACCOUNT_SECRET);

        [$linkId, $hash] = $this->seedRealPublicLinkRow(
            1,
            1,
            self::ACCOUNT_SECRET,
            'aa' . str_repeat('b0', 29)
        );
        $adminOverrides = $this->realActorOverrides(1, null);

        $viewRes = $this->dispatch('get', 'publicLink/view/' . $linkId, [], [], $adminOverrides);
        $viewResJson = $this->assertJsonOk($viewRes);
        self::assertStringContainsString($hash, (string) ($viewResJson['data']['html'] ?? ''));

        $generatedUrl = PublicLinkServiceImpl::getLinkForHash('https://example.test/subpath', $hash);
        self::assertSame('https://example.test/subpath/index.php?r=account/viewLink/' . $hash, $generatedUrl);
        self::assertStringContainsString($generatedUrl, (string) ($viewResJson['data']['html'] ?? ''));

        parse_str((string) parse_url($generatedUrl, PHP_URL_QUERY), $params);

        $visitorResult = $this->dispatch(
            'get',
            $params['r'],
            [],
            [],
            [Context::class => $this->getUnauthenticatedContext()]
        );
        self::assertSame(200, $visitorResult['code']);
        self::assertStringContainsString(self::ACCOUNT_SECRET, $visitorResult['body']);
        self::assertSame(3, (int) $this->fetchValue('SELECT countViews FROM PublicLink WHERE id = ' . $linkId));
    }

    #[Test]
    public function accountPublicLinkGetCreationPersistsAndAuditsOnlyAuthorizedRequests(): void
    {
        $this->verifyPublicLinkCreation('get', 'create.publicLink.account');
    }

    #[Test]
    public function publicLinkPostCreationValidatesPersistsAndAudits(): void
    {
        $this->verifyPublicLinkCreation('post', 'create.publicLink');
    }

    private function verifyPublicLinkCreation(string $method, string $eventAction): void
    {
        $pdo = getDbHandler()->getConnection();
        $pdo->exec('TRUNCATE TABLE PublicLink');
        // Account 2 inherits its password from Account 1.
        $this->seedRealEncryptedPasswordForAccount(1, self::ACCOUNT_SECRET);
        $this->seedRealPublicLinkRow(1, 4, self::ACCOUNT_SECRET);
        $pdo->exec('UPDATE Account SET isPrivate = 1, isPrivateGroup = 1, userId = 1, userGroupId = 1 WHERE id = 3');
        $missingAccountId = (int) $pdo->query('SELECT MAX(id) + 1 FROM Account')->fetchColumn();

        $profile = (new ProfileData())->setAccView(true)->setAccViewPass(true)->setAccPublicLinks(true);
        $token = 'v2.' . bin2hex(random_bytes(32));
        $creator = $this->realActorOverrides(3, $profile, $token);
        $incomplete = $this->realActorOverrides(3, $profile, $token, false);
        $noCreate = $this->realActorOverrides(3, (clone $profile)->setAccPublicLinks(false), $token);
        $noPasswordView = $this->realActorOverrides(3, (clone $profile)->setAccViewPass(false), $token);

        $config = self::createConfiguredStub(ConfigDataInterface::class, array_replace($this->getConfigData(), [
            'isLogEnabled' => true,
            'getLogEvents' => [$eventAction],
        ]));
        $configFile = self::createConfiguredStub(ConfigFileService::class, ['getConfigData' => $config]);
        $isPost = $method === 'post';
        $dispatch = function (?int $accountId, array $actor, bool $sendToken = true) use (
            $method, $isPost, $configFile, $config, $token
        ): array {
            $route = $isPost ? 'publicLink/saveCreate' : 'publicLink/saveCreateFromAccount/' . $accountId . '/1';
            $post = $isPost && $accountId !== null ? ['accountId' => (string) $accountId, 'notify' => 'on'] : [];

            return $this->dispatch($method, $route, [], $post, $actor + [
                ConfigFileService::class => $configFile,
                ConfigDataInterface::class => $config,
                CsrfHandler::class => autowire(Csrf::class)->constructorParameter('context', get(Context::class)),
            ], [
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
                'HTTP_X_CSRF' => $sendToken ? $token : '',
            ]);
        };

        $reader = getDbHandler()->getConnection();
        $readLinks = static fn() => $reader->query('SELECT * FROM PublicLink ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        $readAccounts = static fn() => $reader->query('SELECT * FROM Account ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        $readAudit = static fn() => $reader->query('SELECT * FROM EventLog ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        $linksBefore = $readLinks();
        $accountsBefore = $readAccounts();
        $auditBefore = $readAudit();

        $accountDenied = "You don't have permission to access this account";
        $rejections = [
            [2, [Context::class => $this->getUnauthenticatedContext()], true, 200, 10, 'Session not started or timed out'],
            [2, $incomplete, true, 200, 10, 'Session not started or timed out'],
            [2, $noCreate, true, 200, 'ERROR', self::DENIED_OP],
            [2, $noPasswordView, true, 200, 'ERROR', $accountDenied],
            [3, $creator, true, 200, 'ERROR', $accountDenied],
            [$missingAccountId, $creator, true, 200, 'ERROR', $accountDenied],
        ];
        if ($isPost) {
            $rejections[] = [null, $creator, true, 200, 'ERROR', 'An account is needed'];
            $rejections[] = [2, $creator, false, 500, 'ERROR', 'Invalid request token'];
        }
        foreach ($rejections as [$accountId, $actor, $sendToken, $httpCode, $status, $message]) {
            self::assertActionResponse($dispatch($accountId, $actor, $sendToken), $httpCode, $message, $status);
            self::assertTrue($linksBefore === $readLinks(), 'Rejected creation must preserve all links');
            self::assertTrue($accountsBefore === $readAccounts(), 'Rejected creation must preserve accounts');
            self::assertTrue($auditBefore === $readAudit(), 'Rejected creation must preserve audit rows');
        }

        $earliestExpiry = time() + $config->getPublinksMaxTime();
        self::assertActionResponse($dispatch(2, $creator), 200, 'Link created', 'OK');
        $latestExpiry = time() + $config->getPublinksMaxTime();
        $linksAfter = $readLinks();
        self::assertCount(count($linksBefore) + 1, $linksAfter);
        self::assertTrue($linksBefore === array_slice($linksAfter, 0, count($linksBefore)), 'Existing links must be unchanged');
        $link = $linksAfter[count($linksBefore)];
        $user = $creator[Context::class]->getUserData();
        self::assertSame(2, (int) $link['itemId']);
        self::assertSame($user->id, (int) $link['userId']);
        self::assertSame(PublickLinkType::Account->value, (int) $link['typeId']);
        self::assertSame(1, (int) $link['notify']);
        self::assertGreaterThanOrEqual($earliestExpiry, (int) $link['dateExpire']);
        self::assertLessThanOrEqual($latestExpiry, (int) $link['dateExpire']);
        self::assertSame(0, (int) $link['countViews']);
        self::assertSame($config->getPublinksMaxViews(), (int) $link['maxCountViews']);
        self::assertTrue(preg_match('/^[0-9a-f]{60}$/D', $link['hash']) === 1, 'Expected a generated link hash');
        self::assertTrue(is_string($link['data']) && $link['data'] !== '', 'Expected a persisted link payload');
        self::assertTrue($accountsBefore === $readAccounts(), 'Link creation must preserve accounts');

        $auditAfter = $readAudit();
        self::assertCount(count($auditBefore) + 1, $auditAfter);
        self::assertTrue($auditBefore === array_slice($auditAfter, 0, count($auditBefore)), 'Existing audit rows must be unchanged');
        $event = $auditAfter[count($auditBefore)];
        self::assertTrue(
            $event['action'] === $eventAction && (int) $event['userId'] === $user->id
            && $event['login'] === $user->login && $event['level'] === 'INFO' && $event['description'] === null,
            'Account link creation audit must identify the action and actor without link data'
        );

        self::assertActionResponse($dispatch(2, $creator), 200, 'Link already created', 'ERROR');
        self::assertTrue($linksAfter === $readLinks(), 'Duplicate creation must preserve all links');
        self::assertTrue($accountsBefore === $readAccounts(), 'Duplicate creation must preserve accounts');
        self::assertTrue($auditAfter === $readAudit(), 'Duplicate creation must preserve audit rows');
    }

    #[Test]
    public function searchRequiresAnAuthorizedSessionAndReturnsOnlyExpectedRows(): void
    {
        $pdo = getDbHandler()->getConnection();
        $pdo->exec('TRUNCATE TABLE PublicLink');
        [$firstLinkId] = $this->seedRealPublicLinkRow(1, 3, self::ACCOUNT_SECRET);
        [$secondLinkId] = $this->seedRealPublicLinkRow(2, 4, self::ACCOUNT_SECRET);

        $reader = getDbHandler()->getConnection();
        $readState = static fn() => [
            $reader->query('SELECT * FROM PublicLink ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
            $reader->query('SELECT * FROM Account ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
        ];
        $before = $readState();
        $profile = (new ProfileData())->setMgmPublicLinks(true);
        $manager = $this->realActorOverrides(4, $profile);
        $dispatch = fn(array $actor, array $query = []) => $this->dispatch(
            'get',
            'publicLink/search',
            $query,
            [],
            $actor,
            ['HTTP_ACCEPT' => 'application/json']
        );

        foreach ([
            [Context::class => $this->getUnauthenticatedContext()],
            $this->realActorOverrides(4, $profile, authCompleted: false),
        ] as $actor) {
            self::assertActionResponse($dispatch($actor), 200, 'Session not started or timed out', 10);
            self::assertTrue($before === $readState(), 'Session rejection must preserve links and accounts');
        }
        $noManagement = $this->realActorOverrides(4, (new ProfileData())->setAccPublicLinks(true));
        self::assertActionResponse($dispatch($noManagement), 200, self::DENIED_OP, 'ERROR');
        self::assertTrue($before === $readState(), 'ACL rejection must preserve links and accounts');

        $admin = $this->realActorOverrides(1, null);
        foreach ([
            [$manager, [], [$secondLinkId]],
            [$manager, ['search' => 'Apple'], [$secondLinkId]],
            [$manager, ['search' => 'Google'], []],
            [$admin, [], [$firstLinkId, $secondLinkId]],
            [$admin, ['search' => 'Google'], [$firstLinkId]],
        ] as [$actor, $query, $expectedIds]) {
            $response = $dispatch($actor, $query);
            self::assertSame(200, $response['code']);
            $json = json_decode($response['body'], true);
            $html = $json['data']['html'] ?? null;
            self::assertTrue(is_string($html) && trim($html) !== '', 'Expected a rendered search result');
            self::assertTrue(
                $json === ['status' => 'OK', 'description' => '', 'data' => ['html' => $html]],
                'Unexpected search success envelope'
            );
            $ids = (new Crawler($html))
                ->filterXPath('//tr[@data-item-id]')
                ->each(static fn(Crawler $row): int => (int) $row->attr('data-item-id'));
            sort($ids);
            self::assertSame($expectedIds, $ids);
            self::assertTrue($before === $readState(), 'Search results must preserve links and accounts');
        }

        $repository = self::createStub(PublicLinkRepository::class);
        $repository->method('search')->willThrowException(QueryException::error('Synthetic search storage failure'));
        $failedSearch = $dispatch($manager + [PublicLinkRepository::class => $repository], ['search' => 'Apple']);
        self::assertActionResponse($failedSearch, 500, 'Internal error', 'ERROR');
        self::assertTrue($before === $readState(), 'A storage failure must preserve links and accounts');
    }

    #[Test]
    public function managedViewRequiresAnAuthorizedSessionAndRendersTheStoredLink(): void
    {
        $pdo = getDbHandler()->getConnection();
        $pdo->exec('TRUNCATE TABLE PublicLink');
        [$linkId] = $this->seedRealPublicLinkRow(1, 3, self::ACCOUNT_SECRET);
        [$otherLinkId] = $this->seedRealPublicLinkRow(2, 4, self::ACCOUNT_SECRET . '-2');

        $reader = getDbHandler()->getConnection();
        $readLinks = static fn() => $reader->query('SELECT * FROM PublicLink ORDER BY id')
            ->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
        $readAccounts = static fn() => $reader->query('SELECT * FROM Account ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        $linksBefore = $readLinks();
        $accountsBefore = $readAccounts();
        $assertPreserved = static function () use ($readLinks, $readAccounts, $linksBefore, $accountsBefore): void {
            self::assertTrue($linksBefore === $readLinks(), 'Management view must preserve links and visit counters');
            self::assertTrue($accountsBefore === $readAccounts(), 'Management view must preserve accounts');
        };

        $profile = (new ProfileData())->setMgmPublicLinks(true);
        $owner = $this->realActorOverrides(3, $profile);
        $otherManager = $this->realActorOverrides(4, $profile);
        $admin = $this->realActorOverrides(1, null);
        $dispatch = fn(int $id, array $actor) => $this->dispatch(
            'get',
            'publicLink/view/' . $id,
            [],
            [],
            $actor,
            ['HTTP_ACCEPT' => 'application/json']
        );

        foreach ([
            [Context::class => $this->getUnauthenticatedContext()],
            $this->realActorOverrides(3, $profile, authCompleted: false),
        ] as $actor) {
            self::assertActionResponse($dispatch($linkId, $actor), 200, 'Session not started or timed out', 10);
            $assertPreserved();
        }
        $creationOnly = $this->realActorOverrides(3, (new ProfileData())->setAccPublicLinks(true));
        self::assertActionResponse($dispatch($linkId, $creationOnly), 200, self::DENIED_OP, 'ERROR');
        $assertPreserved();

        $crossOwner = $dispatch($linkId, $otherManager);
        self::assertSame(403, $crossOwner['code']);
        self::assertTrue(json_decode($crossOwner['body'], true) === [
            'status' => 'ERROR',
            'description' => self::DENIED_OP,
            'data' => 'Please contact to the administrator',
        ], 'A different owner must receive the permission envelope');
        $assertPreserved();

        self::assertActionResponse($dispatch($otherLinkId + 1, $owner), 500, 'Link not found', 'ERROR');
        $assertPreserved();

        $storedLink = $linksBefore[$linkId];
        $expectedUrl = 'https://example.test/subpath/index.php?r=account/viewLink/' . $storedLink['hash'];
        foreach ([$owner, $admin] as $actor) {
            $response = $dispatch($linkId, $actor);
            self::assertSame(200, $response['code']);
            $json = json_decode($response['body'], true);
            $html = $json['data']['html'] ?? null;
            self::assertTrue(is_string($html) && trim($html) !== '', 'Expected a rendered management view');
            self::assertTrue(
                $json === ['status' => 'OK', 'description' => '', 'data' => ['html' => $html]],
                'Unexpected management view success envelope'
            );
            $view = new Crawler($html);
            $account = $view->filterXPath('//select[@id="accountId" and @disabled]/option[@selected]');
            self::assertTrue(
                $account->count() === 1 && (int) $account->attr('value') === (int) $storedLink['itemId'],
                'Management view must select the linked account'
            );
            $link = $view->filterXPath('//a[@target="_blank"]');
            self::assertTrue(
                $link->count() === 1 && $link->attr('href') === $expectedUrl,
                'Management view must render the URL for the requested link'
            );
            self::assertTrue(!str_contains($html, self::ACCOUNT_SECRET), 'Management view must omit the account password');
            $assertPreserved();
        }
    }

    /**
     * @return array{0: int, 1: string, 2: int}
     */
    private function seedRealPublicLinkRow(
        int $accountId,
        int $userId,
        string $secret,
        ?string $fixedHash = null
    ): array {
        $pdo = getDbHandler()->getConnection();
        $key = new PublicLinkKey($this->passwordSalt, $fixedHash);
        $expire = time() + 600;

        $accountModel = AccountDataGenerator::factory()->buildAccount()->mutate([
            'id' => $accountId,
            'name' => $accountId === 1 ? 'Google' : 'Apple',
            'pass' => $secret,
            'userName' => 'Synthetic Owner',
            'userEditName' => 'Synthetic Editor',
            'userEditLogin' => 'synthetic_editor',
            'userGroupName' => 'Synthetic Group',
            'clientName' => 'Google',
            'categoryName' => 'SSH',
            'dateAdd' => '2026-01-01 00:00:00',
        ]);
        $vault = Vault::factory(new Crypt())->saveData(
            Serde::serialize(Simple::buildFromSimpleModel($accountModel)),
            $key->getKey()
        );

        $stmt = $pdo->prepare(
            'INSERT INTO PublicLink (itemId, hash, data, userId, typeId, notify, dateAdd, dateExpire, maxCountViews, countViews, totalCountViews, useInfo)
             VALUES (:itemId, :hash, :data, :userId, 1, 0, UNIX_TIMESTAMP(), :dateExpire, 3, 2, 2, :useInfo)'
        );
        $stmt->execute([
            'itemId' => $accountId,
            'hash' => $key->getHash(),
            'data' => $vault->getSerialized(),
            'userId' => $userId,
            'dateExpire' => $expire,
            'useInfo' => Serde::serialize([]),
        ]);

        return [(int) $pdo->lastInsertId(), $key->getHash(), $expire];
    }

    /**
     * @return array<class-string, mixed>
     */
    private function realActorOverrides(
        int $userId,
        ?ProfileData $profileOverride,
        ?string $csrf = null,
        bool $authCompleted = true
    ): array {
        $pdo = getDbHandler()->getConnection();
        $row = $pdo->query('SELECT * FROM User WHERE id = ' . $userId)->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($row, 'Fixture user not found: ' . $userId);

        if ($profileOverride === null) {
            $rawProfile = $pdo->query('SELECT profile FROM UserProfile WHERE id = ' . (int) $row['userProfileId'])
                ->fetchColumn();
            $profile = Serde::deserialize((string) $rawProfile, ProfileData::class);
        } else {
            $profile = $profileOverride;
        }

        $userDto = UserDto::fromModel(
            UserDataGenerator::factory()->buildUserData()->mutate([
                'id' => (int) $row['id'],
                'name' => (string) $row['name'],
                'userGroupId' => (int) $row['userGroupId'],
                'login' => (string) $row['login'],
                'ssoLogin' => $row['ssoLogin'],
                'email' => (string) ($row['email'] ?? ''),
                'userProfileId' => (int) $row['userProfileId'],
                'isAdminApp' => (bool) $row['isAdminApp'],
                'isAdminAcc' => (bool) $row['isAdminAcc'],
                'isDisabled' => (bool) $row['isDisabled'],
                'isChangePass' => (bool) $row['isChangePass'],
                'isChangedPass' => (bool) $row['isChangedPass'],
                'isLdap' => (bool) $row['isLdap'],
                'isMigrate' => (bool) $row['isMigrate'],
                'lastUpdate' => $row['lastUpdate'] !== null ? (string) $row['lastUpdate'] : null,
                'lastUpdateMPass' => (int) ($row['lastUpdateMPass'] ?? 1528236611),
            ])
        );

        $context = self::createStub(SessionContext::class);
        $context->method('isLoggedIn')->willReturn(true);
        $context->method('getAuthCompleted')->willReturn($authCompleted);
        $context->method('getUserData')->willReturn($userDto);
        $context->method('getUserProfile')->willReturn($profile);
        $context->method('getCSRF')->willReturn($csrf);

        $masterKeyStore = new class (self::MASTER_KEY) implements MasterKeyStore {
            public function __construct(private string $masterKey)
            {
            }

            public function get(): string
            {
                return $this->masterKey;
            }

            public function set(string $masterKey): void
            {
                $this->masterKey = $masterKey;
            }

            public function clear(): void
            {
                $this->masterKey = '';
            }
        };

        return [
            Context::class => $context,
            MasterKeyStore::class => $masterKeyStore,
            AclInterface::class => autowire(Acl::class)->constructorParameter('actions', get(ActionsInterface::class)),
            AccountAclService::class => autowire(AccountAcl::class),
        ];
    }

    private function seedRealEncryptedPasswordForAccount(int $accountId, string $secret): void
    {
        $crypt = new Crypt();
        $key = $crypt->makeSecuredKey(self::MASTER_KEY);
        $encrypted = $crypt->encrypt($secret, $key, self::MASTER_KEY);

        $stmt = getDbHandler()->getConnection()->prepare('UPDATE Account SET pass = :pass, `key` = :key WHERE id = :id');
        $stmt->execute([
            'pass' => $encrypted,
            'key' => $key,
            'id' => $accountId,
        ]);
    }

    private function getUnauthenticatedContext(): SessionContext
    {
        $context = self::createStub(SessionContext::class);
        $context->method('isLoggedIn')->willReturn(false);
        $context->method('getAuthCompleted')->willReturn(false);
        $context->method('getCSRF')->willReturn(null);
        $context->method('getUserData')->willReturn(new UserDto());

        return $context;
    }
}
