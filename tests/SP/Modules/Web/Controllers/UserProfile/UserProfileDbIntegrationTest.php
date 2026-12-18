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
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <http://www.gnu.org/licenses/>.
 */

declare(strict_types=1);

namespace SP\Tests\Modules\Web\Controllers\UserProfile;

use Klein\Request;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Psr\Container\ContainerInterface;
use SP\Core\Acl\Acl;
use SP\Domain\Common\Adapters\Serde;
use SP\Domain\Core\Acl\AclActionsInterface;
use SP\Domain\Core\Acl\AclInterface;
use SP\Domain\Core\Context\Context;
use SP\Domain\Core\Context\SessionContext;
use SP\Domain\User\Models\ProfileData;
use SP\Tests\DatabaseIntegrationTestCase;
use Symfony\Component\DomCrawler\Crawler;

use function DI\autowire;

#[Group('integration')]
final class UserProfileDbIntegrationTest extends DatabaseIntegrationTestCase
{
    protected function buildContainer(Request $request, array $definitionsOverride = []): ContainerInterface
    {
        $definitionsOverride[AclInterface::class] = autowire(Acl::class);

        return parent::buildContainer($request, $definitionsOverride);
    }

    #[Test]
    public function assignedAdminProfileCannotBeDeletedButAnUnusedProfileCan(): void
    {
        $adminProfile = self::fetchValue('SELECT profile FROM UserProfile WHERE id = 1');
        self::assertIsString($adminProfile);
        self::assertSame(1, (int)self::fetchValue('SELECT userProfileId FROM User WHERE id = 1'));

        $denied = $this->dispatch('get', 'userProfile/delete/1');
        $this->assertJsonDenied($denied, 'Integrity constraint');
        self::assertSame('Admin', self::fetchValue('SELECT name FROM UserProfile WHERE id = 1'));
        self::assertSame($adminProfile, self::fetchValue('SELECT profile FROM UserProfile WHERE id = 1'));
        self::assertSame(1, (int)self::fetchValue('SELECT userProfileId FROM User WHERE id = 1'));

        $this->assertJsonOk(
            $this->dispatch('post', 'userProfile/saveCreate', [], ['profile_name' => 'Unused audit profile']),
            'Profile added'
        );
        $unusedId = (int)self::fetchValue("SELECT id FROM UserProfile WHERE name = 'Unused audit profile'");
        self::assertGreaterThan(0, $unusedId);

        $deniedBatch = $this->dispatch('get', 'userProfile/delete', ['items' => [$unusedId, 1]]);
        $this->assertJsonDenied($deniedBatch, 'Integrity constraint');
        self::assertSame($adminProfile, self::fetchValue('SELECT profile FROM UserProfile WHERE id = 1'));
        self::assertSame(1, (int)self::fetchValue('SELECT userProfileId FROM User WHERE id = 1'));
        self::assertSame('Unused audit profile', self::fetchValue("SELECT name FROM UserProfile WHERE id = $unusedId"));

        $this->assertJsonOk($this->dispatch('get', 'userProfile/delete/' . $unusedId), 'Profile deleted');
        self::assertFalse(self::fetchValue("SELECT id FROM UserProfile WHERE id = $unusedId"));
    }

    #[Test]
    public function adminProfileRemainsEditableAndViewDisplaysTheStoredFlags(): void
    {
        $this->assertJsonOk(
            $this->dispatch('post', 'userProfile/saveEdit/1', [], [
                'profile_name' => 'Admin',
                'profile_accedit' => 'on',
                'profile_accviewhistory' => 'on',
            ]),
            'Profile updated'
        );
        $profile = Serde::deserialize(
            (string)self::fetchValue('SELECT profile FROM UserProfile WHERE id = 1'),
            ProfileData::class
        );
        self::assertTrue($profile->isAccEdit());
        self::assertTrue($profile->isAccViewHistory());
        self::assertFalse($profile->isAccView());
        self::assertFalse($profile->isAccViewPass());

        $view = $this->assertJsonOk($this->dispatch('get', 'userProfile/view/1'));
        $crawler = new Crawler($view['data']['html']);
        $form = '//form[@id="frmProfile"]';
        $values = $form . '//span[@class="sp-readonly-value"]';
        self::assertCount(2, $crawler->filterXPath($values . '[normalize-space(.)="Yes"]'));
        self::assertCount(28, $crawler->filterXPath($values . '[normalize-space(.)="No"]'));
        self::assertSame('No', $crawler->filterXPath(
            $form . '//li[.//span[normalize-space(.)="View account details"]]//span[@class="sp-readonly-value"]'
        )->text());
        self::assertCount(1, $crawler->filterXPath(
            $form . '//span[@class="mdl-list__item-primary-content"][text()[normalize-space(.)="admin"]]'
        ));

        $ordinaryAcl = $this->aclFor($profile, false, false);
        self::assertTrue($ordinaryAcl->checkUserAccess(AclActionsInterface::ACCOUNT_VIEW));
        self::assertTrue($ordinaryAcl->checkUserAccess(AclActionsInterface::ACCOUNT_HISTORY_VIEW));
        self::assertFalse($ordinaryAcl->checkUserAccess(AclActionsInterface::ACCOUNT_HISTORY_VIEW_PASS));
        self::assertFalse($ordinaryAcl->checkUserAccess(AclActionsInterface::PROFILE_VIEW));

        $accountsAdminAcl = $this->aclFor($profile, false, true);
        self::assertTrue($accountsAdminAcl->checkUserAccess(AclActionsInterface::ACCOUNT_HISTORY_VIEW_PASS));
        self::assertFalse($accountsAdminAcl->checkUserAccess(AclActionsInterface::PROFILE_VIEW));

        $appAdminAcl = $this->aclFor($profile, true, false);
        self::assertTrue($appAdminAcl->checkUserAccess(AclActionsInterface::ACCOUNT_HISTORY_VIEW_PASS));
        self::assertTrue($appAdminAcl->checkUserAccess(AclActionsInterface::PROFILE_VIEW));
    }

    private function aclFor(ProfileData $profile, bool $isAdminApp, bool $isAdminAcc): AclInterface
    {
        $context = self::createStub(SessionContext::class);
        $context->method('getUserProfile')->willReturn($profile);
        $context->method('getUserData')->willReturn(
            $this->getUserDataDto()->mutate(['isAdminApp' => $isAdminApp, 'isAdminAcc' => $isAdminAcc])
        );

        return $this->buildContainer(
            self::buildRequest('get', 'index.php', ['r' => 'userProfile/view/1']),
            [Context::class => $context]
        )->get(AclInterface::class);
    }
}
