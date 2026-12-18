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
use SP\Domain\Account\Dtos\PublicLinkKey;
use SP\Domain\Account\Ports\AccountAclService;
use SP\Domain\Account\Services\AccountAcl;
use SP\Domain\Account\Services\PublicLink as PublicLinkServiceImpl;
use SP\Domain\Common\Adapters\Serde;
use SP\Domain\Common\Models\Simple;
use SP\Domain\Core\Acl\AclInterface;
use SP\Domain\Core\Acl\ActionsInterface;
use SP\Domain\Core\Context\Context;
use SP\Domain\Core\Context\SessionContext;
use SP\Domain\Core\Crypt\Crypt;
use SP\Domain\Core\Crypt\Vault;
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

    #[Test]
    public function managedViewEnforcesAuthorizationAndPreservesTheStoredLink(): void
    {
        $pdo = getDbHandler()->getConnection();
        $pdo->exec('TRUNCATE TABLE PublicLink');
        [$linkId, $hash] = $this->seedRealPublicLinkRow(1, 3, self::ACCOUNT_SECRET);
        $pdo->prepare('UPDATE PublicLink SET notify = 1 WHERE id = ?')->execute([$linkId]);
        $readLink = $pdo->prepare('SELECT * FROM PublicLink WHERE id = ?');
        $readLink->execute([$linkId]);
        $original = $readLink->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($original);
        $notificationCount = (int)$this->fetchValue('SELECT COUNT(*) FROM Notification');
        $route = 'publicLink/view/' . $linkId;

        $deniedActors = [
            'creator without management permission' => [200, $this->realActorOverrides(
                3,
                (new ProfileData())->setAccPublicLinks(true)
            )],
            'manager who does not own the link' => [403, $this->realActorOverrides(
                4,
                (new ProfileData())->setMgmPublicLinks(true)
            )],
        ];

        foreach ($deniedActors as $actor => [$expectedCode, $overrides]) {
            $result = $this->dispatch('get', $route, [], [], $overrides);
            self::assertSame($expectedCode, $result['code'], $actor);
            $response = json_decode($result['body'], true, flags: JSON_THROW_ON_ERROR);
            self::assertTrue(($response['status'] ?? null) === 'ERROR', $actor);
            self::assertTrue(($response['description'] ?? null) === self::DENIED_OP, $actor);
            self::assertFalse(isset($response['data']['html']), $actor);
            self::assertFalse(str_contains($result['body'], $hash), $actor);
            self::assertFalse(str_contains($result['body'], self::ACCOUNT_SECRET), $actor);
            $readLink->execute([$linkId]);
            self::assertTrue($readLink->fetch(PDO::FETCH_ASSOC) === $original, $actor);
            self::assertSame($notificationCount, (int)$this->fetchValue('SELECT COUNT(*) FROM Notification'), $actor);
        }

        $allowedActors = [
            'creator with management permission' => $this->realActorOverrides(
                3,
                (new ProfileData())->setMgmPublicLinks(true)
            ),
            'application administrator' => $this->realActorOverrides(1, null),
        ];

        foreach ($allowedActors as $actor => $overrides) {
            $result = $this->dispatch('get', $route, [], [], $overrides);
            self::assertSame(200, $result['code'], $actor);
            $response = json_decode($result['body'], true, flags: JSON_THROW_ON_ERROR);
            self::assertTrue(($response['status'] ?? null) === 'OK', $actor);
            $html = (string)($response['data']['html'] ?? '');
            self::assertTrue(str_contains($html, $hash), $actor);
            self::assertFalse(str_contains($html, self::ACCOUNT_SECRET), $actor);
            $state = (new Crawler($html))
                ->filterXPath('//tr[td[normalize-space(.)="Notify"]]//span[@class="sp-readonly-value"]');
            self::assertSame('Yes', $state->text(), $actor);
            $readLink->execute([$linkId]);
            self::assertTrue($readLink->fetch(PDO::FETCH_ASSOC) === $original, $actor);
            self::assertSame($notificationCount, (int)$this->fetchValue('SELECT COUNT(*) FROM Notification'), $actor);
        }
    }

    #[Test]
    public function managedViewRendersStoredMetadataAndBothVisitCounts(): void
    {
        $pdo = getDbHandler()->getConnection();
        $pdo->exec('TRUNCATE TABLE PublicLink');
        [$linkId, $hash] = $this->seedRealPublicLinkRow(1, 3, self::ACCOUNT_SECRET);
        $pdo->exec("UPDATE Account SET name = 'Current synthetic account' WHERE id = 1");
        $pdo->prepare(
            'UPDATE PublicLink SET dateAdd = ?, dateExpire = ?, countViews = 2,
             maxCountViews = 7, totalCountViews = 11, useInfo = ? WHERE id = ?'
        )->execute([
            strtotime('2026-01-02 03:04:05'),
            strtotime('2035-09-10 11:12:13'),
            Serde::serialize([
                ['who' => '192.0.2.31', 'time' => strtotime('2026-01-03 07:08:09')],
                ['who' => '198.51.100.82', 'time' => strtotime('2026-01-04 10:11:12')],
            ]),
            $linkId,
        ]);
        $readLink = $pdo->prepare('SELECT * FROM PublicLink WHERE id = ?');
        $readLink->execute([$linkId]);
        $original = $readLink->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($original);
        $admin = $this->realActorOverrides(1, null);

        $result = $this->dispatch('get', 'publicLink/view/' . $linkId, [], [], $admin);
        self::assertSame(200, $result['code']);
        $response = json_decode($result['body'], true, flags: JSON_THROW_ON_ERROR);
        self::assertTrue(($response['status'] ?? null) === 'OK');
        $view = new Crawler((string)($response['data']['html'] ?? ''));
        $valueCell = static fn(string $label): Crawler => $view->filterXPath(
            '//form[@id="frmPublickLink"]//tr[td[@class="descField" and normalize-space(.)="' . $label . '"]]'
            . '/td[@class="valField"]'
        );
        $account = $view->filterXPath('//select[@id="accountId" and @disabled]/option[@selected]');
        self::assertSame('1', $account->attr('value'));
        self::assertStringStartsWith('Current synthetic account (', $account->text());
        self::assertSame('No', $valueCell('Notify')->filterXPath('.//span[@class="sp-readonly-value"]')->text());
        self::assertSame(['2026-01-02 03:04:05'], $valueCell('Creation Date')->evaluate('normalize-space(text()[last()])'));
        self::assertSame(['2035-09-10 11:12:13'], $valueCell('Expiry Date')->evaluate('normalize-space(text()[last()])'));
        self::assertSame(
            [(string)$this->fetchValue('SELECT login FROM User WHERE id = 3')],
            $valueCell('User')->evaluate('normalize-space(text()[last()])')
        );
        self::assertSame(['2 / 7'], $valueCell('Visits')->evaluate('normalize-space(text()[last()])'));
        self::assertSame(['11'], $valueCell('Lifetime visits')->evaluate('normalize-space(text()[last()])'));
        self::assertTrue($valueCell('Hash')->evaluate('normalize-space(text()[last()])') === [$hash]);
        $url = $valueCell('URL')->filterXPath('.//a');
        $expectedUrl = 'https://example.test/subpath/index.php?r=account/viewLink/' . $hash;
        self::assertTrue($url->attr('href') === $expectedUrl);
        self::assertTrue($url->text() === $expectedUrl);
        self::assertSame(
            ['192.0.2.31 - 2026-01-03 07:08', '198.51.100.82 - 2026-01-04 10:11'],
            $valueCell('Use')->filterXPath('.//li/span')->evaluate('normalize-space(text()[last()])')
        );

        $search = $this->assertJsonOk($this->dispatch('get', 'publicLink/search', [], [], $admin));
        $grid = new Crawler($search['data']['html']);
        self::assertCount(1, $grid->filterXPath(
            '//tr[@data-item-id="' . $linkId . '"]/td[normalize-space(.)="2/7/11"]'
        ));

        $readLink->execute([$linkId]);
        self::assertTrue($readLink->fetch(PDO::FETCH_ASSOC) === $original);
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

        $rejectedCreate = $this->dispatch(
            'post',
            'publicLink/saveCreate',
            [],
            ['accountId' => '', 'notify' => '1'],
            $creatorOverrides
        );
        $this->assertJsonDenied($rejectedCreate, 'An account is needed');
        self::assertSame(0, (int) $this->fetchValue('SELECT COUNT(*) FROM PublicLink'));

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

        $notificationCount = (int) $this->fetchValue('SELECT COUNT(*) FROM Notification');
        $ownerNotificationCount = (int) $this->fetchValue('SELECT COUNT(*) FROM Notification WHERE userId = 3');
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
        self::assertSame($notificationCount, (int) $this->fetchValue('SELECT COUNT(*) FROM Notification'));

        $notifyingHash = (string) $this->fetchValue('SELECT hash FROM PublicLink WHERE itemId = 2');
        $notifyingVisit = $this->dispatch(
            'get',
            'account/viewLink/' . $notifyingHash,
            [],
            [],
            [Context::class => $this->getUnauthenticatedContext()]
        );
        self::assertSame(200, $notifyingVisit['code']);
        self::assertSame(1, (int) $this->fetchValue('SELECT countViews FROM PublicLink WHERE itemId = 2'));
        self::assertSame($notificationCount + 1, (int) $this->fetchValue('SELECT COUNT(*) FROM Notification'));
        self::assertSame(
            $ownerNotificationCount + 1,
            (int) $this->fetchValue('SELECT COUNT(*) FROM Notification WHERE userId = 3')
        );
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
            $this->dispatch('get', 'publicLink/search', [], ['search' => 'Google'], $otherManagerOverrides)
        );
        self::assertStringNotContainsString('data-item-id="' . $linkId . '"', (string) ($orBypassSearchJson['data']['html'] ?? ''));

        $this->assertJsonDenied($this->dispatch('get', 'publicLink/view/' . $linkId, [], [], $otherManagerOverrides), self::DENIED_OP);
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
     * When the link creator loses visibility to the underlying Account (account becomes private to another user),
     * refreshing fails AccountPermissionException and leaves hash and dateExpire untouched in MariaDB,
     * while management view and delete still succeed for the creator holding mgmPublicLinks.
     */
    #[Test]
    public function creatorLosingAccountAccessCannotRefreshButRetainsProfileBasedManagement(): void
    {
        $pdo = getDbHandler()->getConnection();
        $pdo->exec('TRUNCATE TABLE PublicLink');
        $this->seedRealEncryptedPasswordForAccount(1, self::ACCOUNT_SECRET);

        $creatorOverrides = $this->realActorOverrides(
            3,
            (new ProfileData())
                ->setAccView(true)
                ->setAccViewPass(true)
                ->setAccPublicLinks(true)
                ->setMgmPublicLinks(true)
        );

        [$linkId, $originalHash] = $this->seedRealPublicLinkRow(1, 3, self::ACCOUNT_SECRET);

        // Creator can refresh while Account 1 is visible
        $this->assertJsonOk($this->dispatch('get', 'publicLink/refresh/' . $linkId, [], [], $creatorOverrides), 'Link updated');
        $refreshedHash = (string) $this->fetchValue('SELECT hash FROM PublicLink WHERE id = ' . $linkId);
        $refreshedExpire = (int) $this->fetchValue('SELECT dateExpire FROM PublicLink WHERE id = ' . $linkId);
        self::assertNotSame($originalHash, $refreshedHash);

        // Revoke user_a's access to Account 1 (make Account 1 private to admin id=1 / group id=1)
        $pdo->exec('UPDATE Account SET isPrivate = 1, isPrivateGroup = 1, userId = 1, userGroupId = 1 WHERE id = 1');

        $refreshDenied = $this->dispatch('get', 'publicLink/refresh/' . $linkId, [], [], $creatorOverrides);
        $this->assertResponseWasDispatched($refreshDenied);
        $decoded = $this->decodeJson($refreshDenied['body']);
        self::assertSame('ERROR', $decoded['status'] ?? null);
        self::assertSame($refreshedHash, (string) $this->fetchValue('SELECT hash FROM PublicLink WHERE id = ' . $linkId));
        self::assertSame($refreshedExpire, (int) $this->fetchValue('SELECT dateExpire FROM PublicLink WHERE id = ' . $linkId));

        // Management view & delete check creator ownership + Acl::PUBLICLINK_*, not Account visibility
        $viewJson = $this->assertJsonOk($this->dispatch('get', 'publicLink/view/' . $linkId, [], [], $creatorOverrides));
        self::assertStringContainsString($refreshedHash, (string) ($viewJson['data']['html'] ?? ''));

        $this->assertJsonOk($this->dispatch('get', 'publicLink/delete/' . $linkId, [], [], $creatorOverrides), 'Link deleted');
        self::assertSame(0, (int) $this->fetchValue('SELECT COUNT(*) FROM PublicLink WHERE id = ' . $linkId));
    }

    /**
     * Batch delete is transactional and deduplicated:
     * - deleting [$linkId, 999999] fails with ERROR and preserves $linkId in MariaDB,
     * - deleting empty items [] fails with ERROR and preserves existing rows,
     * - deleting mixed own + another user's link by non-admin fails with DENIED_OP and preserves both rows,
     * - deleting duplicate [$linkId, $linkId] succeeds and deletes the row cleanly.
     */
    #[Test]
    public function batchDeleteIsTransactionalOwnershipCheckedAndDeduplicated(): void
    {
        $pdo = getDbHandler()->getConnection();
        $pdo->exec('TRUNCATE TABLE PublicLink');
        $this->seedRealEncryptedPasswordForAccount(1, self::ACCOUNT_SECRET);
        $this->seedRealEncryptedPasswordForAccount(2, self::ACCOUNT_SECRET . '-2');

        [$adminLinkId] = $this->seedRealPublicLinkRow(1, 1, self::ACCOUNT_SECRET);
        [$creatorLinkId] = $this->seedRealPublicLinkRow(2, 3, self::ACCOUNT_SECRET . '-2');
        $adminOverrides = $this->realActorOverrides(1, null);
        $creatorOverrides = $this->realActorOverrides(
            3,
            (new ProfileData())
                ->setAccView(true)
                ->setAccViewPass(true)
                ->setAccPublicLinks(true)
                ->setMgmPublicLinks(true)
        );

        $emptyResult = $this->dispatch('get', 'publicLink/delete', ['items' => []], [], $adminOverrides);
        $this->assertJsonDenied($emptyResult, 'Error while removing the links');
        self::assertSame(2, (int) $this->fetchValue('SELECT COUNT(*) FROM PublicLink'));

        $missingResult = $this->dispatch(
            'get',
            'publicLink/delete',
            ['items' => [$adminLinkId, 999999]],
            [],
            $adminOverrides
        );
        $this->assertJsonDenied($missingResult, 'Link not found');
        self::assertSame(1, (int) $this->fetchValue('SELECT COUNT(*) FROM PublicLink WHERE id = ' . $adminLinkId));

        $mixedOwnerResult = $this->dispatch(
            'get',
            'publicLink/delete',
            ['items' => [$creatorLinkId, $adminLinkId]],
            [],
            $creatorOverrides
        );
        $this->assertJsonDenied($mixedOwnerResult, self::DENIED_OP);
        self::assertSame(2, (int) $this->fetchValue('SELECT COUNT(*) FROM PublicLink'));

        $dupResult = $this->dispatch(
            'get',
            'publicLink/delete',
            ['items' => [$creatorLinkId, $creatorLinkId]],
            [],
            $creatorOverrides
        );
        $this->assertJsonOk($dupResult, 'Links deleted');
        self::assertSame(0, (int) $this->fetchValue('SELECT COUNT(*) FROM PublicLink WHERE id = ' . $creatorLinkId));
        self::assertSame(1, (int) $this->fetchValue('SELECT COUNT(*) FROM PublicLink WHERE id = ' . $adminLinkId));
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
    private function realActorOverrides(int $userId, ?ProfileData $profileOverride): array
    {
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
        $context->method('getAuthCompleted')->willReturn(true);
        $context->method('getUserData')->willReturn($userDto);
        $context->method('getUserProfile')->willReturn($profile);
        $context->method('getCSRF')->willReturn(null);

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
