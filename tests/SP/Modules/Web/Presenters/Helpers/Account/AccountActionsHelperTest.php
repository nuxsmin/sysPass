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
use PHPUnit\Framework\MockObject\MockObject;
use SP\Domain\Core\Acl\AclActionsInterface;
use SP\Domain\Core\Acl\AclInterface;
use SP\Domain\Account\Adapters\AccountPermission;
use SP\Domain\Http\Ports\RequestService;
use SP\Modules\Web\Mvc\View\TemplateInterface;
use SP\Modules\Web\Presenters\Helpers\Account\AccountActionsHelper;
use SP\Modules\Web\Presenters\Helpers\Account\AccountActionsDto;
use SP\Modules\Web\UI\ThemeIcons;
use SP\Tests\UnitaryTestCase;
use SP\Tests\Generators\ConfigDataGenerator;

use function PHPUnit\Framework\once;
/**
 * Class AccountActionsHelperTest
 *
 */
#[Group('unitary')]
class AccountActionsHelperTest extends UnitaryTestCase
{
    #[Test]
    public function linkedAccountOffersPublicLinkCreation(): void
    {
        $this->configData->setPublinksEnabled(true);
        $helper = new AccountActionsHelper($this->config, $this->context, $this->eventDispatcherStub,
            $this->createStub(TemplateInterface::class), $this->createStub(RequestService::class),
            new ThemeIcons(), $this->acl);
        $permission = (new AccountPermission(AclActionsInterface::ACCOUNT_VIEW))
            ->setResultView(true)->setShowViewPass(true)->setShowLink(true);

        self::assertTrue($this->configData->isPublinksEnabled());
        self::assertTrue($permission->isShowViewPass());

        $actions = $helper->getActionsGrouppedForAccount($permission, new AccountActionsDto(10, null, 20));
        self::assertContains((string)AclActionsInterface::PUBLICLINK_CREATE, array_map(static fn($action) => $action->getId(), $actions));

        $linkedAccount = new AccountActionsDto(10, null, 20);
        $linkedAccount->setPublicLinkId(42);
        $actions = $helper->getActionsGrouppedForAccount($permission, $linkedAccount);
        self::assertContains((string)AclActionsInterface::PUBLICLINK_REFRESH, array_map(static fn($action) => $action->getId(), $actions));

        $permission->setShowLink(false);
        $actions = $helper->getActionsGrouppedForAccount($permission, $linkedAccount);
        self::assertNotContains((string)AclActionsInterface::PUBLICLINK_REFRESH, array_map(static fn($action) => $action->getId(), $actions));
        $permission->setShowLink(true)->setShowViewPass(false);
        $actions = $helper->getActionsGrouppedForAccount($permission, new AccountActionsDto(10, null, 20));
        self::assertNotContains((string)AclActionsInterface::PUBLICLINK_CREATE, array_map(static fn($action) => $action->getId(), $actions));
    }

    #[Test]
    public function linkedAccountDoesNotOfferPasswordEditing(): void
    {
        $helper = new AccountActionsHelper($this->config, $this->context, $this->eventDispatcherStub,
            $this->createStub(TemplateInterface::class), $this->createStub(RequestService::class),
            new ThemeIcons(), $this->acl);
        $permission = (new AccountPermission(AclActionsInterface::ACCOUNT_VIEW))->setResultEdit(true)->setShowEditPass(true);
        $actions = $helper->getActionsForAccount($permission, new AccountActionsDto(10, null, 20));
        self::assertTrue($permission->isShowEditPass());
        self::assertCount(1, $actions);
    }
    /**
     * @var AclInterface|MockObject
     */
    private AclInterface|MockObject $acl;
    private \SP\Domain\Config\Ports\ConfigDataInterface $configData;

    protected function buildConfig(): \SP\Domain\Config\Ports\ConfigFileService
    {
        return $this->createMock(\SP\Domain\Config\Ports\ConfigFileService::class);
    }

    #[Test]
    public function deleteActionAdvertisesSaveDeleteRouteWithDeleteHandler(): void
    {
        $this->acl
            ->expects(once())
            ->method('getRouteFor')
            ->with(AclActionsInterface::ACCOUNT_DELETE)
            ->willReturn('account/delete');

        $helper = new AccountActionsHelper(
            $this->config,
            $this->context,
            $this->eventDispatcherStub,
            $this->createStub(TemplateInterface::class),
            $this->createStub(RequestService::class),
            new ThemeIcons(),
            $this->acl
        );

        $action = $helper->getDeleteAction();
        $data = $action->getData();

        self::assertSame('account/saveDelete', $data['action-route']);
        self::assertSame('account/delete', $data['onclick']);
    }

    #[Test]
    public function requestActionUsesAButtonBoundToTheRequestFormRoute(): void
    {
        $this->acl->expects(self::exactly(2))->method('getRouteFor')->willReturnMap([
            [AclActionsInterface::ACCOUNT_REQUEST, 'account/requestAccess'],
            [AclActionsInterface::ACCOUNT_VIEW, 'account/view'],
        ]);
        $helper = new AccountActionsHelper(
            $this->config,
            $this->context,
            $this->eventDispatcherStub,
            $this->createStub(TemplateInterface::class),
            $this->createStub(RequestService::class),
            new ThemeIcons(),
            $this->acl
        );

        $action = $helper->getRequestAction();
        self::assertSame('button', $action->getAttributes()['type']);
        self::assertSame('account/requestAccess', $action->getData()['action-route']);
        self::assertSame('account/view', $action->getData()['onclick']);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->configData = ConfigDataGenerator::factory()->buildConfigData();

        $this->config
            ->expects(once())
            ->method('getConfigData')->willReturn($this->configData);

        $this->acl = $this->createMock(AclInterface::class);
    }
}
