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

namespace SP\Modules\Web\Controllers\Notification;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use SP\Domain\Core\Acl\AclActionsInterface;
use SP\Domain\Database\Dtos\QueryResult;
use SP\Domain\Notification\Ports\NotificationService;
use SP\Tests\BodyChecker;
use SP\Tests\Generators\NotificationDataGenerator;
use SP\Tests\IntegrationTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Integration tests for the notification area.
 */
#[Group('integration')]
final class NotificationTest extends IntegrationTestCase
{
    private string $gridResponse = '';

    #[Test]
    #[BodyChecker('checkIndex')]
    public function index(): void
    {
        $this->runRoute('get', 'notification/index');
    }

    #[Test]
    #[BodyChecker('checkSearch')]
    public function search(): void
    {
        $this->runRoute('get', 'notification/search');
    }

    #[Test]
    #[BodyChecker('captureGridResponse')]
    public function indexRendersNotificationText(): void
    {
        $this->runRoute('get', 'notification/index', $this->gridService());
        $this->checkGridText($this->gridResponse);
    }

    #[Test]
    #[BodyChecker('captureGridResponse')]
    public function searchRendersNotificationText(): void
    {
        $this->runRoute('get', 'notification/search', $this->gridService());
        $response = $this->decode($this->gridResponse);
        self::assertSame('OK', $response['status']);
        $this->checkGridText($response['data']['html']);
    }

    #[Test]
    #[BodyChecker('captureGridResponse')]
    public function recipientCanDismissOnlyNonStickyRows(): void
    {
        $this->runRoute('get', 'notification/index', $this->gridService());
        self::assertStringNotContainsString('data-onclick="notification/delete"', $this->gridResponse);
        self::assertStringContainsString('Dismiss selected for me', $this->gridResponse);
        self::assertStringContainsString('Dismiss this notification only for you?', $this->gridResponse);
        preg_match_all('~<tr data-item-id="(\d+)">(.*?)</tr>~s', $this->gridResponse, $matches);
        $rows = array_combine($matches[1], $matches[2]);
        self::assertStringContainsString('aria-label="Dismiss for me"', $rows[100]);
        self::assertStringNotContainsString('notification/dismiss', $rows[101]);
        self::assertStringContainsString('Cannot be dismissed', $rows[101]);
        self::assertStringNotContainsString('Global', $rows[101]);
        self::assertStringContainsString('Notifications that cannot be dismissed will stay in your list.', $this->gridResponse);
    }

    #[Test]
    #[BodyChecker('captureGridResponse')]
    public function searchRecoversWhenTheLastPageDisappears(): void
    {
        $service = $this->createStub(NotificationService::class);
        $service->method('search')->willReturnCallback(static function ($criteria) {
            self::assertSame('Review', $criteria->getSeachString());
            $rows = $criteria->getLimitStart() === 2
                ? [NotificationDataGenerator::buildNotice(id: 101, date: 1700000000)]
                : [];
            return QueryResult::withTotalNumRows($rows, 3);
        });
        $this->runRoute('get', 'notification/search', [NotificationService::class => $service], [
            'search' => 'Review', 'start' => 4, 'count' => 2,
        ]);
        $response = $this->decode($this->gridResponse);
        self::assertSame('OK', $response['status'], $response['description']);
        $data = $response['data'];
        self::assertStringContainsString('data-item-id="101"', $data['html']);
        self::assertSame(2, $data['start']);
        self::assertStringContainsString('Results: 3–3 / 3', $data['html']);
    }

    #[Test]
    #[BodyChecker('checkCreate')]
    public function create(): void
    {
        $this->runRoute('get', 'notification/create');
    }

    #[Test]
    #[BodyChecker('checkEdit')]
    public function edit(): void
    {
        $this->runRoute('get', 'notification/edit/100', $this->serviceStub());
    }

    #[Test]
    #[BodyChecker('checkView')]
    public function view(): void
    {
        $this->runRoute('get', 'notification/view/100', $this->serviceStub());
    }

    #[Test]
    #[BodyChecker('checkCreated')]
    public function saveCreate(): void
    {
        $this->runRoute(
            'post',
            'notification/saveCreate',
            [],
            [],
            [
                'notification_type' => 'notice',
                'notification_component' => 'test',
                'notification_description' => 'A notification',
                'notification_user' => 1,
            ]
        );
    }

    #[Test]
    #[BodyChecker('checkUpdated')]
    public function saveEdit(): void
    {
        $this->runRoute(
            'post',
            'notification/saveEdit/100',
            $this->noopService(),
            [],
            [
                'notification_type' => 'notice',
                'notification_component' => 'test',
                'notification_description' => 'A notification',
                'notification_user' => 1,
            ]
        );
    }

    #[Test]
    #[BodyChecker('checkChecked')]
    public function check(): void
    {
        $this->runRoute('get', 'notification/check/100', $this->noopService());
    }

    #[Test]
    #[BodyChecker('checkRemovalDenied')]
    public function deleteSingleRequiresAdminEvenWithAclGrant(): void
    {
        $this->runRoute('post', 'notification/delete/100', $this->noopService());
    }

    #[Test]
    #[BodyChecker('checkRemovalDenied')]
    public function deleteMultipleRequiresAdminEvenWithAclGrant(): void
    {
        $this->runRoute('post', 'notification/delete', $this->noopService(), [], ['items' => [100, 200]]);
    }

    public function checkIndex(string $output): void
    {
        $page = new Crawler($output);
        self::assertSame('Notifications', $page->filterXPath('//h5[@class="datagrid-header-title"]')->text());
        self::assertCount(1, $page->filterXPath('//div[@id="data-table-tblNotifications"]//tbody[@id="data-rows-tblNotifications"]'));
        self::assertCount(1, $page->filterXPath(
            '//form[@data-target="#data-table-tblNotifications" and @data-onsubmit="notification/search"'
            . ' and @data-action-route="' . AclActionsInterface::NOTIFICATION_SEARCH . '"]//input[@name="search"]'
        ));
    }

    public function checkSearch(string $output): void
    {
        $response = $this->decode($output);

        self::assertSame('OK', $response['status']);
        self::assertNotEmpty($response['data']['html']);
    }

    public function checkCreate(string $output): void
    {
        $dialog = new Crawler($this->decode($output)['data']['html']);
        self::assertCount(1, $dialog->filterXPath(
            '//form[@id="frmNotices" and @data-onsubmit="notification/save" and @data-route="notification/saveCreate"]'
            . '//input[@id="notification_component" and not(@disabled)]'
        ));
    }

    public function captureGridResponse(string $output): void
    {
        $this->gridResponse = $output;
    }

    private function checkGridText(string $html): void
    {
        preg_match_all('~<td class="cell-data">(.*?)</td>~s', $html, $cells);
        self::assertSame([
            '&lt;b&gt;Notice&lt;/b&gt;',
            'A &amp; "B" &amp;lt;',
            'A &lt; B ' . str_repeat('é', 30) . '&amp;...',
        ], array_slice($cells[1], 1, 3));
        self::assertSame(['&nbsp;', '42', 'Request A &amp; B'], array_slice($cells[1], 5, 3));
        self::assertSame(['&nbsp;', '&nbsp;', '&nbsp;'], array_slice($cells[1], 9, 3));
        self::assertSame(['R&amp;D', '&lt;b&gt; &amp;lt;', '&nbsp;'], array_slice($cells[1], 13));
        foreach (['Read', 'Only Admins', 'Cannot be dismissed'] as $title) {
            self::assertMatchesRegularExpression('~<i class="material-icons [^"]*"\s+title="' . $title . '"~', $html);
        }
    }

    public function checkEdit(string $output): void
    {
        $dialog = new Crawler($this->decode($output)['data']['html']);
        $form = $dialog->filterXPath('//form[@id="frmNotices" and @data-onsubmit="notification/save"]');
        self::assertSame('notification/saveEdit/100', $form->attr('data-route'));
        $description = $form->filterXPath('//textarea[@name="notification_description"]');
        self::assertSame('A</textarea><b>notice</b> & B', $description->text());
        self::assertCount(0, $form->filterXPath('//b'));
    }

    public function checkView(string $output): void
    {
        $dialog = new Crawler($this->decode($output)['data']['html']);
        $form = $dialog->filterXPath('//form[@id="frmNotices" and @data-onsubmit="notification/save"]');
        $description = $form->filterXPath('//div[@class="notification-description sp-readonly-value"]');
        self::assertSame('A</textarea><b>notice</b> & B', $description->text());
        self::assertCount(0, $dialog->filterXPath('//button[@form="frmNotices"] | //select[@name="notification_user"]'));
        self::assertCount(0, $form->filterXPath('//b'));
    }

    public function checkCreated(string $output): void
    {
        self::assertSame('Notification created', $this->decode($output)['description']);
    }

    public function checkUpdated(string $output): void
    {
        self::assertSame('Notification updated', $this->decode($output)['description']);
    }

    public function checkChecked(string $output): void
    {
        self::assertSame('Notification read', $this->decode($output)['description']);
    }

    public function checkRemovalDenied(string $output): void
    {
        self::assertSame('ERROR', $this->decode($output)['status']);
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
        $service = $this->createStub(NotificationService::class);
        $service->method('remove')->willReturn(true);

        return [NotificationService::class => $service];
    }

    private function gridService(): array
    {
        $notification = NotificationDataGenerator::buildNotice(
            id: 100,
            date: 1700000000,
            type: '<b>Notice</b>',
            component: 'A & "B" &lt;',
            description: 'A < B ' . str_repeat('é', 30) . '&more',
        );
        $event = NotificationDataGenerator::buildNotice(
            id: 101,
            date: 1700000001,
            type: '0',
            component: '42',
            description: '<div class="event-message"><div class="event-description">Request A & B</div></div>',
            checked: true,
            sticky: true,
            onlyAdmin: true,
        );
        $empty = NotificationDataGenerator::buildNotice(id: 102, date: 1700000002);
        $web = NotificationDataGenerator::buildNotice(
            id: 103,
            date: 1700000003,
            type: 'R&amp;D',
            component: '&lt;b&gt; &amp;lt;',
        );
        $service = $this->createStub(NotificationService::class);
        $service->method('search')->willReturn(QueryResult::withTotalNumRows([$notification, $event, $empty, $web], 4));

        return [NotificationService::class => $service];
    }

    private function serviceStub(): array
    {
        $service = $this->createStub(NotificationService::class);
        $service->method('getById')->willReturn(
            NotificationDataGenerator::factory()->buildNotification()->mutate([
                'description' => 'A</textarea><b>notice</b> & B',
            ])
        );

        return [NotificationService::class => $service];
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
