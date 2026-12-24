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
    private string $editorResponse = '';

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
    #[BodyChecker('captureEditorResponse')]
    public function create(): void
    {
        $this->runRoute('get', 'notification/create');
        $this->assertPrimarySave('notification/saveCreate');
    }

    #[Test]
    #[BodyChecker('captureEditorResponse')]
    public function edit(): void
    {
        $this->runRoute('get', 'notification/edit/100', $this->serviceStub());
        $this->assertPrimarySave('notification/saveEdit/100');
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
        self::assertStringContainsString('Notifications', $output);
    }

    public function checkSearch(string $output): void
    {
        $response = $this->decode($output);

        self::assertSame('OK', $response['status']);
        self::assertNotEmpty($response['data']['html']);
    }

    public function captureEditorResponse(string $output): void
    {
        $this->editorResponse = $output;
    }

    private function assertPrimarySave(string $route): void
    {
        $response = $this->decode($this->editorResponse);
        self::assertSame('OK', $response['status']);
        $dialog = new Crawler($response['data']['html']);
        $form = $dialog->filterXPath('//form[@id="frmNotices"]');
        self::assertSame('notification/save', $form->attr('data-onsubmit'));
        self::assertSame($route, $form->attr('data-route'));
        self::assertCount(1, $form->filterXPath('.//input[@name="notification_component"]'));
        $save = $dialog->filterXPath('//button[@type="submit" and @form="frmNotices"]');
        self::assertCount(1, $save);
        self::assertSame('Save', $save->text());
        $classes = explode(' ', $save->attr('class'));
        self::assertContains('sp-btn-primary', $classes);
        self::assertNotContains('sp-color--success', $classes);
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
            'A &amp; &quot;B&quot; &amp;lt;',
            'A &lt; B ' . str_repeat('é', 30) . '&amp;...',
        ], array_slice($cells[1], 1, 3));
        self::assertSame(['&nbsp;', '42', 'Request A &amp; B'], array_slice($cells[1], 5, 3));
        self::assertSame(['&nbsp;', '&nbsp;', '&nbsp;'], array_slice($cells[1], 9, 3));
        self::assertSame(['R&amp;D', '&lt;b&gt; &amp;lt;', '&nbsp;'], array_slice($cells[1], 13));
        foreach (['Read', 'Only Admins', 'Cannot be dismissed'] as $title) {
            self::assertMatchesRegularExpression('~<i class="material-icons [^"]*"\s+title="' . $title . '"~', $html);
        }
    }

    public function checkView(string $output): void
    {
        self::assertStringContainsString('notification_component', $output);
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
            NotificationDataGenerator::factory()->buildNotification()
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
