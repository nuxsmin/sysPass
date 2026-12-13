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

namespace SP\Tests\Modules\Web\Controllers\ItemPreset;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\MockObject\Exception;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use SP\Domain\Config\Ports\ConfigFileService;
use SP\Domain\Core\Acl\AclActionsInterface;
use SP\Domain\Core\Acl\AclInterface;
use SP\Domain\Core\Context\Context;
use SP\Domain\Core\Exceptions\ConstraintException;
use SP\Domain\Core\Exceptions\QueryException;
use SP\Domain\Core\Exceptions\ValidationException;
use SP\Domain\Http\Ports\RequestService;
use SP\Domain\ItemPreset\Models\AccountPermission;
use SP\Domain\ItemPreset\Models\AccountPrivate;
use SP\Domain\ItemPreset\Models\Password;
use SP\Domain\ItemPreset\Models\SessionTimeout;
use SP\Domain\ItemPreset\Ports\ItemPresetInterface;
use SP\Modules\Web\Forms\ItemsPresetForm;
use SP\Tests\DatabaseIntegrationTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * DB-backed HTTP integration tests for item presets.
 */
#[Group('integration')]
final class ItemPresetDbIntegrationTest extends DatabaseIntegrationTestCase
{
    private const DENIED_MESSAGE = 'You don\'t have permission to do this operation';

    private int $passwordPresetId;
    private int $permissionPresetId;

    /**
     * @throws ConstraintException
     * @throws Exception
     * @throws QueryException
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->passwordPresetId = $this->seedItemPreset(
            ItemPresetInterface::ITEM_TYPE_ACCOUNT_PASSWORD,
            2,
            null,
            null,
            7,
            new Password(12, true, true, true, true, true, false, 30, 4, '^[a-z]+$')
        );

        $this->permissionPresetId = $this->seedItemPreset(
            ItemPresetInterface::ITEM_TYPE_ACCOUNT_PERMISSION,
            3,
            null,
            null,
            7,
            new AccountPermission([2], [3], [1], [2])
        );
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    public function passwordCreateFormRendersDefaults(): void
    {
        $result = $this->dispatch('get', 'itemPreset/create/'.ItemPresetInterface::ITEM_TYPE_ACCOUNT_PASSWORD);

        $json = $this->assertJsonOk($result);
        $html = $json['data']['html'] ?? '';

        self::assertStringContainsString('frmItemPreset', $html);
        self::assertStringContainsString('name="length"', $html);
        self::assertStringContainsString('name="use_numbers_enabled"', $html);
        self::assertStringContainsString('itemPreset/saveCreate', $html);
        self::assertMatchesRegularExpression('/<input id="priority"[^>]+min="0"\s+max="255"/', $html);
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    public function permissionCreateFormRendersPermissionSelectors(): void
    {
        $result = $this->dispatch('get', 'itemPreset/create/'.ItemPresetInterface::ITEM_TYPE_ACCOUNT_PERMISSION);

        $json = $this->assertJsonOk($result);
        $html = $json['data']['html'] ?? '';

        self::assertStringContainsString('frmItemPreset', $html);
        self::assertStringContainsString('name="users_view[]"', $html);
        self::assertStringContainsString('name="user_groups_edit[]"', $html);
        self::assertStringContainsString('itemPreset/saveCreate', $html);
        self::assertMatchesRegularExpression('/<input id="priority"[^>]+min="0"\s+max="255"/', $html);
        self::assertStringContainsString('role="tablist"', $html);
        self::assertStringContainsString('aria-label="Close"', $html);
    }

    #[Test]
    #[TestWith(['-1'])]
    #[TestWith(['604801'])]
    #[TestWith(['1.5'])]
    #[TestWith(['6e3'])]
    #[TestWith([''])]
    #[TestWith(['999999999999999999999999'])]
    #[TestWith(["5\0"])]
    #[TestWith([['5']])]
    #[TestWith([[['5']]])]
    public function invalidTimeoutPresetValueDoesNotCreateOrChangeAPreset(string|array $timeout): void
    {
        $type = ItemPresetInterface::ITEM_TYPE_SESSION_TIMEOUT;
        $id = $this->seedItemPreset($type, 2, null, null, 7, new SessionTimeout('192.0.2.10', 604802));
        $rowCount = $this->getRowCount('ItemPreset');
        $before = $this->getItemPresetModel($id)->toArray();
        $fields = ['type' => $type, 'priority' => '8', 'timeout' => $timeout, 'ip_address' => '192.0.2.11'];

        foreach ([
            ['itemPreset/saveCreate', '1'],
            ['itemPreset/saveEdit/'.$id, '2'],
        ] as [$route, $userId]) {
            $response = $this->dispatch('post', $route, [], $fields + ['user_id' => $userId]);
            self::assertSame(200, $response['code']);
            $this->assertJsonDenied($response, 'Timeout must be a whole number between 0 and 604800');
            self::assertSame($rowCount, $this->getRowCount('ItemPreset'));
            self::assertSame($before, $this->getItemPresetModel($id)->toArray());
        }
    }

    #[Test]
    #[TestWith([null, 0])]
    #[TestWith(['0', 0])]
    #[TestWith(['0005', 5])]
    #[TestWith(['604800', 604800])]
    public function timeoutPresetCreateAndEditPersistBoundsAndOmittedDefault(?string $timeout, int $expected): void
    {
        $type = ItemPresetInterface::ITEM_TYPE_SESSION_TIMEOUT;
        $id = $this->seedItemPreset($type, 2, null, null, 7, new SessionTimeout('192.0.2.10', 604801));
        $fields = ['type' => $type, 'priority' => '7', 'ip_address' => '192.0.2.10'];
        if ($timeout !== null) {
            $fields['timeout'] = $timeout;
        }

        $this->assertJsonOk($this->dispatch('post', 'itemPreset/saveCreate', [], $fields + ['user_id' => '1']));
        $createdId = (int)$this->fetchValue("SELECT id FROM ItemPreset WHERE type = 'session.timeout' AND userId = 1");
        self::assertSame($expected, $this->getItemPresetModel($createdId)->hydrate(SessionTimeout::class)->getTimeout());

        $this->assertJsonOk($this->dispatch('post', 'itemPreset/saveEdit/'.$id, [], $fields + ['user_id' => '2']));
        self::assertSame($expected, $this->getItemPresetModel($id)->hydrate(SessionTimeout::class)->getTimeout());
    }

    #[Test]
    public function timeoutPresetGetSavesUseQueryValuesAndDefaultOnlyWhenOmitted(): void
    {
        $type = ItemPresetInterface::ITEM_TYPE_SESSION_TIMEOUT;
        $id = $this->seedItemPreset($type, 2, null, null, 7, new SessionTimeout('192.0.2.10', 604801));
        $fields = ['type' => $type, 'priority' => '8', 'ip_address' => '192.0.2.11'];

        $created = $this->dispatch('get', 'itemPreset/saveCreate', $fields + ['user_id' => '1', 'timeout' => '73']);
        $this->assertJsonOk($created, 'Value created');
        $createdId = (int)$this->fetchValue("SELECT id FROM ItemPreset WHERE type = 'session.timeout' AND userId = 1");
        self::assertSame(73, $this->getItemPresetModel($createdId)->hydrate(SessionTimeout::class)->getTimeout());

        $edit = 'itemPreset/saveEdit/'.$id;
        $fields['user_id'] = '2';
        $this->assertJsonOk($this->dispatch('get', $edit, $fields + ['timeout' => '604801']), 'Value updated');
        $stored = $this->getItemPresetModel($id);
        self::assertSame(604801, $stored->hydrate(SessionTimeout::class)->getTimeout());
        self::assertSame(8, $stored->getPriority());

        foreach (['1.5', '604802'] as $invalidTimeout) {
            $response = $this->dispatch('get', $edit, array_replace($fields, [
                'timeout' => $invalidTimeout,
                'priority' => '9',
            ]));
            self::assertSame(200, $response['code']);
            $this->assertJsonDenied($response, 'Timeout must be a whole number between 0 and 604800');
            self::assertSame($stored->toArray(), $this->getItemPresetModel($id)->toArray());
        }

        $this->assertJsonOk($this->dispatch('get', $edit, $fields), 'Value updated');
        self::assertSame(0, $this->getItemPresetModel($id)->hydrate(SessionTimeout::class)->getTimeout());
    }

    #[Test]
    public function malformedTimeoutThrowsTheFormValidationException(): void
    {
        $request = self::buildRequest('post', 'index.php', [], [
            'type' => ItemPresetInterface::ITEM_TYPE_SESSION_TIMEOUT,
            'user_id' => '2',
            'ip_address' => '192.0.2.10',
            'timeout' => '1.5',
        ]);
        $container = $this->buildContainer($request);
        $form = new ItemsPresetForm(
            $container->get(ConfigFileService::class),
            $container->get(Context::class),
            $container->get(RequestService::class)
        );

        $this->expectException(ValidationException::class);
        $this->expectExceptionCode(71701);
        $this->expectExceptionMessage('Timeout must be a whole number between 0 and 604800');
        $form->validateFor(AclActionsInterface::ITEMPRESET_CREATE);
    }

    #[Test]
    #[TestWith([604801])]
    #[TestWith([-1])]
    public function timeoutPresetEditCanKeepItsOwnLegacyValue(int $timeout): void
    {
        $type = ItemPresetInterface::ITEM_TYPE_SESSION_TIMEOUT;
        $id = $this->seedItemPreset($type, 2, null, null, 7, new SessionTimeout('192.0.2.10', $timeout));
        $fields = ['type' => $type, 'user_id' => '2', 'priority' => '8', 'ip_address' => '192.0.2.11',
            'timeout' => (string)$timeout];

        $edit = $this->assertJsonOk($this->dispatch('get', 'itemPreset/edit/'.$id));
        $input = (new Crawler($edit['data']['html']))->filterXPath('//input[@id="timeout"]');
        self::assertSame((string)$timeout, $input->attr('value'));
        self::assertSame((string)min(0, $timeout), $input->attr('min'));
        self::assertSame((string)max(604800, $timeout), $input->attr('max'));

        $this->assertJsonOk($this->dispatch('post', 'itemPreset/saveEdit/'.$id, [], $fields));
        $model = $this->getItemPresetModel($id);
        $stored = $model->hydrate(SessionTimeout::class);
        self::assertSame($timeout, $stored->getTimeout());
        self::assertSame('192.0.2.11', $stored->getAddress());
        self::assertSame(8, $model->getPriority());
        $this->assertJsonOk($this->dispatch('post', 'itemPreset/saveEdit/'.$id, [], $fields));

        $this->assertJsonOk($this->dispatch('post', 'itemPreset/saveEdit/'.$id, [], array_replace($fields, ['timeout' => '60'])));
        $this->assertJsonDenied(
            $this->dispatch('post', 'itemPreset/saveEdit/'.$id, [], $fields),
            'Timeout must be a whole number between 0 and 604800'
        );
        self::assertSame(60, $this->getItemPresetModel($id)->hydrate(SessionTimeout::class)->getTimeout());
    }

    #[Test]
    #[TestWith([null, 0])]
    #[TestWith(['', 0])]
    #[TestWith(['0', 0])]
    #[TestWith(['255', 255])]
    #[TestWith(['-1', null])]
    #[TestWith(['256', null])]
    #[TestWith(['2.5', null])]
    #[TestWith(['a25', null])]
    #[TestWith([['25'], null])]
    public function privatePriorityValidatesBeforeCreateAndEdit(string|array|null $input, ?int $expected): void
    {
        $type = ItemPresetInterface::ITEM_TYPE_ACCOUNT_PRIVATE;
        $id = $this->seedItemPreset($type, 2, null, null, 7, new AccountPrivate(false, true));
        $form = ['type' => $type, 'private_user_enabled' => '1'];
        if ($input !== null) {
            $form['priority'] = $input;
        }

        $count = $this->getRowCount('ItemPreset');
        $create = $this->dispatch('post', 'itemPreset/saveCreate', [], $form + ['user_id' => '1']);
        $edit = $this->dispatch('post', 'itemPreset/saveEdit/'.$id, [], $form + ['user_id' => '2']);
        $stored = $this->getItemPresetModel($id);
        $privacy = $stored->hydrate(AccountPrivate::class);

        if ($expected === null) {
            $message = 'Priority must be a whole number between 0 and 255';
            $this->assertJsonDenied($create, $message);
            $this->assertJsonDenied($edit, $message);
            self::assertSame($count, $this->getRowCount('ItemPreset'));
            self::assertSame(7, $stored->getPriority());
            self::assertFalse($privacy->isPrivateUser());
            self::assertTrue($privacy->isPrivateGroup());

            return;
        }

        $this->assertJsonOk($create, 'Value created');
        $this->assertJsonOk($edit, 'Value updated');
        $createdId = (int)$this->fetchValue("SELECT id FROM ItemPreset WHERE type = 'account.private' AND userId = 1");
        self::assertGreaterThan(0, $createdId);
        self::assertSame($expected, $this->getItemPresetModel($createdId)->getPriority());
        self::assertSame($expected, $stored->getPriority());
        self::assertTrue($privacy->isPrivateUser());
        self::assertFalse($privacy->isPrivateGroup());
    }

    #[Test]
    public function privatePresetRendersAccessibleEditAndDisplayControls(): void
    {
        $type = ItemPresetInterface::ITEM_TYPE_ACCOUNT_PRIVATE;
        $id = $this->seedItemPreset($type, 1, null, null, 255, new AccountPrivate(true, true), 1);
        $edit = $this->assertJsonOk($this->dispatch('get', 'itemPreset/edit/'.$id))['data']['html'];
        $view = $this->assertJsonOk($this->dispatch('get', 'itemPreset/view/'.$id))['data']['html'];

        self::assertStringContainsString('Edit Private Account Preset', $edit);
        self::assertStringContainsString('role="tablist"', $edit);
        self::assertStringContainsString('aria-label="Close"', $edit);
        self::assertMatchesRegularExpression('/<input id="priority"[^>]+max="255"/', $edit);
        self::assertStringContainsString('With Forced on, sysPass replaces both privacy settings', $edit);
        self::assertStringContainsString('The account is visible only to its owner.', $edit);
        self::assertStringContainsString('When both privacy settings are enabled, both conditions apply.', $edit);
        self::assertStringContainsString('View Private Account Preset', $view);
        self::assertMatchesRegularExpression('/<div[^>]+id="presets-panel"[^>]+tabindex="0"/', $view);
        self::assertStringNotContainsString('data-onsubmit="appMgmt/save"', $view);
        self::assertStringNotContainsString('form="frmItemPreset"', $view);

        foreach (['priority', 'fixed_enabled', 'private_user_enabled', 'private_group_enabled'] as $name) {
            self::assertMatchesRegularExpression('/<input[^>]+name="'.$name.'"[^>]+disabled/', $view);
        }
    }

    #[Test]
    public function timeoutPresetCreateAndEditExposeLabelledControlsAndPreserveInputBounds(): void
    {
        $type = ItemPresetInterface::ITEM_TYPE_SESSION_TIMEOUT;
        $id = $this->seedItemPreset($type, 2, null, null, 7, new SessionTimeout('192.0.2.10', 73));

        foreach ([
            ['itemPreset/create/'.$type, 'itemPreset/saveCreate', '3600'],
            ['itemPreset/edit/'.$id, 'itemPreset/saveEdit/'.$id, '73'],
        ] as [$route, $saveRoute, $timeoutValue]) {
            $html = $this->assertJsonOk($this->dispatch('get', $route))['data']['html'];
            $dialog = (new Crawler($html))->filterXPath('//div[@id="box-popup" and @aria-labelledby="item-preset-title"]');
            self::assertCount(1, $dialog);
            self::assertCount(2, $dialog->filterXPath('.//*[@role="tablist"]//*[@role="tab"]'));
            self::assertCount(1, $dialog->filterXPath('.//button[@aria-label="Close"]'));
            self::assertSame($saveRoute, $dialog->filterXPath('.//form[@id="frmItemPreset"]')->attr('data-action-route'));

            $addressLabel = $dialog->filterXPath('.//label[@for="ip_address"]');
            $timeoutLabel = $dialog->filterXPath('.//label[@for="timeout"]');
            self::assertCount(1, $addressLabel);
            self::assertCount(1, $timeoutLabel);
            self::assertSame('IP Address', $addressLabel->text());
            self::assertSame('Timeout (Seconds)', $timeoutLabel->text());
            self::assertCount(1, $dialog->filterXPath(
                './/input[@id="ip_address" and @name="ip_address" and @type="text" and @required]'
            ));
            $timeout = $dialog->filterXPath(
                './/input[@id="timeout" and @name="timeout" and @type="number" and @required and @min="0" and @max="604800"]'
            );
            self::assertSame($timeoutValue, $timeout->attr('value'));
            self::assertCount(1, $dialog->filterXPath('.//input[@name="priority" and @min="0" and @max="128"]'));
        }
    }

    #[Test]
    public function timeoutPresetViewIsReadOnlyAndDisplaysAnExistingValueOutsideTheBrowserRange(): void
    {
        $type = ItemPresetInterface::ITEM_TYPE_SESSION_TIMEOUT;
        $id = $this->seedItemPreset($type, 2, null, null, 7, new SessionTimeout('192.0.2.10', 604801), 1);
        $viewOnly = [AclInterface::class => $this->denyAclFor(AclActionsInterface::ITEMPRESET_EDIT)];
        $html = $this->assertJsonOk($this->dispatch('get', 'itemPreset/view/'.$id, [], [], $viewOnly))['data']['html'];
        $dialog = (new Crawler($html))->filterXPath('//div[@id="box-popup" and @aria-labelledby="item-preset-title"]');
        self::assertCount(1, $dialog->filterXPath('.//button[@aria-label="Close"]'));
        self::assertCount(2, $dialog->filterXPath('.//*[@role="tablist"]//*[@role="tab"]'));
        self::assertCount(0, $dialog->filterXPath('.//*[@data-onsubmit] | .//button[@form="frmItemPreset"]'));
        self::assertCount(0, $dialog->filterXPath('.//input[not(@type="hidden" or @readonly or @disabled)]'));
        self::assertCount(0, $dialog->filterXPath('.//select[not(@disabled)]'));
        $valuesPanel = $dialog->filterXPath('.//*[@id="presets-panel"]');
        $timeout = $valuesPanel->filterXPath('.//input[@id="timeout"]');
        if ($timeout->count() === 0) {
            self::assertMatchesRegularExpression('/\b604801\b/', $valuesPanel->text());
        } else {
            self::assertSame('604801', $timeout->attr('value'));
        }

        $this->assertJsonDenied(
            $this->dispatch('get', 'itemPreset/view/'.$id, [], [], [
                AclInterface::class => $this->denyAclFor(AclActionsInterface::ITEMPRESET_VIEW),
            ]),
            self::DENIED_MESSAGE
        );
        $this->assertJsonDenied($this->dispatch('get', 'itemPreset/edit/'.$id, [], [], $viewOnly), self::DENIED_MESSAGE);
        $this->assertJsonDenied($this->dispatch('post', 'itemPreset/saveEdit/'.$id, [], [
            'type' => $type,
            'user_id' => '2',
            'priority' => '7',
            'ip_address' => '192.0.2.11',
            'timeout' => '79',
        ], $viewOnly), self::DENIED_MESSAGE);
        self::assertSame(604801, $this->getItemPresetModel($id)->hydrate(SessionTimeout::class)->getTimeout());
    }

    #[Test]
    public function timeoutPresetEditRejectsInvalidAddressThenPersistsTheCorrectedDraft(): void
    {
        $type = ItemPresetInterface::ITEM_TYPE_SESSION_TIMEOUT;
        $id = $this->seedItemPreset($type, 2, null, null, 7, new SessionTimeout('192.0.2.10', 73), 1);
        $draft = ['type' => $type, 'user_id' => '2', 'priority' => '7', 'timeout' => '79', 'fixed_enabled' => '1'];

        $this->assertJsonDenied(
            $this->dispatch('post', 'itemPreset/saveEdit/'.$id, [], $draft + ['ip_address' => 'invalid']),
            'Invalid IP'
        );
        $stored = $this->getItemPresetModel($id)->hydrate(SessionTimeout::class);
        self::assertSame('192.0.2.10', $stored->getAddress());
        self::assertSame(73, $stored->getTimeout());

        $this->assertJsonOk(
            $this->dispatch('post', 'itemPreset/saveEdit/'.$id, [], $draft + ['ip_address' => '192.0.2.11']),
            'Value updated'
        );
        $model = $this->getItemPresetModel($id);
        $stored = $model->hydrate(SessionTimeout::class);
        self::assertSame('192.0.2.11', $stored->getAddress());
        self::assertSame(79, $stored->getTimeout());
        self::assertSame(1, $model->getFixed());
        self::assertSame(7, $model->getPriority());
        self::assertSame(2, $model->getUserId());
    }

    #[Test]
    public function timeoutPresetCidrCreateAndEditPersistTheDottedMask(): void
    {
        $type = ItemPresetInterface::ITEM_TYPE_SESSION_TIMEOUT;
        $fields = ['type' => $type, 'user_id' => '2', 'priority' => '7', 'timeout' => '73'];

        $this->assertJsonOk(
            $this->dispatch('post', 'itemPreset/saveCreate', [], $fields + ['ip_address' => '192.0.2.10/24']),
            'Value created'
        );
        $id = (int)$this->fetchValue("SELECT id FROM ItemPreset WHERE type = 'session.timeout' AND userId = 2");
        self::assertGreaterThan(0, $id);
        $created = $this->getItemPresetModel($id)->hydrate(SessionTimeout::class);
        self::assertSame('192.0.2.10', $created->getAddress());
        self::assertSame('255.255.255.0', $created->getMask());
        self::assertSame(73, $created->getTimeout());

        $this->assertJsonOk(
            $this->dispatch('post', 'itemPreset/saveEdit/'.$id, [], $fields + ['ip_address' => '192.0.2.11/0']),
            'Value updated'
        );
        $edited = $this->getItemPresetModel($id)->hydrate(SessionTimeout::class);
        self::assertSame('192.0.2.11', $edited->getAddress());
        self::assertSame('0.0.0.0', $edited->getMask());
        self::assertSame(73, $edited->getTimeout());

        $view = $this->assertJsonOk($this->dispatch('get', 'itemPreset/view/'.$id))['data']['html'];
        $address = (new Crawler($view))->filterXPath('//input[@id="ip_address"]');
        self::assertSame('192.0.2.11/0.0.0.0', $address->attr('value'));
    }

    #[Test]
    #[TestWith(['192.0.2.10/33'])]
    #[TestWith(['192.0.2.10/2.5'])]
    #[TestWith(['192.0.2.256/24'])]
    public function invalidTimeoutPresetCidrDoesNotCreateOrChangeAPreset(string $address): void
    {
        $type = ItemPresetInterface::ITEM_TYPE_SESSION_TIMEOUT;
        $id = $this->seedItemPreset($type, 2, null, null, 7, new SessionTimeout('192.0.2.10/255.255.255.0', 73));
        $rowCount = $this->getRowCount('ItemPreset');
        $fields = ['type' => $type, 'priority' => '7', 'timeout' => '79', 'ip_address' => $address];

        foreach ([
            ['itemPreset/saveCreate', '1'],
            ['itemPreset/saveEdit/'.$id, '2'],
        ] as [$route, $userId]) {
            $response = $this->dispatch('post', $route, [], $fields + ['user_id' => $userId]);
            self::assertSame(200, $response['code']);
            $this->assertJsonDenied($response, 'Invalid IP');
            self::assertSame($rowCount, $this->getRowCount('ItemPreset'));
            $stored = $this->getItemPresetModel($id)->hydrate(SessionTimeout::class);
            self::assertSame('192.0.2.10', $stored->getAddress());
            self::assertSame('255.255.255.0', $stored->getMask());
            self::assertSame(73, $stored->getTimeout());
        }
    }

    #[Test]
    #[TestWith([null, 0])]
    #[TestWith(['', 0])]
    #[TestWith(['0', 0])]
    #[TestWith(['255', 255])]
    #[TestWith(['-1', null])]
    #[TestWith(['256', null])]
    #[TestWith(['2.5', null])]
    #[TestWith(['a25', null])]
    #[TestWith([['25'], null])]
    public function permissionPriorityValidatesBeforeCreateAndEdit(string|array|null $input, ?int $expected): void
    {
        $form = ['type' => ItemPresetInterface::ITEM_TYPE_ACCOUNT_PERMISSION, 'users_view' => ['4']];
        if ($input !== null) {
            $form['priority'] = $input;
        }
        $count = $this->getRowCount('ItemPreset');
        $create = $this->dispatch('post', 'itemPreset/saveCreate', [], $form + ['user_id' => '1']);
        $edit = $this->dispatch('post', 'itemPreset/saveEdit/'.$this->permissionPresetId, [], $form + ['user_id' => '3']);
        $stored = $this->getItemPresetModel($this->permissionPresetId);
        if ($expected === null) {
            $message = 'Priority must be a whole number between 0 and 255';
            $this->assertJsonDenied($create, $message);
            $this->assertJsonDenied($edit, $message);
            self::assertSame($count, $this->getRowCount('ItemPreset'));
            self::assertSame(7, $stored->getPriority());
            self::assertSame([2], $stored->hydrate(AccountPermission::class)->getUsersView());
            return;
        }
        $this->assertJsonOk($create, 'Value created');
        $this->assertJsonOk($edit, 'Value updated');
        $createdId = (int)$this->fetchValue("SELECT id FROM ItemPreset WHERE type = 'account.permission' AND userId = 1");
        self::assertGreaterThan(0, $createdId);
        self::assertSame($expected, $this->getItemPresetModel($createdId)->getPriority());
        self::assertSame($expected, $stored->getPriority());
        self::assertSame([4], $stored->hydrate(AccountPermission::class)->getUsersView());
    }

    #[Test]
    #[TestWith(['0', 0])]
    #[TestWith(['255', 255])]
    #[TestWith([null, 0])]
    #[TestWith(['', 0])]
    public function passwordPriorityBoundariesPersistOnCreateAndEdit(?string $input, int $priority): void
    {
        $form = ['type' => ItemPresetInterface::ITEM_TYPE_ACCOUNT_PASSWORD, 'length' => '16'];
        if ($input !== null) {
            $form['priority'] = $input;
        }
        $create = $this->dispatch(
            'post',
            'itemPreset/saveCreate',
            [],
            $form + ['user_id' => '1']
        );
        $this->assertJsonOk($create, 'Value created');
        $createdId = (int)$this->fetchValue("SELECT id FROM ItemPreset WHERE type = 'account.password' AND userId = 1");
        self::assertSame($priority, $this->getItemPresetModel($createdId)->getPriority());

        $edit = $this->dispatch(
            'post',
            'itemPreset/saveEdit/'.$this->passwordPresetId,
            [],
            $form + ['user_id' => '2']
        );
        $this->assertJsonOk($edit, 'Value updated');
        self::assertSame($priority, $this->getItemPresetModel($this->passwordPresetId)->getPriority());
        $read = $this->dispatch('get', 'itemPreset/edit/'.$this->passwordPresetId);
        self::assertMatchesRegularExpression(
            '/<input id="priority"[^>]+min="0"\s+max="255"[^>]+value="'.$priority.'"/',
            $this->assertJsonOk($read)['data']['html']
        );
    }

    #[Test]
    #[TestWith(['-1'])]
    #[TestWith(['256'])]
    #[TestWith(['2.5'])]
    #[TestWith(['a25'])]
    #[TestWith([['25']])]
    #[TestWith([[['25']]])]
    public function invalidPasswordPriorityIsRejectedBeforePersistence(string|array $priority): void
    {
        $message = 'Priority must be a whole number between 0 and 255';
        $before = $this->getRowCount('ItemPreset');
        $form = ['type' => ItemPresetInterface::ITEM_TYPE_ACCOUNT_PASSWORD, 'length' => '16', 'priority' => $priority];

        $create = $this->dispatch('post', 'itemPreset/saveCreate', [], $form + ['user_id' => '1']);
        $this->assertJsonDenied($create, $message);
        self::assertSame($before, $this->getRowCount('ItemPreset'));

        $edit = $this->dispatch('post', 'itemPreset/saveEdit/'.$this->passwordPresetId, [], $form + ['user_id' => '2']);
        $this->assertJsonDenied($edit, $message);
        $stored = $this->getItemPresetModel($this->passwordPresetId);
        self::assertSame(7, $stored->getPriority());
        self::assertSame(12, $stored->hydrate(Password::class)->getLength());
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     * @throws QueryException
     */
    #[Test]
    public function passwordCreatePersistsDataAndHash(): void
    {
        $result = $this->dispatch(
            'post',
            'itemPreset/saveCreate',
            [],
            [
                'type' => ItemPresetInterface::ITEM_TYPE_ACCOUNT_PASSWORD,
                'user_id' => '1',
                'priority' => '5',
                'length' => '16',
                'use_numbers_enabled' => '1',
                'use_letters_enabled' => '1',
                'use_symbols_enabled' => '1',
                'expire_time' => '10',
            ]
        );

        $this->assertJsonOk($result, 'Value created');

        $hash = sha1('account.password'.'1'.'0'.'0'.'5');

        self::assertSame(
            $hash,
            $this->fetchValue(
                'SELECT hash FROM ItemPreset WHERE type = \'account.password\' AND userId = 1 AND priority = 5'
            )
        );

        $id = (int)$this->fetchValue(
            'SELECT id FROM ItemPreset WHERE type = \'account.password\' AND userId = 1 AND priority = 5'
        );

        $password = $this->getItemPresetModel($id)->hydrate(Password::class);

        self::assertInstanceOf(Password::class, $password);
        self::assertSame(16, $password->getLength());
        self::assertTrue($password->isUseNumbers());
        self::assertTrue($password->isUseLetters());
        self::assertTrue($password->isUseSymbols());
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     * @throws QueryException
     */
    #[Test]
    public function permissionCreatePersistsDataAndHash(): void
    {
        $result = $this->dispatch(
            'post',
            'itemPreset/saveCreate',
            [],
            [
                'type' => ItemPresetInterface::ITEM_TYPE_ACCOUNT_PERMISSION,
                'user_id' => '1',
                'priority' => '6',
                'users_view' => ['2'],
                'users_edit' => ['3'],
                'user_groups_view' => ['1'],
                'user_groups_edit' => ['2'],
            ]
        );

        $this->assertJsonOk($result, 'Value created');

        $hash = sha1('account.permission'.'1'.'0'.'0'.'6');

        self::assertSame(
            $hash,
            $this->fetchValue(
                'SELECT hash FROM ItemPreset WHERE type = \'account.permission\' AND userId = 1 AND priority = 6'
            )
        );

        $id = (int)$this->fetchValue(
            'SELECT id FROM ItemPreset WHERE type = \'account.permission\' AND userId = 1 AND priority = 6'
        );

        $permission = $this->getItemPresetModel($id)->hydrate(AccountPermission::class);

        self::assertInstanceOf(AccountPermission::class, $permission);
        self::assertSame([2], $permission->getUsersView());
        self::assertSame([3], $permission->getUsersEdit());
        self::assertSame([1], $permission->getUserGroupsView());
        self::assertSame([2], $permission->getUserGroupsEdit());
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    public function passwordEditFormLoadsSeededPreset(): void
    {
        $result = $this->dispatch('get', 'itemPreset/edit/'.$this->passwordPresetId);

        $json = $this->assertJsonOk($result);
        $html = $json['data']['html'] ?? '';

        self::assertStringContainsString('name="length"', $html);
        self::assertStringContainsString('value="12"', $html);
        self::assertStringContainsString('value="7"', $html);
        self::assertStringContainsString('itemPreset/saveEdit/'.$this->passwordPresetId, $html);
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    public function permissionEditFormLoadsSeededPreset(): void
    {
        $result = $this->dispatch('get', 'itemPreset/edit/'.$this->permissionPresetId);

        $json = $this->assertJsonOk($result);
        $html = $json['data']['html'] ?? '';

        self::assertStringContainsString('name="users_view[]"', $html);
        self::assertStringContainsString('value="7"', $html);
        self::assertStringContainsString('value="2"', $html);
        self::assertStringContainsString('itemPreset/saveEdit/'.$this->permissionPresetId, $html);
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     * @throws QueryException
     */
    #[Test]
    public function passwordEditPersistsDataAndHash(): void
    {
        $result = $this->dispatch(
            'post',
            'itemPreset/saveEdit/'.$this->passwordPresetId,
            [],
            [
                'type' => ItemPresetInterface::ITEM_TYPE_ACCOUNT_PASSWORD,
                'user_id' => '2',
                'priority' => '7',
                'length' => '20',
                'use_letters_enabled' => '1',
                'expire_time' => '15',
                'regex' => '^[A-Z]+$',
            ]
        );

        $this->assertJsonOk($result, 'Value updated');

        self::assertSame(
            sha1('account.password'.'2'.'0'.'0'.'7'),
            $this->fetchValue('SELECT hash FROM ItemPreset WHERE id = '.$this->passwordPresetId)
        );

        $password = $this->getItemPresetModel($this->passwordPresetId)->hydrate(Password::class);

        self::assertInstanceOf(Password::class, $password);
        self::assertSame(20, $password->getLength());
        self::assertTrue($password->isUseLetters());
        self::assertFalse($password->isUseNumbers());
        self::assertSame('^[A-Z]+$', $password->getRegex());
        self::assertSame(15 * Password::EXPIRE_TIME_MULTIPLIER, $password->getExpireTime());
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     * @throws QueryException
     */
    #[Test]
    public function permissionEditPersistsDataAndHash(): void
    {
        $result = $this->dispatch(
            'post',
            'itemPreset/saveEdit/'.$this->permissionPresetId,
            [],
            [
                'type' => ItemPresetInterface::ITEM_TYPE_ACCOUNT_PERMISSION,
                'user_id' => '3',
                'priority' => '7',
                'users_view' => ['4'],
                'users_edit' => ['5'],
                'user_groups_view' => ['2'],
                'user_groups_edit' => ['3'],
            ]
        );

        $this->assertJsonOk($result, 'Value updated');

        self::assertSame(
            sha1('account.permission'.'3'.'0'.'0'.'7'),
            $this->fetchValue('SELECT hash FROM ItemPreset WHERE id = '.$this->permissionPresetId)
        );

        $permission = $this->getItemPresetModel($this->permissionPresetId)->hydrate(AccountPermission::class);

        self::assertInstanceOf(AccountPermission::class, $permission);
        self::assertSame([4], $permission->getUsersView());
        self::assertSame([5], $permission->getUsersEdit());
        self::assertSame([2], $permission->getUserGroupsView());
        self::assertSame([3], $permission->getUserGroupsEdit());
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    public function createIsDeniedWithoutPresetCreateAccess(): void
    {
        $result = $this->dispatch(
            'get',
            'itemPreset/create/'.ItemPresetInterface::ITEM_TYPE_ACCOUNT_PASSWORD,
            [],
            [],
            [AclInterface::class => $this->denyAclFor(AclActionsInterface::ITEMPRESET_CREATE)]
        );

        $this->assertJsonDenied($result, self::DENIED_MESSAGE);
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    public function saveCreateIsDeniedWithoutPresetCreateAccessAndDoesNotMutateData(): void
    {
        $before = (int)$this->fetchValue('SELECT COUNT(*) FROM ItemPreset');

        $result = $this->dispatch(
            'post',
            'itemPreset/saveCreate',
            [],
            [
                'type' => ItemPresetInterface::ITEM_TYPE_ACCOUNT_PASSWORD,
                'user_id' => '1',
                'priority' => '9',
                'length' => '30',
            ],
            [AclInterface::class => $this->denyAclFor(AclActionsInterface::ITEMPRESET_CREATE)]
        );

        $this->assertJsonDenied($result, self::DENIED_MESSAGE);

        self::assertSame($before, (int)$this->fetchValue('SELECT COUNT(*) FROM ItemPreset'));
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    public function editIsDeniedWithoutPresetEditAccess(): void
    {
        $result = $this->dispatch(
            'get',
            'itemPreset/edit/'.$this->passwordPresetId,
            [],
            [],
            [AclInterface::class => $this->denyAclFor(AclActionsInterface::ITEMPRESET_EDIT)]
        );

        $this->assertJsonDenied($result, self::DENIED_MESSAGE);
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     * @throws QueryException
     */
    #[Test]
    public function saveEditIsDeniedWithoutPresetEditAccessAndDoesNotMutateData(): void
    {
        $result = $this->dispatch(
            'post',
            'itemPreset/saveEdit/'.$this->passwordPresetId,
            [],
            [
                'type' => ItemPresetInterface::ITEM_TYPE_ACCOUNT_PASSWORD,
                'user_id' => '2',
                'priority' => '7',
                'length' => '99',
            ],
            [AclInterface::class => $this->denyAclFor(AclActionsInterface::ITEMPRESET_EDIT)]
        );

        $this->assertJsonDenied($result, self::DENIED_MESSAGE);

        $password = $this->getItemPresetModel($this->passwordPresetId)->hydrate(Password::class);

        self::assertInstanceOf(Password::class, $password);
        self::assertSame(12, $password->getLength());
    }
}
