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

namespace SP\Tests\Modules\Web\Presenters\Helpers\Account;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\Exception;
use PHPUnit\Framework\MockObject\MockObject;
use SP\Domain\Account\Adapters\AccountPermission;
use SP\Domain\Account\Dtos\AccountCacheDto;
use SP\Domain\Account\Models\AccountSearchView;
use SP\Domain\Account\Ports\AccountAclService;
use SP\Domain\Account\Ports\AccountCacheService;
use SP\Domain\Account\Ports\AccountToFavoriteService;
use SP\Domain\Account\Ports\AccountToTagRepository;
use SP\Domain\Account\Services\AccountAcl;
use SP\Domain\Common\Models\Item;
use SP\Domain\Core\Acl\AclActionsInterface;
use SP\Domain\Core\Acl\AclInterface;
use SP\Domain\Core\Bootstrap\UriContextInterface;
use SP\Domain\Core\Exceptions\ConstraintException;
use SP\Domain\Core\Exceptions\QueryException;
use SP\Domain\Core\Exceptions\SPException;
use SP\Domain\Storage\Ports\FileCacheService;
use SP\Domain\Database\Dtos\QueryResult;
use SP\Domain\Core\Exceptions\FileException;
use SP\Domain\User\Ports\UserToUserGroupService;
use SP\Modules\Web\Presenters\Helpers\Account\AccountSearchData;
use SP\Tests\Generators\AccountDataGenerator;
use SP\Tests\UnitaryTestCase;

use function PHPUnit\Framework\exactly;
use function PHPUnit\Framework\once;

/**
 * Class AccountSearchDataTest
 *
 */
#[Group('unitary')]
class AccountSearchDataTest extends UnitaryTestCase
{

    private AccountSearchData                   $accountSearchDataBuilder;
    private AccountAclService|MockObject        $accountAclService;
    private AccountCacheService|MockObject      $accountCacheService;
    private AccountToTagRepository|MockObject   $accountToTagRepository;
    private AccountToFavoriteService|MockObject $accountToFavoriteService;
    private MockObject|FileCacheService         $fileCache;

    /**
     * @throws QueryException
     * @throws ConstraintException
     * @throws SPException
     */
    #[Test]
    public function testBuildFrom(): void
    {
        $accountSearchView = $this->buildUniqueAccountSearchViews();
        $numResults = count($accountSearchView);

        $queryResult = new QueryResult($accountSearchView);

        $this->accountToFavoriteService
            ->expects(once())
            ->method('getForUserId')
            ->with($this->context->getUserData()->id);

        $ids = array_map(static fn(AccountSearchView $account): int => (int)$account->getId(), $accountSearchView);
        $grants = array_fill_keys($ids, new AccountCacheDto(100, [new Item(['id' => 200])], [new Item(['id' => 300])]));
        $this->accountCacheService
            ->expects(once())
            ->method('getForAccounts')
            ->with($ids)
            ->willReturn($grants);

        $this->accountAclService
            ->expects(once())
            ->method('getForSearch')
            ->with($accountSearchView, $grants)
            ->willReturn(array_fill_keys($ids, new AccountPermission(AclActionsInterface::ACCOUNT_SEARCH)));

        $this->accountToTagRepository
            ->expects(exactly($numResults))
            ->method('getTagsByAccountId')
            ->willReturn(new QueryResult([1, 2, 3]));

        $this->fileCache
            ->expects(exactly($numResults))
            ->method('save');

        $this->accountSearchDataBuilder->buildFrom($queryResult);
    }

    /**
     * @throws QueryException
     * @throws ConstraintException
     * @throws SPException
     */
    #[Test]
    public function testBuildFromWithColorCacheException(): void
    {
        $accountSearchVData = $this->buildUniqueAccountSearchViews();
        $numResults = count($accountSearchVData);

        $queryResult = new QueryResult($accountSearchVData);

        $this->accountToFavoriteService
            ->expects(once())
            ->method('getForUserId')
            ->with($this->context->getUserData()->id);

        $this->accountCacheService
            ->expects(once())
            ->method('getForAccounts')
            ->willReturnCallback(static fn(array $ids): array => array_fill_keys($ids, new AccountCacheDto(0, [], [])));

        $this->accountAclService
            ->expects(once())
            ->method('getForSearch')
            ->willReturnCallback(static fn(array $accounts, array $grants): array => array_fill_keys(
                array_keys($grants),
                new AccountPermission(AclActionsInterface::ACCOUNT_SEARCH)
            ));

        $this->accountToTagRepository
            ->expects(exactly($numResults))
            ->method('getTagsByAccountId')
            ->willReturn(new QueryResult([1, 2, 3]));

        $this->fileCache
            ->expects(exactly($numResults))
            ->method('save')
            ->willThrowException(new FileException('test'));

        $this->accountSearchDataBuilder->buildFrom($queryResult);
    }

    /**
     * @throws QueryException
     * @throws ConstraintException
     * @throws SPException
     */
    #[Test]
    public function searchLoadsMembershipsOnceAndRedactsDeniedRows(): void
    {
        $memberships = $this->createMock(UserToUserGroupService::class);
        $memberships->expects(self::once())->method('getGroupsForUser')
            ->with($this->context->getUserData()->id)
            ->willReturn([['userGroupId' => 101]]);
        $acl = new AccountAcl(
            $this->config,
            $this->eventDispatcherStub,
            $this->context,
            $this->createStub(AclInterface::class),
            $memberships,
            $this->appPaths,
            $this->fileSystem
        );
        $presenter = new AccountSearchData(
            $this->context,
            $acl,
            $this->accountToTagRepository,
            $this->accountToFavoriteService,
            $this->accountCacheService,
            $this->createStub(FileCacheService::class),
            $this->config->getConfigData(),
            $this->createStub(UriContextInterface::class)
        );
        $this->accountToTagRepository->method('getTagsByAccountId')->willReturn(new QueryResult());
        $this->accountCacheService->expects(self::once())->method('getForAccounts')->with([1, 2])
            ->willReturn([1 => new AccountCacheDto(1, [], []), 2 => new AccountCacheDto(2, [], [])]);

        $rows = $presenter->buildFrom(new QueryResult([
            new AccountSearchView(['id' => 1, 'clientId' => 1, 'userId' => 100, 'userGroupId' => 101, 'login' => 'visible']),
            new AccountSearchView(['id' => 2, 'clientId' => 1, 'userId' => 100, 'userGroupId' => 102, 'login' => 'hidden']),
        ]))->getDataAsArray();

        self::assertSame('visible', $rows[0]->getAccountSearchView()->getLogin());
        self::assertNull($rows[1]->getAccountSearchView()->getLogin());
    }

    #[Test]
    public function testBuildFromMatchesFavoritesByAccountId(): void
    {
        $this->accountToFavoriteService->method('getForUserId')->willReturn([
            (object)['accountId' => '42', 'userId' => $this->context->getUserData()->id],
        ]);
        $this->accountCacheService->method('getForAccounts')->willReturn([
            7 => new AccountCacheDto(7, [], []),
            42 => new AccountCacheDto(42, [], []),
        ]);
        $permission = (new AccountPermission(AclActionsInterface::ACCOUNT_SEARCH))->setResultView(true);
        $this->accountAclService->method('getForSearch')->willReturn([7 => $permission, 42 => $permission]);
        $this->accountToTagRepository->method('getTagsByAccountId')->willReturn(new QueryResult());

        $rows = $this->accountSearchDataBuilder->buildFrom(new QueryResult([
            new AccountSearchView(['id' => 7, 'clientId' => 1]),
            new AccountSearchView(['id' => 42, 'clientId' => 1]),
        ]))->getDataAsArray();

        self::assertFalse($rows[0]->isFavorite());
        self::assertTrue($rows[1]->isFavorite());
    }

    #[Test]
    public function testBuildFromRedactsDiscoveryRowsWhenResultViewIsFalse(): void
    {
        $raw = new AccountSearchView([
            'id' => 42,
            'name' => 'Secret Service Account',
            'clientId' => 1,
            'clientName' => 'Google',
            'categoryId' => 2,
            'categoryName' => 'Web',
            'login' => 'secret-login',
            'url' => 'https://secret.example.test',
            'notes' => 'secret-notes',
            'parentId' => 99,
            'num_files' => 3,
            'publicLinkHash' => 'pub-hash',
            'userName' => 'Hidden Owner',
            'userGroupName' => 'Hidden Group',
        ]);

        $this->accountToFavoriteService->method('getForUserId')->willReturn([
            (object)['accountId' => 42, 'userId' => $this->context->getUserData()->id],
        ]);
        $this->accountCacheService->method('getForAccounts')
            ->willReturn([42 => new AccountCacheDto(42, [new Item(['id' => 200])], [new Item(['id' => 300])])]);
        $this->accountAclService->method('getForSearch')
            ->willReturn([42 => new AccountPermission(AclActionsInterface::ACCOUNT_SEARCH)]);
        $this->accountToTagRepository->method('getTagsByAccountId')
            ->willReturn(new QueryResult([new Item(['id' => 1, 'name' => 'tag1'])]));

        $result = $this->accountSearchDataBuilder->buildFrom(new QueryResult([$raw]))->getDataAsArray();
        self::assertCount(1, $result);

        $item = $result[0];
        $view = $item->getAccountSearchView();

        self::assertFalse($item->isShow());
        self::assertSame(42, $view->getId());
        self::assertSame('Secret Service Account', $view->getName());
        self::assertSame('Google', $view->getClientName());
        self::assertSame('Web', $view->getCategoryName());
        self::assertSame([], $item->getTags());
        self::assertFalse($item->isFavorite());
        self::assertSame([
            ['label' => 'G*', 'name' => ''],
            ['label' => 'U*', 'name' => ''],
        ], $item->getAccesses());
        self::assertSame('', (string)$view->getLogin());
        self::assertSame('', (string)$view->getUrl());
        self::assertSame('', (string)$view->getNotes());
        self::assertSame(0, (int)$view->getParentId());
        self::assertSame(0, (int)$view->getNumFiles());
        self::assertSame('', (string)$view->getPublicLinkHash());
        self::assertSame('', (string)$view->getUserName());
        self::assertSame('', (string)$view->getUserGroupName());
    }

    /**
     * @throws Exception
     */
    #[Test]
    public function testInitializeWithException(): void
    {
        $fileCache = $this->createMock(FileCacheService::class);

        $fileCache
            ->expects(once())
            ->method('load')
            ->willThrowException(new FileException('test'));

        new AccountSearchData(
            $this->context,
            $this->accountAclService,
            $this->accountToTagRepository,
            $this->accountToFavoriteService,
            $this->accountCacheService,
            $fileCache,
            $this->config->getConfigData(),
            $this->createStub(UriContextInterface::class)
        );
    }

    #[Test]
    public function assignedClientColorsMeetWcagAaWhiteContrast(): void
    {
        $views = array_map(
            static function (int $index): AccountSearchView {
                $account = AccountDataGenerator::factory()->buildAccountSearchView();

                return new AccountSearchView(
                    array_merge($account->toArray(null, null, true), [
                        'id' => $index + 1,
                        'clientId' => $index + 100,
                    ])
                );
            },
            range(0, 29)
        );

        $ids = array_map(static fn(AccountSearchView $account): int => (int)$account->getId(), $views);
        $this->accountToFavoriteService->method('getForUserId')->willReturn([]);
        $this->accountCacheService->method('getForAccounts')->willReturn(
            array_fill_keys($ids, new AccountCacheDto(0, [], []))
        );
        $this->accountAclService->method('getForSearch')->willReturn(
            array_fill_keys($ids, new AccountPermission(AclActionsInterface::ACCOUNT_SEARCH))
        );
        $this->accountToTagRepository->method('getTagsByAccountId')->willReturn(new QueryResult());

        $items = $this->accountSearchDataBuilder->buildFrom(new QueryResult($views))->getDataAsArray();

        foreach ($items as $item) {
            $color = $item->getColor();
            self::assertMatchesRegularExpression('/^#[0-9A-F]{6}$/i', $color);
            self::assertGreaterThanOrEqual(4.5, self::contrastWithWhite($color), 'Low contrast color: ' . $color);
        }
    }

    #[Test]
    public function cachedLowContrastClientColorsAreReplacedWithAccessiblePalette(): void
    {
        $fileCache = $this->createMock(FileCacheService::class);
        $fileCache->expects(self::once())->method('load')->willReturn([
            1 => '#FFC107',
            2 => '#3949AB',
        ]);
        $fileCache->expects(self::once())->method('save');

        $presenter = new AccountSearchData(
            $this->context,
            $this->accountAclService,
            $this->accountToTagRepository,
            $this->accountToFavoriteService,
            $this->accountCacheService,
            $fileCache,
            $this->config->getConfigData(),
            $this->createStub(UriContextInterface::class)
        );

        $this->accountToFavoriteService->method('getForUserId')->willReturn([]);
        $this->accountCacheService->method('getForAccounts')->willReturn([
            10 => new AccountCacheDto(10, [], []),
            11 => new AccountCacheDto(11, [], []),
        ]);
        $this->accountAclService->method('getForSearch')->willReturn([
            10 => new AccountPermission(AclActionsInterface::ACCOUNT_SEARCH),
            11 => new AccountPermission(AclActionsInterface::ACCOUNT_SEARCH),
        ]);
        $this->accountToTagRepository->method('getTagsByAccountId')->willReturn(new QueryResult());

        $items = $presenter->buildFrom(new QueryResult([
            new AccountSearchView(['id' => 10, 'clientId' => 1]),
            new AccountSearchView(['id' => 11, 'clientId' => 2]),
        ]))->getDataAsArray();

        self::assertNotSame('#FFC107', $items[0]->getColor());
        self::assertGreaterThanOrEqual(4.5, self::contrastWithWhite($items[0]->getColor()));
        self::assertSame('#3949AB', $items[1]->getColor());
    }

    private static function contrastWithWhite(string $hex): float
    {
        $hex = ltrim($hex, '#');
        $channels = array_map(
            static function (string $pair): float {
                $srgb = hexdec($pair) / 255;

                return $srgb <= 0.03928 ? $srgb / 12.92 : (($srgb + 0.055) / 1.055) ** 2.4;
            },
            str_split($hex, 2)
        );
        $luminance = 0.2126 * $channels[0] + 0.7152 * $channels[1] + 0.0722 * $channels[2];

        return 1.05 / ($luminance + 0.05);
    }


    /**
     * Unique client ids keep the color cache save count deterministic.
     *
     * @return AccountSearchView[]
     */
    private function buildUniqueAccountSearchViews(): array
    {
        return array_map(
            static function (int $index): AccountSearchView {
                $account = AccountDataGenerator::factory()->buildAccountSearchView();

                return new AccountSearchView(
                    array_merge($account->toArray(null, null, true), ['clientId' => $index + 1])
                );
            },
            range(0, 4)
        );
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->accountAclService = $this->createMock(AccountAclService::class);
        $this->accountToTagRepository = $this->createMock(AccountToTagRepository::class);
        $this->accountToFavoriteService = $this->createMock(AccountToFavoriteService::class);
        $this->accountCacheService = $this->createMock(AccountCacheService::class);
        $this->fileCache = $this->createMock(FileCacheService::class);
        $this->fileCache
            ->expects(self::once())
            ->method('load');

        $uriContext = $this->createStub(UriContextInterface::class);

        $this->accountSearchDataBuilder =
            new AccountSearchData(
                $this->context,
                $this->accountAclService,
                $this->accountToTagRepository,
                $this->accountToFavoriteService,
                $this->accountCacheService,
                $this->fileCache,
                $this->config->getConfigData(),
                $uriContext
            );
    }
}
