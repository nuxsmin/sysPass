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

namespace SP\Modules\Web\Controllers\PublicLink;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use SP\Domain\Account\Ports\PublicLinkAuthorizationService;
use SP\Domain\Account\Ports\PublicLinkRepository;
use SP\Domain\Account\Ports\PublicLinkService;
use SP\Domain\Common\Models\Simple;
use SP\Domain\Core\Acl\AclActionsInterface;
use SP\Domain\Core\Acl\AclInterface;
use SP\Domain\Database\Dtos\QueryResult;
use SP\Domain\User\Dtos\UserDto;
use SP\Tests\BodyChecker;
use SP\Tests\Generators\PublicLinkDataGenerator;
use SP\Tests\IntegrationTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Integration tests for the public link area.
 */
#[Group('integration')]
final class PublicLinkTest extends IntegrationTestCase
{
    private ?int $actorId = null;
    private bool $actorIsAdmin = false;

    protected function getUserDataDto(): UserDto
    {
        $user = parent::getUserDataDto();
        return $this->actorId === null ? $user : $user->mutate(['id' => $this->actorId, 'isAdminApp' => $this->actorIsAdmin]);
    }

    public static function managedViewActors(): array
    {
        return [
            'creator' => [10, false, true],
            'other user' => [11, false, false],
            'administrator' => [12, true, true],
        ];
    }

    #[Test]
    #[DataProvider('managedViewActors')]
    public function managedViewWithActionPermissionEnforcesCreatorOrAdminScoping(
        int $actorId,
        bool $isAdmin,
        bool $allowed
    ): void {
        $this->actorId = $actorId;
        $this->actorIsAdmin = $isAdmin;

        $link = PublicLinkDataGenerator::factory()->buildPublicLinkList()->mutate(['userId' => 10]);
        $repository = $this->createStub(PublicLinkRepository::class);
        $repository->method('getById')->willReturn(
            new QueryResult([new Simple($link->toArray())])
        );

        $output = $this->managedResponse('publicLink/view/100', $repository);
        if ($allowed) {
            $this->checkView($output);
        } else {
            $this->checkViewDenied($output);
        }
    }

    private function managedResponse(string $route, PublicLinkRepository $repository): string
    {
        ob_start();
        try {
            $this->runRoute('get', $route, [PublicLinkRepository::class => $repository]);
        } finally {
            $output = (string) ob_get_clean();
        }
        return $output;
    }

    public static function managedVisitCounts(): array
    {
        return [
            'unused' => [0, 0, '0', '0'],
            'renewed' => [0, 8, '0', '8'],
            'missing current' => [null, 8, '—', '8'],
            'missing lifetime' => [1, null, '1', '—'],
            'both missing' => [null, null, '—', '—'],
            'distinct' => [1, 8, '1', '8'],
        ];
    }

    #[Test]
    #[DataProvider('managedVisitCounts')]
    public function managedVisitsDistinguishMissingCountsFromZero(
        ?int $current,
        ?int $total,
        string $currentText,
        string $totalText
    ): void {
        $this->actorId = 10;
        $link = PublicLinkDataGenerator::factory()->buildPublicLinkList()->mutate([
            'id' => 100,
            'userId' => 10,
            'countViews' => $current,
            'maxCountViews' => 3,
            'totalCountViews' => $total,
        ]);
        $repository = $this->createStub(PublicLinkRepository::class);
        $repository->method('getById')->willReturn(new QueryResult([new Simple($link->toArray())]));
        $repository->method('search')->willReturn(QueryResult::withTotalNumRows([$link], 1));

        $view = $this->decode($this->managedResponse('publicLink/view/100', $repository));
        self::assertSame('OK', $view['status']);
        $dialog = new Crawler($view['data']['html']);
        foreach (['Visits' => $currentText . ' / 3', 'Lifetime visits' => $totalText] as $label => $expected) {
            $cell = $dialog->filterXPath('//tr[td[1][normalize-space(.)="' . $label . '"]]/td[2]');
            self::assertSame([$expected], $cell->evaluate('normalize-space(text()[last()])'));
        }

        $search = $this->decode($this->managedResponse('publicLink/search', $repository));
        self::assertSame('OK', $search['status']);
        $grid = new Crawler($search['data']['html']);
        self::assertSame($currentText . '/3/' . $totalText, $grid->filterXPath('//tr[@data-item-id="100"]/td[7]')->text());
        self::assertSame('Visits (current / limit / lifetime)', $grid->filterXPath('//thead/tr/th[7]')->text());
    }

    #[Test]
    #[BodyChecker('checkSearch')]
    public function search(): void
    {
        $this->runRoute('get', 'publicLink/search');
    }

    #[Test]
    public function create(): void
    {
        ob_start();
        try {
            $this->runRoute('get', 'publicLink/create');
        } finally {
            $output = (string)ob_get_clean();
        }

        $response = $this->decode($output);
        self::assertSame('OK', $response['status']);
        $dialog = new Crawler($response['data']['html']);
        $form = $dialog->filterXPath('//form[@id="frmPublickLink"]');
        self::assertSame('publicLink/saveCreate', $form->attr('data-action-route'));
        self::assertSame('appMgmt/save', $form->attr('data-onsubmit'));
        self::assertCount(1, $form->filterXPath('.//input[@name="notify" and @type="checkbox"]'));
        $save = $dialog->filterXPath('//button[@form="frmPublickLink" and @type="submit"]');
        self::assertCount(1, $save);
        self::assertSame('Save', $save->text());
        self::assertContains('sp-btn-primary', explode(' ', $save->attr('class')));
        $cancel = $dialog->filterXPath('//button[@type="button" and normalize-space(.)="Cancel"]');
        self::assertCount(1, $cancel);
        self::assertContains('btn-popup-close', explode(' ', $cancel->attr('class')));
    }

    #[Test]
    public function removedEditRouteReturnsNotFound(): void
    {
        $container = $this->buildContainer(
            self::buildRequest('get', 'index.php', ['r' => 'publicLink/edit/100']),
            $this->serviceStub()
        );
        ob_start();
        try {
            self::runApp($container);
        } finally {
            ob_end_clean();
        }

        self::assertSame(404, $container->get(\Klein\Response::class)->code());
    }

    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function view(bool $notify): void
    {
        $service = $this->createStub(PublicLinkService::class);
        $service->method('getById')->willReturn(
            PublicLinkDataGenerator::factory()->buildPublicLinkList()->mutate(['notify' => $notify])
        );
        ob_start();
        try {
            $this->runRoute('get', 'publicLink/view/100', [PublicLinkService::class => $service]);
        } finally {
            $output = (string)ob_get_clean();
        }

        $response = $this->decode($output);
        self::assertSame('OK', $response['status']);
        $crawler = new Crawler($response['data']['html']);
        self::assertCount(0, $crawler->filterXPath('//input[@name="notify"]'));
        self::assertCount(0, $crawler->filterXPath('//button[@form="frmPublickLink" and @type="submit"]'));
        $state = $crawler->filterXPath('//tr[td[normalize-space(.)="Notify"]]//span[@class="sp-readonly-value"]');
        self::assertSame($notify ? 'Yes' : 'No', $state->text());
    }

    #[Test]
    #[BodyChecker('checkViewDenied')]
    public function viewWithoutActionPermissionDoesNotLookUpLink(): void
    {
        $acl = $this->createStub(AclInterface::class);
        $acl->method('checkUserAccess')->willReturnCallback(
            static fn(int $action): bool => $action !== AclActionsInterface::PUBLICLINK_VIEW
        );
        $service = $this->createMock(PublicLinkService::class);
        $service->expects(self::never())->method('getById');
        $this->runRoute('get', 'publicLink/view/100', [AclInterface::class => $acl, PublicLinkService::class => $service]);
    }

    public function checkViewDenied(string $output): void
    {
        self::assertSame('ERROR', $this->decode($output)['status']);
    }

    #[Test]
    #[BodyChecker('checkCreated')]
    public function saveCreate(): void
    {
        $this->runRoute(
            'post',
            'publicLink/saveCreate',
            $this->noopService(),
            [],
            ['accountId' => 100]
        );
    }

    #[Test]
    #[BodyChecker('checkCreated')]
    public function saveCreateFromAccount(): void
    {
        $this->runRoute(
            'get',
            'publicLink/saveCreateFromAccount/100/1',
            $this->noopService()
        );
    }

    #[Test]
    #[BodyChecker('checkRefreshed')]
    public function refresh(): void
    {
        $this->runRoute('get', 'publicLink/refresh/100', $this->noopService());
    }

    #[Test]
    #[BodyChecker('checkDeleted')]
    public function deleteSingle(): void
    {
        $this->runRoute('get', 'publicLink/delete/100', $this->noopService());
    }

    #[Test]
    #[BodyChecker('checkDeletedMultiple')]
    public function deleteMultiple(): void
    {
        $this->runRoute('get', 'publicLink/delete', $this->noopService(), ['items' => [100, 200]]);
    }

    public function checkSearch(string $output): void
    {
        $response = $this->decode($output);

        self::assertSame('OK', $response['status']);
        self::assertNotEmpty($response['data']['html']);
    }

    public function checkView(string $output): void
    {
        $response = $this->decode($output);

        self::assertSame('OK', $response['status']);
        self::assertNotEmpty($response['data']['html']);
    }

    public function checkCreated(string $output): void
    {
        self::assertSame('Link created', $this->decode($output)['description']);
    }

    public function checkRefreshed(string $output): void
    {
        self::assertSame('Link updated', $this->decode($output)['description']);
    }

    public function checkDeleted(string $output): void
    {
        self::assertSame('Link deleted', $this->decode($output)['description']);
    }

    public function checkDeletedMultiple(string $output): void
    {
        self::assertSame('Links deleted', $this->decode($output)['description']);
    }

    private function decode(string $output): array
    {
        $decoded = json_decode($output, true);
        if (!is_array($decoded)) {
            self::fail('Invalid JSON: '.substr($output, 0, 400));
        }

        return $decoded;
    }

    private function noopService(): array
    {
        $service = $this->createStub(PublicLinkService::class);
        $service->method('refresh')->willReturn(true);

        return [
            PublicLinkService::class => $service,
            PublicLinkAuthorizationService::class => $this->createStub(PublicLinkAuthorizationService::class),
        ];
    }

    private function serviceStub(): array
    {
        $service = $this->createStub(PublicLinkService::class);
        $service->method('getById')->willReturn(
            PublicLinkDataGenerator::factory()->buildPublicLinkList()
        );

        return [PublicLinkService::class => $service];
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    private function runRoute(
        string $method,
        string $route,
        array $definitions = [],
        array $paramsGet = [],
        array $paramsPost = []
    ): void {
        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest(
                $method,
                'index.php',
                array_merge(['r' => $route], $paramsGet),
                $paramsPost
            ),
            $definitions
        );

        IntegrationTestCase::runApp($container);
    }
}
