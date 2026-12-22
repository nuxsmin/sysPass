<?php
/*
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
use PHPUnit\Framework\TestCase;
use SP\Domain\Account\Adapters\AccountPermission;
use SP\Domain\Account\Models\AccountView;
use SP\Modules\Web\Mvc\View\Components\SelectItem;
use Symfony\Component\DomCrawler\Crawler;

#[Group('unitary')]
final class AccountPermissionsViewTest extends TestCase
{
    #[Test]
    public function distinguishesEmptyAssignmentsFromUnavailableNames(): void
    {
        $view = $this->render();

        self::assertStringContainsString('Explicit assignments', $view->text());
        self::assertStringContainsString('Effective access also depends on ownership', $view->text());
        self::assertSame(
            ['None assigned', 'Unavailable', 'A & <B>', 'None assigned'],
            $view->filterXPath('//div[@class="tags-list-items"]')->each(static fn(Crawler $row) => $row->text())
        );
        self::assertCount(0, $view->filterXPath('//select | //i | //b'));
    }

    #[Test]
    public function blankAssignedNamesAreUnavailableWhileZeroIsPreserved(): void
    {
        $items = [new SelectItem(1, ''), new SelectItem(2, '   '), new SelectItem(3, '0')];
        foreach ($items as $item) {
            $item->setSelected(true);
        }
        $view = $this->render(['otherUserGroupsView' => $items]);
        self::assertSame(
            ['Unavailable', 'Unavailable', '0'],
            $view->filterXPath('//span[@class="tag"]')->each(static fn(Crawler $chip) => $chip->text())
        );
    }

    #[Test]
    public function privacyOnlyViewShowsStoredValuesWithoutExposingAssignments(): void
    {
        $view = $this->render(['allowPrivate' => true, 'allowPrivateGroup' => true], false);
        self::assertSame('Private Account Yes Private Account for Group No', $view->text());
        self::assertSame('1', $view->filterXPath('//span[@id="private_enabled"]')->attr('data-value'));
        self::assertSame('0', $view->filterXPath('//span[@id="private_group_enabled"]')->attr('data-value'));
        self::assertCount(0, $view->filterXPath('//input | //select'));
        $unknown = $this->render(['allowPrivate' => true], false, new AccountView());
        self::assertSame('unavailable', $unknown->filterXPath('//span[@id="private_enabled"]')->attr('data-value'));
        self::assertSame('Private Account Unavailable', $unknown->text());
        self::assertSame('Private Account Yes', $this->render(['allowPrivate' => true], false)->text());
    }

    #[Test]
    public function copyKeepsSelectorsUpdateMarkersAndPrivacyDefaults(): void
    {
        $view = $this->render([
            'copyAction' => true,
            'isView' => false,
            'allowPrivate' => true,
            'allowPrivateGroup' => true,
            'privateUserGroupCheck' => true,
        ]);
        self::assertSame(
            ['Users - View', 'Users - Edit', 'Groups - View', 'Groups - Edit'],
            $view->filterXPath('//select[@multiple]')->extract(['aria-label'])
        );
        self::assertSame(['2'], $view->filterXPath('//select[@id="other_usergroups_view"]/option[@selected]')->extract(['value']));
        self::assertCount(4, $view->filterXPath('//input[contains(@name, "_update") and @value="1"]'));
        self::assertSame(['private_group_enabled'], $view->filterXPath('//input[@checked]')->extract(['id']));
        self::assertStringNotContainsString('None assigned', $view->text());
    }

    private function render(array $options = [], bool $show = true, ?AccountView $accountView = null): Crawler
    {
        $accountAcl = (new AccountPermission(1))->setShowPermission($show);
        $accountView ??= new AccountView(['isPrivate' => 1, 'isPrivateGroup' => 0]);
        $gotData = true;
        $group = new SelectItem(2, 'A & <B>');
        $group->setSelected(true);
        $options += [
            'isView' => true,
            'ctx_userId' => 1,
            'ctx_userGroupId' => 1,
            'otherUsersView' => [],
            'otherUsersEdit' => [],
            'otherUserGroupsView' => [$group],
            'otherUserGroupsEdit' => [],
            'emptyAssignments' => [
                'otherUsersView' => true,
                'otherUsersEdit' => false,
                'otherUserGroupsView' => false,
                'otherUserGroupsEdit' => true,
            ],
        ];
        $_getvar = static fn(string $name, mixed $default = null) => $options[$name] ?? $default;

        ob_start();
        try {
            include dirname(__DIR__, 7) . '/app/modules/web/themes/material-blue/views/account/account-permissions.inc';

            return new Crawler(ob_get_contents());
        } finally {
            ob_end_clean();
        }
    }
}
