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

use Klein\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Container\ContainerInterface;
use SP\Core\Acl\Acl;
use SP\Core\Bootstrap\Path;
use SP\Domain\Account\Ports\AccountFileService;
use SP\Domain\Account\Ports\AccountHistoryService;
use SP\Domain\Account\Ports\AccountService;
use SP\Domain\Auth\Models\AuthToken;
use SP\Domain\Auth\Ports\AuthTokenService;
use SP\Domain\Category\Models\Category;
use SP\Domain\Category\Ports\CategoryRepository;
use SP\Domain\Category\Ports\CategoryService;
use SP\Domain\Client\Models\Client;
use SP\Domain\Client\Ports\ClientService;
use SP\Domain\Core\Acl\AclActionsInterface;
use SP\Domain\Core\Acl\AclInterface;
use SP\Domain\Core\Acl\ActionsInterface;
use SP\Domain\Core\Context\Context;
use SP\Domain\Core\Context\SessionContext;
use SP\Domain\Core\Dtos\ItemSearchDto;
use SP\Domain\Core\Events\EventDispatcherInterface;
use SP\Domain\Core\Exceptions\ConstraintException;
use SP\Domain\Core\Exceptions\DuplicatedItemException;
use SP\Domain\Core\Exceptions\NoSuchItemException;
use SP\Domain\Core\Exceptions\SPException;
use SP\Domain\CustomField\Models\CustomFieldDefinition;
use SP\Domain\CustomField\Models\CustomFieldDefinitionSearchResult;
use SP\Domain\CustomField\Models\CustomFieldType;
use SP\Domain\CustomField\Ports\CustomFieldDataService;
use SP\Domain\CustomField\Ports\CustomFieldDefinitionRepository;
use SP\Domain\CustomField\Ports\CustomFieldDefinitionService;
use SP\Domain\CustomField\Ports\CustomFieldTypeService;
use SP\Domain\Database\Dtos\QueryResult;
use SP\Domain\ItemPreset\Models\ItemPreset;
use SP\Domain\ItemPreset\Models\Password;
use SP\Domain\ItemPreset\Ports\ItemPresetInterface;
use SP\Domain\ItemPreset\Ports\ItemPresetRepository;
use SP\Domain\ItemPreset\Ports\ItemPresetService;
use SP\Domain\Notification\Ports\NotificationService;
use SP\Domain\Tag\Models\Tag;
use SP\Domain\Tag\Ports\TagRepository;
use SP\Domain\Tag\Ports\TagService;
use SP\Domain\User\Dtos\UserDto;
use SP\Domain\User\Models\ProfileData;
use SP\Infrastructure\File\FileSystem;
use SP\Tests\IntegrationTestCase;
use Symfony\Component\DomCrawler\Crawler;

use function DI\decorate;
use function DI\factory;

/**
 * Boundary & HTTP dispatch characterization tests for Vault Metadata & ItemManager controllers
 * (Category, Client, Tag, CustomField, ItemPreset, ItemManager, AuthToken search)
 * plus Notification\DeleteController ACL gap:
 * - Anonymous & incomplete-session rejection across all routes
 * - Real Acl gating (including CUSTOMFIELD_VIEW_PASS checking isAccViewPass without isAdminApp)
 * - Category\DeleteController & Client\DeleteController lacking try/catch -> SPException returns HTTP 500
 * - ClientForm maps the submitted Global checkbox to the Client model
 * - UpdateCustomFieldUseCase calling changeModule() (delete + create) on moduleId change
 * - Notification\DeleteController missing NOTIFICATION_DELETE ACL check (blank ProfileData succeeds)
 */
#[Group('integration')]
final class VaultMetadataBoundaryTest extends IntegrationTestCase
{
    private const CLIENT_WRITE_CSRF = 'v2.synthetic-client-write-token';
    private const CATEGORY_WRITE_CSRF = 'v2.synthetic-category-write-token';
    private const TAG_WRITE_CSRF = 'v2.synthetic-tag-write-token';
    private const CUSTOM_FIELD_WRITE_CSRF = 'v2.synthetic-custom-field-write-token';
    private const ITEM_PRESET_WRITE_CSRF = 'v2.synthetic-item-preset-write-token';

    private bool $sessionLoggedIn = true;
    private bool $sessionAuthCompleted = true;
    private ?UserDto $sessionUser = null;
    private ?ProfileData $sessionProfile = null;
    private array $configOverrides = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->sessionLoggedIn = true;
        $this->sessionAuthCompleted = true;
        $this->sessionUser = $this->makeUserDto(1, false);
        $this->sessionProfile = (new ProfileData())
            ->setMgmCategories(true)
            ->setMgmCustomers(true)
            ->setMgmTags(true)
            ->setMgmCustomFields(true)
            ->setConfigGeneral(true);
        $this->configOverrides = [
            'getAccountCount' => 10,
            'isDemoEnabled' => true,
        ];
    }

    public static function metadataRoutesProvider(): array
    {
        return [
            'itemManager/index' => ['get', 'itemManager/index'],
            'category/search' => ['get', 'category/search'],
            'category/view/1' => ['get', 'category/view/1'],
            'category/saveCreate' => ['post', 'category/saveCreate'],
            'category/saveEdit/1' => ['post', 'category/saveEdit/1'],
            'category/delete/1' => ['post', 'category/delete/1'],
            'client/search' => ['get', 'client/search'],
            'client/view/1' => ['get', 'client/view/1'],
            'client/saveCreate' => ['post', 'client/saveCreate'],
            'client/saveEdit/1' => ['post', 'client/saveEdit/1'],
            'client/delete/1' => ['post', 'client/delete/1'],
            'tag/search' => ['get', 'tag/search'],
            'tag/view/1' => ['get', 'tag/view/1'],
            'tag/saveCreate' => ['post', 'tag/saveCreate'],
            'tag/saveEdit/1' => ['post', 'tag/saveEdit/1'],
            'tag/delete/1' => ['post', 'tag/delete/1'],
            'customField/search' => ['get', 'customField/search'],
            'customField/view/1' => ['get', 'customField/view/1'],
            'customField/saveCreate' => ['post', 'customField/saveCreate'],
            'customField/saveEdit/1' => ['post', 'customField/saveEdit/1'],
            'customField/delete/1' => ['post', 'customField/delete/1'],
            'itemPreset/search' => ['get', 'itemPreset/search'],
            'itemPreset/view/1' => ['get', 'itemPreset/view/1'],
            'itemPreset/saveCreate' => ['post', 'itemPreset/saveCreate'],
            'itemPreset/saveEdit/1' => ['post', 'itemPreset/saveEdit/1'],
            'itemPreset/delete/1' => ['post', 'itemPreset/delete/1'],
        ];
    }

    #[Test]
    #[DataProvider('metadataRoutesProvider')]
    public function anonymousAndIncompleteSessionsAreBlockedAcrossMetadataRoutes(string $method, string $route): void
    {
        foreach ([false, true] as $loggedIn) {
            $this->sessionLoggedIn = $loggedIn;
            $this->sessionAuthCompleted = false;

            $categoryService = $this->createMock(CategoryService::class);
            $categoryService->expects(self::never())->method('delete');

            $clientService = $this->createMock(ClientService::class);
            $clientService->expects(self::never())->method('delete');
            $clientService->expects(self::never())->method('create');

            $tagService = $this->createMock(TagService::class);
            $tagService->expects(self::never())->method('delete');

            $tagRepository = $this->createMock(TagRepository::class);
            $tagRepository->expects(self::never())->method('update');
            $tagRepository->expects(self::never())->method('create');

            $presetService = $this->createMock(ItemPresetService::class);
            $presetService->expects(self::never())->method('delete');

            $result = $this->dispatchWeb($method, $route, [], [
                CategoryService::class => $categoryService,
                ClientService::class => $clientService,
                TagRepository::class => $tagRepository,
                TagService::class => $tagService,
                ItemPresetService::class => $presetService,
            ]);

            self::assertSame('', $result['body']);
        }
    }

    public static function clientWriteResponseCases(): array
    {
        $cases = [];
        foreach ([
            'client/saveEdit/1' => ['update', 'Client updated'],
            'client/saveCreate' => ['create', 'Client added'],
        ] as $route => [$operation, $success]) {
            $cases[$route . ' missing token'] = [$route, $operation, true, null, 500, 'ERROR', 'Invalid request token'];
            $cases[$route . ' invalid token'] = [$route, $operation, true, 'v2.synthetic-invalid-token', 500, 'ERROR', 'Invalid request token'];
            $cases[$route . ' unprivileged user'] = [
                $route, $operation, false, self::CLIENT_WRITE_CSRF, 200, 'ERROR', "You don't have permission to do this operation",
            ];
            $cases[$route . ' client manager'] = [$route, $operation, true, self::CLIENT_WRITE_CSRF, 200, 'OK', $success];
        }
        $cases['client/saveCreate missing name'] = [
            'client/saveCreate', 'create', true, self::CLIENT_WRITE_CSRF, 400, 'ERROR', 'A client name needed', '',
        ];
        return $cases;
    }

    public static function metadataAuthorizationCases(): array
    {
        $sessionError = [
            'status' => 10,
            'description' => 'Session not started or timed out',
            'data' => [],
            'messages' => [],
        ];

        return [
            'anonymous' => [false, false, true, $sessionError],
            'incomplete session' => [true, false, true, $sessionError],
            'unprivileged' => [true, true, false, [
                'status' => 'ERROR',
                'description' => "You don't have permission to do this operation",
                'data' => null,
            ]],
            'authorized manager' => [true, true, true, null],
        ];
    }

    #[Test]
    #[DataProvider('metadataAuthorizationCases')]
    public function categoryCreateRequiresCompleteSessionAndCategoryPermission(
        bool $loggedIn,
        bool $authCompleted,
        bool $manageCategories,
        ?array $expectedError
    ): void {
        $this->sessionLoggedIn = $loggedIn;
        $this->sessionAuthCompleted = $authCompleted;
        $this->sessionProfile = (new ProfileData())->setMgmCategories($manageCategories);

        $response = $this->dispatchWeb('get', 'category/create', server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertSame(200, $response['code']);
        $json = json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR);

        if ($expectedError !== null) {
            self::assertSame($expectedError, $json);
            return;
        }

        $form = $this->assertCategoryFormResponse($response['contentType'], $json, 'category/saveCreate');
        self::assertCount(1, $form->filterXPath('.//input[@name="name" and @type="text" and @required and @value=""]'));
        self::assertCount(1, $form->filterXPath('.//input[@name="description" and @type="text" and @value=""]'));
    }

    #[Test]
    #[DataProvider('metadataAuthorizationCases')]
    public function categoryEditRequiresCompleteSessionAndCategoryPermissionBeforeLookup(
        bool $loggedIn,
        bool $authCompleted,
        bool $manageCategories,
        ?array $expectedError
    ): void {
        $this->sessionLoggedIn = $loggedIn;
        $this->sessionAuthCompleted = $authCompleted;
        $this->sessionProfile = (new ProfileData())->setMgmCategories($manageCategories);

        $id = 100;
        $category = new Category(['id' => $id, 'name' => 'Synthetic Category', 'description' => 'Synthetic description']);
        $categoryService = $this->createMock(CategoryService::class);
        if ($expectedError === null) {
            $categoryService->expects(self::once())->method('getById')->with($id)->willReturn($category);
        } else {
            $categoryService->expects(self::never())->method('getById');
        }

        $response = $this->dispatchWeb(
            'get',
            'category/edit/' . $id,
            overrides: [CategoryService::class => $categoryService],
            server: ['HTTP_ACCEPT' => 'application/json']
        );
        self::assertSame(200, $response['code']);
        $json = json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR);

        if ($expectedError !== null) {
            self::assertSame($expectedError, $json);
            return;
        }

        $form = $this->assertCategoryFormResponse($response['contentType'], $json, 'category/saveEdit/' . $id);
        $name = $form->filterXPath('.//input[@name="name" and @type="text" and @required and not(@disabled or @readonly)]');
        $description = $form->filterXPath('.//input[@name="description" and @type="text" and not(@disabled or @readonly)]');
        self::assertCount(1, $name);
        self::assertCount(1, $description);
        self::assertSame($category->getName(), $name->attr('value'));
        self::assertSame($category->getDescription(), $description->attr('value'));
    }

    #[Test]
    #[DataProvider('metadataAuthorizationCases')]
    public function categoryViewRequiresCompleteSessionAndCategoryPermissionBeforeLookup(
        bool $loggedIn,
        bool $authCompleted,
        bool $manageCategories,
        ?array $expectedError
    ): void {
        $this->sessionLoggedIn = $loggedIn;
        $this->sessionAuthCompleted = $authCompleted;
        $this->sessionProfile = (new ProfileData())->setMgmCategories($manageCategories);

        $id = 1;
        $name = 'Synthetic Category';
        $description = 'Synthetic category description';
        $categoryService = $this->createMock(CategoryService::class);
        if ($expectedError === null) {
            $categoryService->expects(self::once())->method('getById')->with($id)->willReturn(
                new Category(['id' => $id, 'name' => $name, 'description' => $description])
            );
        } else {
            $categoryService->expects(self::never())->method('getById');
        }

        $response = $this->dispatchWeb(
            'get',
            'category/view/' . $id,
            overrides: [CategoryService::class => $categoryService],
            server: ['HTTP_ACCEPT' => 'application/json']
        );
        self::assertSame(200, $response['code']);
        $json = json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR);

        if ($expectedError !== null) {
            self::assertSame($expectedError, $json);
            return;
        }

        $popup = $this->assertCategoryDialogResponse($response['contentType'], $json);
        $form = $popup->filterXPath('.//form[@id="frmCategories" and @data-action-route=""]');
        self::assertCount(1, $form);
        self::assertSame($name, $form->filterXPath('.//input[@name="name"]')->attr('value'));
        self::assertSame($description, $form->filterXPath('.//input[@name="description"]')->attr('value'));
    }

    #[Test]
    #[DataProvider('metadataAuthorizationCases')]
    public function categorySearchRequiresCompleteSessionAndCategoryPermissionBeforeSearch(
        bool $loggedIn,
        bool $authCompleted,
        bool $manageCategories,
        ?array $expectedError
    ): void {
        $this->sessionLoggedIn = $loggedIn;
        $this->sessionAuthCompleted = $authCompleted;
        $this->sessionProfile = (new ProfileData())->setMgmCategories($manageCategories);

        $categoryService = $this->createMock(CategoryService::class);
        if ($expectedError === null) {
            $category = new Category(['id' => 1, 'name' => 'Synthetic Category', 'description' => 'Synthetic description']);
            $categoryService->expects(self::once())->method('search')
                ->with(self::callback(static fn(ItemSearchDto $search): bool =>
                    $search->getSeachString() === 'Synthetic'
                    && $search->getLimitStart() === 2
                    && $search->getLimitCount() === 2
                ))
                ->willReturn(QueryResult::withTotalNumRows([$category], 3));
        } else {
            $categoryService->expects(self::never())->method('search');
        }

        $response = $this->dispatchWeb(
            'get',
            'category/search',
            overrides: [CategoryService::class => $categoryService],
            server: ['HTTP_ACCEPT' => 'application/json'],
            query: ['search' => 'Synthetic', 'start' => '2', 'count' => '2']
        );
        self::assertSame(200, $response['code']);
        $json = json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR);

        if ($expectedError !== null) {
            self::assertSame($expectedError, $json);
            return;
        }

        $grid = $this->assertHtmlSuccessResponse($response['contentType'], $json);
        $rows = $grid->filterXPath('//tbody[@id="data-rows-tblCategories"]//tr[@data-item-id]');
        self::assertCount(1, $rows);
        self::assertSame('1', $rows->attr('data-item-id'));
        self::assertSame(
            ['Synthetic Category', 'Synthetic description'],
            $rows->filterXPath('.//td[@class="cell-data"]')->each(static fn(Crawler $cell): string => $cell->text())
        );
    }

    private function assertHtmlSuccessResponse(?string $contentType, array $json): Crawler
    {
        self::assertSame('application/json; charset=utf-8', $contentType);
        $html = $json['data']['html'] ?? null;
        self::assertIsString($html);
        self::assertSame(['status' => 'OK', 'description' => '', 'data' => ['html' => $html]], $json);

        return new Crawler($html);
    }

    private function assertCategoryDialogResponse(?string $contentType, array $json): Crawler
    {
        $popup = $this->assertHtmlSuccessResponse($contentType, $json)->filterXPath('//div[@id="box-popup"]');
        self::assertCount(1, $popup);

        return $popup;
    }

    private function assertCategoryFormResponse(?string $contentType, array $json, string $saveRoute): Crawler
    {
        $popup = $this->assertCategoryDialogResponse($contentType, $json);
        $form = $popup->filterXPath(
            './/form[@id="frmCategories" and @method="post"'
            . ' and @data-onsubmit="appMgmt/save" and @data-action-route="' . $saveRoute . '"]'
        );
        self::assertCount(1, $form);
        self::assertCount(1, $form->filterXPath('.//input[@name="isAjax" and @type="hidden" and @value="1"]'));
        self::assertCount(1, $popup->filterXPath('.//button[@form="frmCategories" and (not(@type) or @type="submit")]'));

        return $form;
    }

    #[Test]
    #[TestWith(['category/edit'], 'edit')]
    #[TestWith(['category/view'], 'view')]
    public function categoryDialogReturnsCategoryNotFoundForMissingCategory(string $route): void
    {
        $id = 900001;
        $repository = $this->createMock(CategoryRepository::class);
        $repository->expects(self::once())->method('getById')->with($id)->willReturn(new QueryResult([]));

        $response = $this->dispatchWeb(
            'get',
            $route . '/' . $id,
            overrides: [CategoryRepository::class => $repository],
            server: ['HTTP_ACCEPT' => 'application/json']
        );

        self::assertSame(500, $response['code']);
        self::assertSame('application/json; charset=utf-8', $response['contentType']);
        self::assertSame(
            ['status' => 'ERROR', 'description' => 'Category not found', 'data' => null],
            json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR)
        );
    }

    public static function categoryCreateRejectionCases(): array
    {
        return [
            'missing token' => [null, 'Synthetic Category', 500, 'Invalid request token'],
            'invalid token' => ['v2.synthetic-invalid-token', 'Synthetic Category', 500, 'Invalid request token'],
            'missing name' => [self::CATEGORY_WRITE_CSRF, '', 400, 'A category name needed'],
        ];
    }

    #[Test]
    #[DataProvider('categoryCreateRejectionCases')]
    public function categoryCreateRejectsInvalidRequestBeforeWriting(
        ?string $token,
        string $name,
        int $code,
        string $description
    ): void {
        $categoryService = $this->createMock(CategoryService::class);
        $categoryService->expects(self::never())->method('create');

        $server = ['HTTP_ACCEPT' => 'application/json'];
        if ($token !== null) {
            $server['HTTP_X_CSRF'] = $token;
        }
        $result = $this->dispatchWeb(
            'post',
            'category/saveCreate',
            ['name' => $name],
            [CategoryService::class => $categoryService],
            $server,
            self::CATEGORY_WRITE_CSRF
        );

        self::assertSame($code, $result['code']);
        self::assertSame(
            ['status' => 'ERROR', 'description' => $description, 'data' => null],
            json_decode($result['body'], true, 512, JSON_THROW_ON_ERROR)
        );
    }

    public static function metadataWriteAuthorizationCases(): array
    {
        $tokenError = ['status' => 'ERROR', 'description' => 'Invalid request token', 'data' => null];

        return [
            ...self::metadataAuthorizationCases(),
            'missing token' => [true, true, true, $tokenError, null, 500],
            'invalid token' => [true, true, true, $tokenError, 'v2.synthetic-invalid-token', 500],
        ];
    }

    #[Test]
    #[DataProvider('metadataWriteAuthorizationCases')]
    public function categorySaveEditRequiresCompleteSessionPermissionAndToken(
        bool $loggedIn,
        bool $authCompleted,
        bool $manageCategories,
        ?array $expectedError,
        ?string $token = self::CATEGORY_WRITE_CSRF,
        int $expectedCode = 200
    ): void {
        $this->sessionLoggedIn = $loggedIn;
        $this->sessionAuthCompleted = $authCompleted;
        $this->sessionProfile = (new ProfileData())->setMgmCategories($manageCategories);

        $id = 1;
        $name = 'Synthetic Edited Category';
        $description = 'Synthetic edited description';
        $categoryService = $this->createMock(CategoryService::class);
        if ($expectedError === null) {
            $categoryService->expects(self::once())->method('update')->with(self::callback(
                static fn(Category $category): bool => $category->getId() === $id
                    && $category->getName() === $name
                    && $category->getDescription() === $description
            ));
        } else {
            $categoryService->expects(self::never())->method('update');
        }

        $server = ['HTTP_ACCEPT' => 'application/json'];
        if ($token !== null) {
            $server['HTTP_X_CSRF'] = $token;
        }
        $result = $this->dispatchWeb(
            'post',
            'category/saveEdit/' . $id,
            ['name' => $name, 'description' => $description],
            [CategoryService::class => $categoryService],
            $server,
            self::CATEGORY_WRITE_CSRF
        );

        self::assertSame($expectedCode, $result['code']);
        self::assertSame(
            $expectedError ?? ['status' => 'OK', 'description' => 'Category updated', 'data' => null],
            json_decode($result['body'], true, 512, JSON_THROW_ON_ERROR)
        );
    }

    #[Test]
    #[DataProvider('clientWriteResponseCases')]
    public function clientWriteEnforcesTokenPermissionAndValidation(
        string $route,
        string $operation,
        bool $manageClients,
        ?string $token,
        int $code,
        string $status,
        string $description,
        string $name = 'Synthetic Client'
    ): void {
        $this->sessionProfile = (new ProfileData())->setMgmCustomers($manageClients);
        $clientService = $this->createMock(ClientService::class);
        if ($status === 'OK') {
            $clientId = $operation === 'update' ? 1 : null;
            $write = $clientService->expects(self::once())->method($operation)->with(self::callback(
                static fn(Client $client): bool => $client->getId() === $clientId
                    && $client->getName() === $name
                    && $client->getIsGlobal() === 1
            ));
            if ($operation === 'create') {
                $write->willReturn(100);
            }
        } else {
            $clientService->expects(self::never())->method($operation);
        }

        $server = ['HTTP_ACCEPT' => 'application/json'];
        if ($token !== null) {
            $server['HTTP_X_CSRF'] = $token;
        }
        $result = $this->dispatchWeb(
            'post',
            $route,
            ['name' => $name, 'isglobal' => 'on'],
            [ClientService::class => $clientService],
            $server,
            self::CLIENT_WRITE_CSRF
        );
        self::assertSame($code, $result['code']);
        self::assertSame(
            ['status' => $status, 'description' => $description, 'data' => null],
            json_decode($result['body'], true, 512, JSON_THROW_ON_ERROR)
        );
    }

    #[Test]
    #[DataProvider('tagWriteResponseCases')]
    public function tagWriteEnforcesTokenPermissionAndValidation(
        string $route,
        string $operation,
        bool $manageTags,
        ?string $token,
        int $code,
        string $status,
        string $description,
        string $name = 'Synthetic Tag',
        int|SPException|null $writeOutcome = null,
        ?string $data = null
    ): void {
        $this->sessionProfile = (new ProfileData())->setMgmTags($manageTags);
        $repository = $this->createMock(TagRepository::class);
        if ($writeOutcome === null) {
            $repository->expects(self::never())->method($operation);
        } else {
            $tagId = $operation === 'update' ? 1 : 0;
            $write = $repository->expects(self::once())->method($operation)->with(self::callback(
                static fn(Tag $tag): bool => $tag->getId() === $tagId && $tag->getName() === $name
            ));
            if ($writeOutcome instanceof SPException) {
                $write->willThrowException($writeOutcome);
            } elseif ($operation === 'create') {
                $write->willReturn(new QueryResult(affectedNumRows: 1, lastId: $writeOutcome));
            } else {
                $write->willReturn($writeOutcome);
            }
        }

        $server = ['HTTP_ACCEPT' => 'application/json'];
        if ($token !== null) {
            $server['HTTP_X_CSRF'] = $token;
        }
        $result = $this->dispatchWeb(
            'post',
            $route,
            ['name' => $name],
            [TagRepository::class => $repository],
            $server,
            self::TAG_WRITE_CSRF
        );
        self::assertSame($code, $result['code']);
        self::assertSame(
            ['status' => $status, 'description' => $description, 'data' => $data],
            json_decode($result['body'], true, 512, JSON_THROW_ON_ERROR)
        );
    }

    public static function tagWriteResponseCases(): array
    {
        $cases = [];
        foreach ([
            'tag/saveEdit/1' => ['update', 'Tag updated', 1],
            'tag/saveCreate' => ['create', 'Tag added', 100],
        ] as $route => [$operation, $success, $writeOutcome]) {
            $cases[$route . ' missing token'] = [$route, $operation, true, null, 500, 'ERROR', 'Invalid request token'];
            $cases[$route . ' invalid token'] = [
                $route, $operation, true, 'v2.synthetic-invalid-token', 500, 'ERROR', 'Invalid request token',
            ];
            $cases[$route . ' unprivileged user'] = [
                $route, $operation, false, self::TAG_WRITE_CSRF, 200, 'ERROR', "You don't have permission to do this operation",
            ];
            $cases[$route . ' tag manager'] = [
                $route, $operation, true, self::TAG_WRITE_CSRF, 200, 'OK', $success, 'Synthetic Tag', $writeOutcome,
            ];
            $cases[$route . ' missing name'] = [
                $route, $operation, true, self::TAG_WRITE_CSRF, 200, 'ERROR', 'A tag name is needed', '',
            ];
            $cases[$route . ' duplicate name'] = [
                $route, $operation, true, self::TAG_WRITE_CSRF, 200, 'ERROR', 'Duplicated tag', 'Existing Tag',
                new DuplicatedItemException('Duplicated tag'),
            ];
        }
        $cases['tag/saveCreate normalized hash collision'] = [
            'tag/saveCreate', 'create', true, self::TAG_WRITE_CSRF, 200, 'ERROR', 'Integrity constraint', 'Existing.Tag',
            ConstraintException::error('Integrity constraint', 'Synthetic duplicate hash'), 'Synthetic duplicate hash',
        ];
        return $cases;
    }

    #[Test]
    public function unprivilegedUserIsDeniedMetadataRoutesUnderRealAclWhileCustomFieldViewPassIgnoresAdminAcc(): void
    {
        $this->sessionUser = $this->makeUserDto(20, false);
        $this->sessionProfile = new ProfileData();

        foreach (
            [
                ['post', 'category/saveCreate'],
                ['post', 'category/delete/1'],
                ['post', 'client/saveCreate'],
                ['post', 'client/delete/1'],
                ['post', 'tag/saveCreate'],
                ['post', 'tag/delete/1'],
                ['post', 'customField/saveCreate'],
                ['post', 'customField/delete/1'],
                ['post', 'itemPreset/saveCreate'],
                ['post', 'itemPreset/delete/1'],
            ] as [$method, $route]
        ) {
            $res = $this->dispatchWeb($method, $route);
            $json = json_decode($res['body'], true, 512, JSON_THROW_ON_ERROR);
            self::assertSame('ERROR', $json['status'] ?? null, $route);
            self::assertSame('You don\'t have permission to do this operation', $json['description'] ?? null, $route);
        }

        // Real Acl check: CUSTOMFIELD_VIEW_PASS relies solely on accViewPass, ignoring isAdminAcc=true
        $sessionAccAdmin = $this->createStub(SessionContext::class);
        $sessionAccAdmin->method('getUserData')->willReturn(
            new UserDto(
                id: 21,
                login: 'accadmin',
                userGroupId: 1,
                userGroupName: 'Admins',
                userProfileId: 1,
                isAdminApp: false,
                isAdminAcc: true,
                lastUpdateMPass: 1000
            )
        );
        $sessionAccAdmin->method('getUserProfile')->willReturn(new ProfileData());

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('get', 'index.php'),
            [
                Context::class => $sessionAccAdmin,
                SessionContext::class => $sessionAccAdmin,
                AclInterface::class => factory(
                    static fn(ContainerInterface $c): Acl => new Acl(
                        $c->get(Context::class),
                        $c->get(EventDispatcherInterface::class),
                        $c->get(ActionsInterface::class)
                    )
                ),
            ]
        );
        /** @var AclInterface $realAcl */
        $realAcl = $container->get(AclInterface::class);
        self::assertFalse($realAcl->checkUserAccess(AclActionsInterface::CUSTOMFIELD_VIEW_PASS));
    }

    #[Test]
    public function categoryAndClientDeleteLackExceptionHandlingReturningHttp500OnConstraintOrMissingItem(): void
    {
        $categoryService = $this->createMock(CategoryService::class);
        $categoryService->expects(self::once())
            ->method('delete')
            ->with(1)
            ->willThrowException(ConstraintException::error('Category in use'));

        $catRes = $this->dispatchWeb('post', 'category/delete/1', [], [
            CategoryService::class => $categoryService,
        ]);
        self::assertSame(500, $catRes['code']);
        self::assertSame(
            '{"status":"ERROR","description":"Category in use","data":null}',
            $catRes['body']
        );

        $clientService = $this->createMock(ClientService::class);
        $clientService->expects(self::once())
            ->method('delete')
            ->with(99)
            ->willThrowException(NoSuchItemException::info('Client not found'));

        $clientRes = $this->dispatchWeb('post', 'client/delete/99', [], [
            ClientService::class => $clientService,
        ]);
        self::assertSame(500, $clientRes['code']);
        self::assertSame(
            '{"status":"ERROR","description":"Client not found","data":null}',
            $clientRes['body']
        );
    }

    #[Test]
    public function clientFormMapsGlobalCheckboxAndMetadataCreateIgnoresDemoMode(): void
    {
        /** @var Client|null $createdClient */
        $createdClient = null;
        $clientService = $this->createMock(ClientService::class);
        $clientService->expects(self::once())
            ->method('create')
            ->willReturnCallback(static function (Client $client) use (&$createdClient): int {
                $createdClient = $client;

                return 77;
            });

        $clientRes = $this->dispatchWeb('post', 'client/saveCreate', [
            'name' => 'Acme Corp',
            'description' => 'Global client attempt',
            'isglobal' => '1',
        ], [
            ClientService::class => $clientService,
            CustomFieldDataService::class => $this->createStub(CustomFieldDataService::class),
        ]);

        // Even with isDemoEnabled=true in configOverrides, Client creates successfully
        $clientJson = json_decode($clientRes['body'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('OK', $clientJson['status'] ?? null);
        self::assertSame('Client added', $clientJson['description'] ?? null);
        self::assertNotNull($createdClient);
        self::assertSame(1, $createdClient->getIsGlobal());

        /** @var Category|null $createdCategory */
        $createdCategory = null;
        $categoryService = $this->createMock(CategoryService::class);
        $categoryService->expects(self::once())
            ->method('create')
            ->willReturnCallback(static function (Category $category) use (&$createdCategory): int {
                $createdCategory = $category;

                return 88;
            });

        $catRes = $this->dispatchWeb('post', 'category/saveCreate', [
            'name' => 'Infra',
            'description' => 'Synthetic infrastructure category',
        ], [
            CategoryService::class => $categoryService,
            CustomFieldDataService::class => $this->createStub(CustomFieldDataService::class),
        ], ['HTTP_X_CSRF' => self::CATEGORY_WRITE_CSRF], self::CATEGORY_WRITE_CSRF);
        self::assertSame(200, $catRes['code']);
        self::assertSame(
            ['status' => 'OK', 'description' => 'Category added', 'data' => null],
            json_decode($catRes['body'], true, 512, JSON_THROW_ON_ERROR)
        );
        self::assertNotNull($createdCategory);
        self::assertSame('Infra', $createdCategory->getName());
        self::assertSame('Synthetic infrastructure category', $createdCategory->getDescription());
        // Form does not compute hash pre-insert, so getHash() is null before CategoryService::create()
        self::assertNull($createdCategory->getHash());
    }

    #[Test]
    public function customFieldModuleChangeTriggersDestructiveChangeModuleViaSaveEditController(): void
    {
        $def = (new CustomFieldDefinition())->mutate([
            'id' => 11,
            'name' => 'API Key',
            'typeId' => 1,
            'moduleId' => AclActionsInterface::USER,
            'isEncrypted' => 1,
        ]);

        /** @var CustomFieldDefinition|null $changedDef */
        $changedDef = null;
        $cfDefService = $this->createMock(CustomFieldDefinitionService::class);
        $cfDefService->expects(self::once())->method('getById')->with(11)->willReturn($def);
        $cfDefService->expects(self::once())
            ->method('changeModule')
            ->willReturnCallback(static function (CustomFieldDefinition $newDef) use (&$changedDef): int {
                $changedDef = $newDef;

                return 99;
            });
        $cfDefService->expects(self::never())->method('update');

        $res = $this->dispatchWeb('post', 'customField/saveEdit/11', [
            'name' => 'API Key',
            'type' => '1',
            'module' => (string)AclActionsInterface::ACCOUNT,
            'required' => '1',
        ], [
            CustomFieldDefinitionService::class => $cfDefService,
        ]);

        $json = json_decode($res['body'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('OK', $json['status'] ?? null);
        self::assertNotNull($changedDef);
        self::assertSame(11, $changedDef->getId());
        self::assertSame(AclActionsInterface::ACCOUNT, $changedDef->getModuleId());
    }

    #[Test]
    public function notificationDeleteControllerLacksAclCheckAndAllowsBlankProfileUser(): void
    {
        $this->sessionUser = $this->makeUserDto(90, false);
        $this->sessionProfile = new ProfileData();

        $notificationService = $this->createMock(NotificationService::class);
        $notificationService->expects(self::once())->method('delete')->with(5);
        $notificationService->expects(self::never())->method('deleteAdmin');

        $res = $this->dispatchWeb('post', 'notification/delete/5', [], [
            NotificationService::class => $notificationService,
        ]);

        $json = json_decode($res['body'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('OK', $json['status'] ?? null);
        self::assertSame('Notification deleted', $json['description'] ?? null);
    }

    #[Test]
    #[TestWith([false], 'anonymous')]
    #[TestWith([true], 'incomplete session')]
    public function itemManagerIndexRequiresCompletedSession(bool $loggedIn): void
    {
        $this->sessionLoggedIn = $loggedIn;
        $this->sessionAuthCompleted = false;
        $categoryService = $this->createMock(CategoryService::class);
        $categoryService->expects(self::never())->method('search');

        $result = $this->dispatchWeb(
            'get',
            'itemManager/index',
            overrides: [CategoryService::class => $categoryService],
            server: ['HTTP_ACCEPT' => 'application/json']
        );

        self::assertSame(200, $result['code']);
        self::assertSame([
            'status' => 10,
            'description' => 'Session not started or timed out',
            'data' => [],
            'messages' => [],
        ], json_decode($result['body'], true, 512, JSON_THROW_ON_ERROR));
    }

    #[Test]
    #[DataProvider('itemManagerTabCases')]
    public function itemManagerIndexLoadsOnlyAllowedGrids(
        array $grants,
        bool $filesEnabled,
        bool $isAdminApp,
        array $expectedGrids
    ): void {
        $this->sessionUser = $this->makeUserDto(50, $isAdminApp);
        $this->sessionProfile = new ProfileData($grants);
        $this->configOverrides['isFilesEnabled'] = $filesEnabled;

        $overrides = [];
        foreach ([
            'tblCategories' => CategoryService::class,
            'tblTags' => TagService::class,
            'tblClients' => ClientService::class,
            'tblCustomFields' => CustomFieldDefinitionService::class,
            'tblFiles' => AccountFileService::class,
            'tblAccounts' => AccountService::class,
            'tblAccountsHistory' => AccountHistoryService::class,
            'tblItemPreset' => ItemPresetService::class,
        ] as $grid => $serviceClass) {
            $service = $this->createMock($serviceClass);
            if (in_array($grid, $expectedGrids, true)) {
                $service->expects(self::once())
                    ->method('search')
                    ->with(new ItemSearchDto(null, 0, 10))
                    ->willReturn(QueryResult::withTotalNumRows([]));
            } else {
                $service->expects(self::never())->method('search');
            }
            $overrides[$serviceClass] = $service;
        }

        $token = 'v2.synthetic-item-manager-token';
        $result = $this->dispatchWeb(
            'get',
            'itemManager/index',
            overrides: $overrides,
            server: ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest', 'HTTP_X_CSRF' => $token],
            sessionCsrf: $token
        );

        self::assertSame(200, $result['code']);
        $html = new Crawler($result['body']);
        $grids = $html->filterXPath(
            '//div[@role="tabpanel" and @data-tab-route="itemManager/index"]//div[starts-with(@id, "data-table-")]'
        )->extract(['id']);
        self::assertSame(array_map(static fn(string $id): string => 'data-table-' . $id, $expectedGrids), $grids);
        if ($expectedGrids === []) {
            self::assertStringContainsString('No sections available', $html->text());
        }
    }

    public static function itemManagerTabCases(): array
    {
        return [
            'no grants' => [[], true, false, []],
            'categories' => [['mgmCategories' => true], true, false, ['tblCategories']],
            'tags' => [['mgmTags' => true], true, false, ['tblTags']],
            'clients' => [['mgmCustomers' => true], true, false, ['tblClients']],
            'custom fields' => [['mgmCustomFields' => true], true, false, ['tblCustomFields']],
            'files enabled' => [['mgmFiles' => true], true, false, ['tblFiles']],
            'files disabled' => [['mgmFiles' => true], false, false, []],
            'accounts and history' => [['mgmAccounts' => true], true, false, ['tblAccounts', 'tblAccountsHistory']],
            'item presets' => [['mgmItemsPreset' => true], true, false, ['tblItemPreset']],
            'application administrator' => [[], true, true, [
                'tblCategories', 'tblTags', 'tblClients', 'tblCustomFields', 'tblFiles',
                'tblAccounts', 'tblAccountsHistory', 'tblItemPreset',
            ]],
        ];
    }

    #[Test]
    #[DataProvider('metadataWriteAuthorizationCases')]
    public function customFieldSaveCreateRequiresCompleteSessionPermissionAndToken(
        bool $loggedIn,
        bool $authCompleted,
        bool $manageCustomFields,
        ?array $expectedError,
        ?string $token = self::CUSTOM_FIELD_WRITE_CSRF,
        int $expectedCode = 200
    ): void {
        $this->sessionLoggedIn = $loggedIn;
        $this->sessionAuthCompleted = $authCompleted;
        $this->sessionProfile = (new ProfileData())->setMgmCustomFields($manageCustomFields);

        $name = 'Synthetic custom field';
        $help = 'Synthetic field instructions';
        $module = AclActionsInterface::CATEGORY;
        $definitionService = $this->createMock(CustomFieldDefinitionService::class);
        if ($expectedError === null) {
            $definitionService->expects(self::once())->method('create')->with(self::callback(
                static fn(CustomFieldDefinition $definition): bool => $definition->getId() === null
                    && $definition->getName() === $name
                    && $definition->getHelp() === $help
                    && $definition->getModuleId() === $module
                    && $definition->getTypeId() === 1
                    && $definition->getRequired() === 1
                    && $definition->getIsEncrypted() === 1
            ))->willReturn(42);
        } else {
            $definitionService->expects(self::never())->method('create');
        }

        $server = ['HTTP_ACCEPT' => 'application/json'];
        if ($token !== null) {
            $server['HTTP_X_CSRF'] = $token;
        }
        $response = $this->dispatchWeb(
            'post',
            'customField/saveCreate',
            ['name' => $name, 'help' => $help, 'module' => $module, 'type' => 1, 'required' => '1', 'encrypted' => '1'],
            [CustomFieldDefinitionService::class => $definitionService],
            $server,
            self::CUSTOM_FIELD_WRITE_CSRF
        );

        self::assertSame($expectedCode, $response['code']);
        self::assertSame(
            $expectedError ?? ['status' => 'OK', 'description' => 'Field added', 'data' => null],
            json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR)
        );
        if ($expectedError === null) {
            self::assertSame('application/json; charset=utf-8', $response['contentType']);
        }
    }

    #[Test]
    #[DataProvider('metadataWriteAuthorizationCases')]
    public function itemPresetSaveCreateRequiresCompleteSessionPermissionAndToken(
        bool $loggedIn,
        bool $authCompleted,
        bool $manageItemPresets,
        ?array $expectedError,
        ?string $token = self::ITEM_PRESET_WRITE_CSRF,
        int $expectedCode = 200
    ): void {
        $this->sessionLoggedIn = $loggedIn;
        $this->sessionAuthCompleted = $authCompleted;
        $this->sessionProfile = (new ProfileData())->setMgmItemsPreset($manageItemPresets);

        $presetService = $this->createMock(ItemPresetService::class);
        if ($expectedError === null) {
            $presetService->expects(self::once())->method('create')->willReturnCallback(
                static function (ItemPreset $preset): int {
                    self::assertNull($preset->getId());
                    self::assertSame(ItemPresetInterface::ITEM_TYPE_ACCOUNT_PASSWORD, $preset->getType());
                    self::assertSame(2, $preset->getUserId());
                    self::assertSame(5, $preset->getPriority());
                    $password = $preset->hydrate(Password::class);
                    self::assertInstanceOf(Password::class, $password);
                    self::assertSame(16, $password->getLength());
                    self::assertTrue($password->isUseNumbers());

                    return 42;
                }
            );
        } else {
            $presetService->expects(self::never())->method('create');
        }

        $server = ['HTTP_ACCEPT' => 'application/json'];
        if ($token !== null) {
            $server['HTTP_X_CSRF'] = $token;
        }
        $response = $this->dispatchWeb(
            'post',
            'itemPreset/saveCreate',
            [
                'type' => ItemPresetInterface::ITEM_TYPE_ACCOUNT_PASSWORD,
                'user_id' => '2',
                'priority' => '5',
                'length' => '16',
                'use_numbers_enabled' => '1',
            ],
            [ItemPresetService::class => $presetService],
            $server,
            self::ITEM_PRESET_WRITE_CSRF
        );

        self::assertSame($expectedCode, $response['code']);
        self::assertSame(
            $expectedError ?? ['status' => 'OK', 'description' => 'Value created', 'data' => null],
            json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR)
        );
        if ($expectedError === null) {
            self::assertSame('application/json; charset=utf-8', $response['contentType']);
        }
    }

    #[Test]
    #[DataProvider('metadataAuthorizationCases')]
    public function itemPresetCreateRequiresCompleteSessionAndPresetPermission(
        bool $loggedIn,
        bool $authCompleted,
        bool $manageItemPresets,
        ?array $expectedError
    ): void {
        $this->sessionLoggedIn = $loggedIn;
        $this->sessionAuthCompleted = $authCompleted;
        $this->sessionProfile = (new ProfileData())->setMgmItemsPreset($manageItemPresets);

        $types = [
            ItemPresetInterface::ITEM_TYPE_ACCOUNT_PASSWORD => [
                './/input[@name="length" and @type="number"]',
                './/input[@name="use_numbers_enabled" and @type="checkbox"]',
            ],
            ItemPresetInterface::ITEM_TYPE_ACCOUNT_PERMISSION => [
                './/select[@name="users_view[]" and @multiple]',
                './/select[@name="user_groups_edit[]" and @multiple]',
            ],
            ItemPresetInterface::ITEM_TYPE_ACCOUNT_PRIVATE => [
                './/input[@name="private_user_enabled" and @type="checkbox"]',
                './/input[@name="private_group_enabled" and @type="checkbox"]',
            ],
            ItemPresetInterface::ITEM_TYPE_SESSION_TIMEOUT => [
                './/input[@name="ip_address" and @type="text" and @required]',
                './/input[@name="timeout" and @type="number" and @required and @value="3600"]',
            ],
        ];
        foreach ($types as $type => $fields) {
            $response = $this->dispatchWeb('get', 'itemPreset/create/' . $type, server: ['HTTP_ACCEPT' => 'application/json']);
            self::assertSame(200, $response['code'], $type);
            $json = json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR);
            if ($expectedError !== null) {
                self::assertSame($expectedError, $json, $type);
                continue;
            }

            $popup = $this->assertHtmlSuccessResponse($response['contentType'], $json)
                ->filterXPath('//div[@id="box-popup"]');
            self::assertCount(1, $popup, $type);
            $form = $popup->filterXPath(
                './/form[@id="frmItemPreset" and @method="post"'
                . ' and @data-onsubmit="appMgmt/save" and @data-action-route="itemPreset/saveCreate"]'
            );
            self::assertCount(1, $form, $type);
            self::assertSame($type, $form->filterXPath('.//input[@name="type" and @type="hidden"]')->attr('value'));
            self::assertCount(1, $form->filterXPath('.//select[@name="user_id" and not(@disabled)]'), $type);
            self::assertCount(1, $form->filterXPath('.//input[@name="isAjax" and @type="hidden" and @value="1"]'), $type);
            foreach ($fields as $field) {
                self::assertCount(1, $form->filterXPath($field), $type . ' ' . $field);
            }
            self::assertCount(1, $popup->filterXPath(
                './/button[@form="frmItemPreset" and not(@disabled) and (not(@type) or @type="submit")]'
            ), $type);
        }
    }

    #[Test]
    #[DataProvider('metadataAuthorizationCases')]
    public function customFieldCreateRequiresCompleteSessionAndCustomFieldPermission(
        bool $loggedIn,
        bool $authCompleted,
        bool $manageCustomFields,
        ?array $expectedError
    ): void {
        $this->sessionLoggedIn = $loggedIn;
        $this->sessionAuthCompleted = $authCompleted;
        $this->sessionProfile = (new ProfileData())->setMgmCustomFields($manageCustomFields);

        $response = $this->dispatchWeb('get', 'customField/create', server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertSame(200, $response['code']);
        $json = json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR);

        if ($expectedError !== null) {
            self::assertSame($expectedError, $json);
            return;
        }

        $popup = $this->assertHtmlSuccessResponse($response['contentType'], $json)
            ->filterXPath('//div[@id="box-popup"]');
        self::assertCount(1, $popup);

        $form = $popup->filterXPath(
            './/form[@id="frmCustomFields" and @method="post"'
            . ' and @data-onsubmit="appMgmt/save" and @data-action-route="customField/saveCreate"]'
        );
        self::assertCount(1, $form);
        self::assertCount(1, $form->filterXPath('.//input[@name="name" and @type="text" and @required and @value=""]'));
        self::assertCount(1, $form->filterXPath('.//input[@name="help" and @type="text" and @value=""]'));
        self::assertCount(1, $form->filterXPath('.//select[@name="type" and not(@disabled)]'));
        self::assertCount(1, $form->filterXPath('.//select[@name="module" and not(@disabled)]'));
        self::assertCount(1, $form->filterXPath('.//input[@name="required" and @type="checkbox" and not(@checked)]'));
        self::assertCount(1, $form->filterXPath('.//input[@name="encrypted" and @type="checkbox" and not(@checked)]'));
        self::assertCount(1, $form->filterXPath('.//input[@name="isAjax" and @type="hidden" and @value="1"]'));
        self::assertCount(1, $popup->filterXPath(
            './/button[@form="frmCustomFields" and not(@disabled) and (not(@type) or @type="submit")]'
        ));
    }

    #[Test]
    #[DataProvider('metadataWriteAuthorizationCases')]
    public function customFieldSaveEditRequiresCompleteSessionPermissionAndToken(
        bool $loggedIn,
        bool $authCompleted,
        bool $manageCustomFields,
        ?array $expectedError,
        ?string $token = self::CUSTOM_FIELD_WRITE_CSRF,
        int $expectedCode = 200
    ): void {
        $this->sessionLoggedIn = $loggedIn;
        $this->sessionAuthCompleted = $authCompleted;
        $this->sessionProfile = (new ProfileData())->setMgmCustomFields($manageCustomFields);

        $id = 11;
        $module = AclActionsInterface::CATEGORY;
        $name = 'Synthetic edited field';
        $help = 'Synthetic edited instructions';
        $definitionService = $this->createMock(CustomFieldDefinitionService::class);
        $definitionService->expects(self::never())->method('changeModule');
        if ($expectedError === null) {
            $definitionService->expects(self::once())->method('getById')->with($id)->willReturn(
                new CustomFieldDefinition(['id' => $id, 'moduleId' => $module])
            );
            $definitionService->expects(self::once())->method('update')->with(self::callback(
                static fn(CustomFieldDefinition $definition): bool => $definition->getId() === $id
                    && $definition->getName() === $name
                    && $definition->getHelp() === $help
                    && $definition->getModuleId() === $module
                    && $definition->getTypeId() === 1
                    && $definition->getRequired() === 1
                    && $definition->getIsEncrypted() === 1
            ));
        } else {
            $definitionService->expects(self::never())->method('getById');
            $definitionService->expects(self::never())->method('update');
        }

        $server = ['HTTP_ACCEPT' => 'application/json'];
        if ($token !== null) {
            $server['HTTP_X_CSRF'] = $token;
        }
        $response = $this->dispatchWeb(
            'post',
            'customField/saveEdit/' . $id,
            ['name' => $name, 'help' => $help, 'module' => $module, 'type' => 1, 'required' => '1', 'encrypted' => '1'],
            [CustomFieldDefinitionService::class => $definitionService],
            $server,
            self::CUSTOM_FIELD_WRITE_CSRF
        );

        self::assertSame($expectedCode, $response['code']);
        self::assertSame(
            $expectedError ?? ['status' => 'OK', 'description' => 'Field updated', 'data' => null],
            json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR)
        );
        if ($expectedError === null) {
            self::assertSame('application/json; charset=utf-8', $response['contentType']);
        }
    }

    #[Test]
    #[DataProvider('metadataAuthorizationCases')]
    public function customFieldEditRequiresCompleteSessionAndCustomFieldPermissionBeforeLookup(
        bool $loggedIn,
        bool $authCompleted,
        bool $manageCustomFields,
        ?array $expectedError
    ): void {
        $this->sessionLoggedIn = $loggedIn;
        $this->sessionAuthCompleted = $authCompleted;
        $this->sessionProfile = (new ProfileData())->setMgmCustomFields($manageCustomFields);

        $id = 11;
        $definitionService = $this->createMock(CustomFieldDefinitionService::class);
        if ($expectedError === null) {
            $definitionService->expects(self::once())->method('getById')->with($id)->willReturn(
                new CustomFieldDefinition([
                    'id' => $id,
                    'name' => 'Synthetic field',
                    'help' => 'Synthetic field instructions',
                    'moduleId' => AclActionsInterface::CATEGORY,
                    'typeId' => 2,
                    'required' => 1,
                    'isEncrypted' => 0,
                ])
            );
        } else {
            $definitionService->expects(self::never())->method('getById');
        }
        $typeService = $this->createConfiguredStub(CustomFieldTypeService::class, [
            'getAll' => [
                new CustomFieldType(['id' => 1, 'name' => 'text', 'text' => 'Text']),
                new CustomFieldType(['id' => 2, 'name' => 'password', 'text' => 'Password']),
            ],
        ]);

        $response = $this->dispatchWeb(
            'get',
            'customField/edit/' . $id,
            overrides: [
                CustomFieldDefinitionService::class => $definitionService,
                CustomFieldTypeService::class => $typeService,
            ],
            server: ['HTTP_ACCEPT' => 'application/json']
        );
        self::assertSame(200, $response['code']);
        $json = json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR);

        if ($expectedError !== null) {
            self::assertSame($expectedError, $json);
            return;
        }

        $popup = $this->assertHtmlSuccessResponse($response['contentType'], $json)
            ->filterXPath('//div[@id="box-popup"]');
        self::assertCount(1, $popup);

        $form = $popup->filterXPath(
            './/form[@id="frmCustomFields" and @method="post"'
            . ' and @data-onsubmit="appMgmt/save" and @data-action-route="customField/saveEdit/' . $id . '"]'
        );
        self::assertCount(1, $form);
        $name = $form->filterXPath('.//input[@name="name" and @type="text" and @required and not(@disabled or @readonly)]');
        $help = $form->filterXPath('.//input[@name="help" and @type="text" and not(@disabled or @readonly)]');
        self::assertCount(1, $name);
        self::assertSame('Synthetic field', $name->attr('value'));
        self::assertCount(1, $help);
        self::assertSame('Synthetic field instructions', $help->attr('value'));
        foreach (['type' => 2, 'module' => AclActionsInterface::CATEGORY] as $field => $value) {
            $selected = $form->filterXPath('.//select[@name="' . $field . '" and not(@disabled)]/option[@selected]');
            self::assertCount(1, $selected);
            self::assertSame((string)$value, $selected->attr('value'));
        }
        self::assertCount(1, $form->filterXPath('.//input[@name="required" and @type="checkbox" and @checked]'));
        self::assertCount(1, $form->filterXPath('.//input[@name="encrypted" and @type="checkbox" and not(@checked)]'));
        self::assertCount(1, $form->filterXPath('.//input[@name="isAjax" and @type="hidden" and @value="1"]'));
        self::assertCount(1, $popup->filterXPath(
            './/button[@form="frmCustomFields" and not(@disabled) and (not(@type) or @type="submit")]'
        ));
    }

    #[Test]
    public function customFieldEditReturnsFieldNotFoundForMissingDefinition(): void
    {
        $id = 900001;
        $repository = $this->createMock(CustomFieldDefinitionRepository::class);
        $repository->expects(self::once())->method('getById')->with($id)->willReturn(new QueryResult([]));

        $response = $this->dispatchWeb(
            'get',
            'customField/edit/' . $id,
            overrides: [CustomFieldDefinitionRepository::class => $repository],
            server: ['HTTP_ACCEPT' => 'application/json']
        );

        self::assertSame(200, $response['code']);
        self::assertSame('application/json; charset=utf-8', $response['contentType']);
        self::assertSame(
            ['status' => 'ERROR', 'description' => 'Field not found', 'data' => null],
            json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR)
        );
    }

    #[Test]
    #[DataProvider('metadataAuthorizationCases')]
    public function customFieldSearchRequiresCompleteSessionAndCustomFieldPermissionBeforeSearch(
        bool $loggedIn,
        bool $authCompleted,
        bool $manageCustomFields,
        ?array $expectedError
    ): void {
        $this->sessionLoggedIn = $loggedIn;
        $this->sessionAuthCompleted = $authCompleted;
        $this->sessionProfile = (new ProfileData())->setMgmCustomFields($manageCustomFields);

        $definitionService = $this->createMock(CustomFieldDefinitionService::class);
        if ($expectedError === null) {
            $field = new CustomFieldDefinitionSearchResult([
                'id' => 11,
                'name' => 'Synthetic field',
                'moduleId' => AclActionsInterface::CATEGORY,
                'typeName' => 'Text',
            ]);
            $definitionService->expects(self::once())->method('search')
                ->with(self::callback(static fn(ItemSearchDto $search): bool =>
                    $search->getSeachString() === 'Synthetic'
                    && $search->getLimitStart() === 2
                    && $search->getLimitCount() === 2
                ))
                ->willReturn(QueryResult::withTotalNumRows([$field], 3));
        } else {
            $definitionService->expects(self::never())->method('search');
        }

        $response = $this->dispatchWeb(
            'get',
            'customField/search',
            overrides: [CustomFieldDefinitionService::class => $definitionService],
            server: ['HTTP_ACCEPT' => 'application/json'],
            query: ['search' => 'Synthetic', 'start' => '2', 'count' => '2']
        );
        self::assertSame(200, $response['code']);
        $json = json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR);

        if ($expectedError !== null) {
            self::assertSame($expectedError, $json);
            return;
        }

        $grid = $this->assertHtmlSuccessResponse($response['contentType'], $json);
        $rows = $grid->filterXPath('//tbody[@id="data-rows-tblCustomFields"]//tr[@data-item-id]');
        self::assertCount(1, $rows);
        self::assertSame('11', $rows->attr('data-item-id'));
        self::assertSame(
            ['Synthetic field', 'Categories', 'Text'],
            $rows->filterXPath('.//td[@class="cell-data"]')->each(static fn(Crawler $cell): string => $cell->text())
        );
        self::assertCount(1, $grid->filterXPath(
            '//*[@id="btn-pager-prev" and @data-action-form="frmSearchCustomField"'
            . ' and @data-onclick="appMgmt/nav" and @data-start="0" and @data-count="2"]'
        ));
    }

    #[Test]
    #[DataProvider('metadataAuthorizationCases')]
    public function authTokenSearchRequiresCompleteSessionAndApiTokenPermission(
        bool $loggedIn,
        bool $authCompleted,
        bool $manageApiTokens,
        ?array $expectedError
    ): void {
        $this->sessionLoggedIn = $loggedIn;
        $this->sessionAuthCompleted = $authCompleted;
        $this->sessionProfile = (new ProfileData())->setMgmApiTokens($manageApiTokens);

        $tokenService = $this->createMock(AuthTokenService::class);
        if ($expectedError === null) {
            $token = new AuthToken([
                'id' => 17,
                'login' => 'synthetic_owner',
                'actionId' => AclActionsInterface::CLIENT_SEARCH,
                'expireDate' => null,
            ]);
            $tokenService->expects(self::once())->method('search')
                ->with(self::callback(static fn(ItemSearchDto $search): bool =>
                    $search->getSeachString() === 'synthetic'
                    && $search->getLimitStart() === 2
                    && $search->getLimitCount() === 2
                ))
                ->willReturn(QueryResult::withTotalNumRows([$token], 3));
        } else {
            $tokenService->expects(self::never())->method('search');
        }

        $response = $this->dispatchWeb(
            'get',
            'authToken/search',
            overrides: [AuthTokenService::class => $tokenService],
            server: ['HTTP_ACCEPT' => 'application/json'],
            query: ['search' => 'synthetic', 'start' => '2', 'count' => '2']
        );
        self::assertSame(200, $response['code']);
        $json = json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR);

        if ($expectedError !== null) {
            self::assertSame($expectedError, $json);
            return;
        }

        $grid = $this->assertHtmlSuccessResponse($response['contentType'], $json);
        $rows = $grid->filterXPath('//tbody[@id="data-rows-tblTokens"]//tr[@data-item-id]');
        self::assertCount(1, $rows);
        self::assertSame('17', $rows->attr('data-item-id'));
        self::assertStringContainsString('synthetic_owner', $rows->text());
    }

    protected function getConfigData(): array
    {
        return array_merge(parent::getConfigData(), $this->configOverrides);
    }

    private function makeUserDto(int $id, bool $isAdminApp): UserDto
    {
        return new UserDto(
            id: $id,
            login: 'user_' . $id,
            userGroupId: 1,
            userGroupName: 'Admins',
            userProfileId: 1,
            isAdminApp: $isAdminApp,
            lastUpdateMPass: 1000
        );
    }

    /**
     * @param array<string, mixed> $post
     * @param array<class-string, mixed> $overrides
     * @param array<string, mixed> $query
     * @return array{body: string, code: int, contentType: ?string}
     */
    private function dispatchWeb(
        string $method,
        string $route,
        array $post = [],
        array $overrides = [],
        array $server = [],
        ?string $sessionCsrf = null,
        array $query = []
    ): array {
        $request = IntegrationTestCase::buildRequest($method, 'index.php', ['r' => $route] + $query, $post, [], $server);

        $user = $this->sessionUser ?? $this->makeUserDto(1, false);
        $profile = $this->sessionProfile ?? new ProfileData();
        $loggedIn = $this->sessionLoggedIn;
        $authCompleted = $this->sessionAuthCompleted;

        $sessionStub = $this->createStub(SessionContext::class);
        $sessionStub->method('isLoggedIn')->willReturn($loggedIn);
        $sessionStub->method('getAuthCompleted')->willReturn($authCompleted);
        $sessionStub->method('getUserData')->willReturn($user);
        $sessionStub->method('getUserProfile')->willReturn($profile);
        $sessionStub->method('getLocale')->willReturn('en_US');
        $sessionStub->method('getCSRF')->willReturn($sessionCsrf);

        $baseOverrides = [
            Context::class => $sessionStub,
            SessionContext::class => $sessionStub,
            AclInterface::class => factory(
                static fn(ContainerInterface $c): Acl => new Acl(
                    $c->get(Context::class),
                    $c->get(EventDispatcherInterface::class),
                    $c->get(ActionsInterface::class)
                )
            ),
            'paths' => decorate(static function (array $paths): array {
                $paths[] = [
                    Path::VIEW,
                    FileSystem::buildPath(REAL_APP_ROOT, 'app', 'modules', 'web', 'themes'),
                ];

                return $paths;
            }),
        ];

        $container = $this->buildContainer($request, array_merge($baseOverrides, $overrides));

        ob_start();
        try {
            IntegrationTestCase::runApp($container);
            $output = (string)ob_get_clean();
        } catch (\Throwable $e) {
            ob_end_clean();
            throw $e;
        }

        /** @var Response $response */
        $response = $container->get(Response::class);

        return [
            'body' => $output,
            'code' => $response->status()->getCode(),
            'contentType' => $response->headers()->get('Content-Type'),
        ];
    }

    #[Test]
    #[DataProvider('metadataAuthorizationCases')]
    public function itemPresetEditRequiresCompleteSessionAndPresetPermissionBeforeLookup(
        bool $loggedIn,
        bool $authCompleted,
        bool $manageItemPresets,
        ?array $expectedError
    ): void {
        $this->sessionLoggedIn = $loggedIn;
        $this->sessionAuthCompleted = $authCompleted;
        $this->sessionProfile = (new ProfileData())->setMgmItemsPreset($manageItemPresets);

        $id = 42;
        $type = ItemPresetInterface::ITEM_TYPE_ACCOUNT_PASSWORD;
        $presetService = $this->createMock(ItemPresetService::class);
        if ($expectedError === null) {
            $preset = (new ItemPreset(['id' => $id, 'type' => $type, 'priority' => 5]))
                ->dehydrate(new Password(length: 16, useNumbers: true));
            $presetService->expects(self::once())->method('getById')->with($id)->willReturn($preset);
        } else {
            $presetService->expects(self::never())->method('getById');
        }

        $response = $this->dispatchWeb(
            'get',
            'itemPreset/edit/' . $id,
            overrides: [ItemPresetService::class => $presetService],
            server: ['HTTP_ACCEPT' => 'application/json']
        );
        self::assertSame(200, $response['code']);
        $json = json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR);

        if ($expectedError !== null) {
            self::assertSame($expectedError, $json);
            return;
        }

        $popup = $this->assertHtmlSuccessResponse($response['contentType'], $json)
            ->filterXPath('//div[@id="box-popup"]');
        self::assertCount(1, $popup);
        self::assertStringContainsString('Edit Value', $popup->filterXPath('.//h2')->text());
        $form = $popup->filterXPath(
            './/form[@id="frmItemPreset" and @method="post"'
            . ' and @data-onsubmit="appMgmt/save" and @data-action-route="itemPreset/saveEdit/' . $id . '"]'
        );
        self::assertCount(1, $form);
        self::assertSame($type, $form->filterXPath('.//input[@name="type" and @type="hidden"]')->attr('value'));
        self::assertCount(1, $form->filterXPath('.//input[@name="priority" and @value="5" and not(@disabled or @readonly)]'));
        self::assertCount(1, $form->filterXPath('.//input[@name="length" and @value="16" and not(@disabled or @readonly)]'));
        self::assertCount(1, $form->filterXPath('.//input[@name="use_numbers_enabled" and @checked and not(@disabled)]'));
        self::assertCount(1, $form->filterXPath('.//input[@name="isAjax" and @type="hidden" and @value="1"]'));
        self::assertCount(1, $popup->filterXPath(
            './/button[@form="frmItemPreset" and not(@disabled) and (not(@type) or @type="submit")]'
        ));
    }

    #[Test]
    public function itemPresetEditReturnsValueNotFoundForMissingPreset(): void
    {
        $this->sessionProfile = (new ProfileData())->setMgmItemsPreset(true);

        $id = 900001;
        $repository = $this->createMock(ItemPresetRepository::class);
        $repository->expects(self::once())->method('getById')->with($id)->willReturn(new QueryResult([]));

        $response = $this->dispatchWeb(
            'get',
            'itemPreset/edit/' . $id,
            overrides: [ItemPresetRepository::class => $repository],
            server: ['HTTP_ACCEPT' => 'application/json']
        );

        self::assertSame(200, $response['code']);
        self::assertSame('application/json; charset=utf-8', $response['contentType']);
        self::assertSame(
            ['status' => 'ERROR', 'description' => 'Value not found', 'data' => null],
            json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR)
        );
    }

    #[Test]
    #[DataProvider('metadataWriteAuthorizationCases')]
    public function itemPresetSaveEditRequiresCompleteSessionPermissionAndToken(
        bool $loggedIn,
        bool $authCompleted,
        bool $manageItemPresets,
        ?array $expectedError,
        ?string $token = self::ITEM_PRESET_WRITE_CSRF,
        int $expectedCode = 200
    ): void {
        $this->sessionLoggedIn = $loggedIn;
        $this->sessionAuthCompleted = $authCompleted;
        $this->sessionProfile = (new ProfileData())->setMgmItemsPreset($manageItemPresets);

        $id = 42;
        $presetService = $this->createMock(ItemPresetService::class);
        if ($expectedError === null) {
            $presetService->expects(self::once())->method('update')->willReturnCallback(
                static function (ItemPreset $preset) use ($id): int {
                    self::assertSame($id, $preset->getId());
                    self::assertSame(ItemPresetInterface::ITEM_TYPE_ACCOUNT_PASSWORD, $preset->getType());
                    self::assertSame(2, $preset->getUserId());
                    self::assertSame(5, $preset->getPriority());
                    $password = $preset->hydrate(Password::class);
                    self::assertInstanceOf(Password::class, $password);
                    self::assertSame(16, $password->getLength());
                    self::assertTrue($password->isUseNumbers());

                    return 1;
                }
            );
        } else {
            $presetService->expects(self::never())->method('update');
        }

        $server = ['HTTP_ACCEPT' => 'application/json'];
        if ($token !== null) {
            $server['HTTP_X_CSRF'] = $token;
        }
        $response = $this->dispatchWeb(
            'post',
            'itemPreset/saveEdit/' . $id,
            [
                'type' => ItemPresetInterface::ITEM_TYPE_ACCOUNT_PASSWORD,
                'user_id' => '2',
                'priority' => '5',
                'length' => '16',
                'use_numbers_enabled' => '1',
            ],
            [ItemPresetService::class => $presetService],
            $server,
            self::ITEM_PRESET_WRITE_CSRF
        );

        self::assertSame($expectedCode, $response['code']);
        self::assertSame(
            $expectedError ?? ['status' => 'OK', 'description' => 'Value updated', 'data' => null],
            json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR)
        );
        if ($expectedError === null) {
            self::assertSame('application/json; charset=utf-8', $response['contentType']);
        }
    }

    #[Test]
    #[DataProvider('metadataAuthorizationCases')]
    public function itemPresetSearchRequiresCompleteSessionAndPresetPermissionBeforeSearch(
        bool $loggedIn,
        bool $authCompleted,
        bool $manageItemPresets,
        ?array $expectedError
    ): void {
        $this->sessionLoggedIn = $loggedIn;
        $this->sessionAuthCompleted = $authCompleted;
        $this->sessionProfile = (new ProfileData())->setMgmItemsPreset($manageItemPresets);

        $presetService = $this->createMock(ItemPresetService::class);
        if ($expectedError === null) {
            $preset = new ItemPreset([
                'id' => 42,
                'type' => ItemPresetInterface::ITEM_TYPE_SESSION_TIMEOUT,
                'userName' => 'Synthetic User',
                'userGroupName' => 'Synthetic Group',
                'userProfileName' => 'Synthetic Profile',
                'priority' => 7,
                'fixed' => 1,
            ]);
            $presetService->expects(self::once())->method('search')
                ->with(self::callback(static fn(ItemSearchDto $search): bool =>
                    $search->getSeachString() === 'Synthetic'
                    && $search->getLimitStart() === 2
                    && $search->getLimitCount() === 2
                ))
                ->willReturn(QueryResult::withTotalNumRows([$preset], 3));
        } else {
            $presetService->expects(self::never())->method('search');
        }

        $response = $this->dispatchWeb(
            'get',
            'itemPreset/search',
            overrides: [ItemPresetService::class => $presetService],
            server: ['HTTP_ACCEPT' => 'application/json'],
            query: ['search' => 'Synthetic', 'start' => '2', 'count' => '2']
        );
        self::assertSame(200, $response['code']);
        $json = json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR);

        if ($expectedError !== null) {
            self::assertSame($expectedError, $json);
            return;
        }

        $grid = $this->assertHtmlSuccessResponse($response['contentType'], $json);
        $rows = $grid->filterXPath('//tbody[@id="data-rows-tblItemPreset"]//tr[@data-item-id]');
        self::assertCount(1, $rows);
        self::assertSame('42', $rows->attr('data-item-id'));
        self::assertSame(
            ['session.timeout', 'Synthetic User', 'Synthetic Group', 'Synthetic Profile', '7'],
            $rows->filterXPath('.//td[@class="cell-data"]')->each(static fn(Crawler $cell): string => $cell->text())
        );
        self::assertCount(1, $rows->filterXPath('.//i[@role="img" and @aria-label="Yes"]'));
        self::assertCount(1, $grid->filterXPath(
            '//*[@id="btn-pager-prev" and @data-action-form="frmSearchItemPreset"'
            . ' and @data-onclick="appMgmt/nav" and @data-start="0" and @data-count="2"]'
        ));
    }

    #[Test]
    #[DataProvider('metadataAuthorizationCases')]
    public function tagCreateRequiresCompleteSessionAndTagPermission(
        bool $loggedIn,
        bool $authCompleted,
        bool $manageTags,
        ?array $expectedError
    ): void {
        $this->sessionLoggedIn = $loggedIn;
        $this->sessionAuthCompleted = $authCompleted;
        $this->sessionProfile = (new ProfileData())->setMgmTags($manageTags);

        $response = $this->dispatchWeb('get', 'tag/create', server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertSame(200, $response['code']);
        $json = json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR);

        if ($expectedError !== null) {
            self::assertSame($expectedError, $json);
            return;
        }

        $popup = $this->assertHtmlSuccessResponse($response['contentType'], $json)
            ->filterXPath('//div[@id="box-popup"]');
        self::assertCount(1, $popup);
        $form = $popup->filterXPath(
            './/form[@id="frmTags" and @method="post"'
            . ' and @data-onsubmit="appMgmt/save" and @data-action-route="tag/saveCreate"]'
        );
        self::assertCount(1, $form);
        self::assertCount(1, $form->filterXPath(
            './/input[@name="name" and @type="text" and @required and @value="" and not(@disabled or @readonly)]'
        ));
        self::assertCount(1, $form->filterXPath('.//input[@name="isAjax" and @type="hidden" and @value="1"]'));
        self::assertCount(1, $popup->filterXPath(
            './/button[@form="frmTags" and not(@disabled) and (not(@type) or @type="submit")]'
        ));
    }

    #[Test]
    #[DataProvider('metadataAuthorizationCases')]
    public function tagSearchRequiresCompleteSessionAndTagPermissionBeforeSearch(
        bool $loggedIn,
        bool $authCompleted,
        bool $manageTags,
        ?array $expectedError
    ): void {
        $this->sessionLoggedIn = $loggedIn;
        $this->sessionAuthCompleted = $authCompleted;
        $this->sessionProfile = (new ProfileData())->setMgmTags($manageTags);

        $repository = $this->createMock(TagRepository::class);
        if ($expectedError === null) {
            $tag = new Tag(['id' => 17, 'name' => 'Synthetic Tag']);
            $repository->expects(self::once())->method('search')
                ->with(self::callback(static fn(ItemSearchDto $search): bool =>
                    $search->getSeachString() === 'Synthetic'
                    && $search->getLimitStart() === 2
                    && $search->getLimitCount() === 2
                ))
                ->willReturn(QueryResult::withTotalNumRows([$tag], 3));
        } else {
            $repository->expects(self::never())->method('search');
        }

        $response = $this->dispatchWeb(
            'get',
            'tag/search',
            overrides: [TagRepository::class => $repository],
            server: ['HTTP_ACCEPT' => 'application/json'],
            query: ['search' => 'Synthetic', 'start' => '2', 'count' => '2']
        );
        self::assertSame(200, $response['code']);
        $json = json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR);

        if ($expectedError !== null) {
            self::assertSame($expectedError, $json);
            return;
        }

        $grid = $this->assertHtmlSuccessResponse($response['contentType'], $json);
        $rows = $grid->filterXPath('//tbody[@id="data-rows-tblTags"]//tr[@data-item-id]');
        self::assertCount(1, $rows);
        self::assertSame('17', $rows->attr('data-item-id'));
        self::assertSame('Synthetic Tag', $rows->filterXPath('.//td[@class="cell-data"]')->text());
    }

    #[Test]
    #[DataProvider('metadataAuthorizationCases')]
    public function tagEditRequiresCompleteSessionAndTagPermissionBeforeLookup(
        bool $loggedIn,
        bool $authCompleted,
        bool $manageTags,
        ?array $expectedError
    ): void {
        $this->sessionLoggedIn = $loggedIn;
        $this->sessionAuthCompleted = $authCompleted;
        $this->sessionProfile = (new ProfileData())->setMgmTags($manageTags);

        $id = 100;
        $tag = new Tag(['id' => $id, 'name' => 'Synthetic Tag']);
        $repository = $this->createMock(TagRepository::class);
        if ($expectedError === null) {
            $repository->expects(self::once())->method('getById')->with($id)->willReturn(new QueryResult([$tag]));
        } else {
            $repository->expects(self::never())->method('getById');
        }

        $response = $this->dispatchWeb(
            'get',
            'tag/edit/' . $id,
            overrides: [TagRepository::class => $repository],
            server: ['HTTP_ACCEPT' => 'application/json']
        );
        self::assertSame(200, $response['code']);
        $json = json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR);

        if ($expectedError !== null) {
            self::assertSame($expectedError, $json);
            return;
        }

        $popup = $this->assertHtmlSuccessResponse($response['contentType'], $json)
            ->filterXPath('//div[@id="box-popup"]');
        self::assertCount(1, $popup);
        $form = $popup->filterXPath(
            './/form[@id="frmTags" and @method="post"'
            . ' and @data-onsubmit="appMgmt/save" and @data-action-route="tag/saveEdit/' . $id . '"]'
        );
        self::assertCount(1, $form);
        $name = $form->filterXPath('.//input[@name="name" and @type="text" and @required and not(@disabled or @readonly)]');
        self::assertCount(1, $name);
        self::assertSame($tag->getName(), $name->attr('value'));
        self::assertCount(1, $form->filterXPath('.//input[@name="isAjax" and @type="hidden" and @value="1"]'));
        self::assertCount(1, $popup->filterXPath(
            './/button[@form="frmTags" and not(@disabled) and (not(@type) or @type="submit")]'
        ));
    }

    #[Test]
    #[DataProvider('metadataAuthorizationCases')]
    public function clientEditRequiresCompleteSessionAndClientPermissionBeforeLookup(
        bool $loggedIn,
        bool $authCompleted,
        bool $manageClients,
        ?array $expectedError
    ): void {
        $this->sessionLoggedIn = $loggedIn;
        $this->sessionAuthCompleted = $authCompleted;
        $this->sessionProfile = (new ProfileData())->setMgmCustomers($manageClients);

        $id = 100;
        $client = new Client(['id' => $id, 'name' => 'Synthetic Client']);
        $clientService = $this->createMock(ClientService::class);
        if ($expectedError === null) {
            $clientService->expects(self::once())->method('getById')->with($id)->willReturn($client);
        } else {
            $clientService->expects(self::never())->method('getById');
        }

        $response = $this->dispatchWeb(
            'get',
            'client/edit/' . $id,
            overrides: [ClientService::class => $clientService],
            server: ['HTTP_ACCEPT' => 'application/json']
        );
        self::assertSame(200, $response['code']);
        $json = json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR);

        if ($expectedError !== null) {
            self::assertSame($expectedError, $json);
            return;
        }

        $form = $this->assertHtmlSuccessResponse($response['contentType'], $json)->filterXPath(
            '//form[@id="frmClients" and @data-action-route="client/saveEdit/' . $id . '"]'
        );
        self::assertCount(1, $form);
        $name = $form->filterXPath('.//input[@name="name" and not(@disabled or @readonly)]');
        self::assertCount(1, $name);
        self::assertSame($client->getName(), $name->attr('value'));
    }

    #[Test]
    #[DataProvider('metadataAuthorizationCases')]
    public function clientSearchRequiresCompleteSessionAndClientPermissionBeforeSearch(
        bool $loggedIn,
        bool $authCompleted,
        bool $manageClients,
        ?array $expectedError
    ): void {
        $this->sessionLoggedIn = $loggedIn;
        $this->sessionAuthCompleted = $authCompleted;
        $this->sessionProfile = (new ProfileData())->setMgmCustomers($manageClients);

        $client = new Client([
            'id' => 100,
            'name' => 'Synthetic Client',
            'description' => 'Synthetic client description',
            'isGlobal' => 1,
        ]);
        $clientService = $this->createMock(ClientService::class);
        if ($expectedError === null) {
            $clientService->expects(self::once())->method('search')
                ->with(self::callback(static fn(ItemSearchDto $search): bool =>
                    $search->getSeachString() === 'Synthetic'
                    && $search->getLimitStart() === 2
                    && $search->getLimitCount() === 2
                ))
                ->willReturn(QueryResult::withTotalNumRows([$client], 3));
        } else {
            $clientService->expects(self::never())->method('search');
        }

        $response = $this->dispatchWeb(
            'get',
            'client/search',
            overrides: [ClientService::class => $clientService],
            server: ['HTTP_ACCEPT' => 'application/json'],
            query: ['search' => 'Synthetic', 'start' => '2', 'count' => '2']
        );
        self::assertSame(200, $response['code']);
        $json = json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR);

        if ($expectedError !== null) {
            self::assertSame($expectedError, $json);
            return;
        }

        $grid = $this->assertHtmlSuccessResponse($response['contentType'], $json);
        $rows = $grid->filterXPath('//tbody[@id="data-rows-tblClients"]//tr[@data-item-id]');
        self::assertCount(1, $rows);
        self::assertSame('100', $rows->attr('data-item-id'));
        self::assertSame(
            ['Synthetic Client', 'Synthetic client description', 'YES'],
            $rows->filterXPath('.//td[@class="cell-data"]')->each(static fn(Crawler $cell): string => $cell->text())
        );
    }
}
