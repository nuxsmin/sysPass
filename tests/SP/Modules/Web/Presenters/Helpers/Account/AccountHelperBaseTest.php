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
use SP\Domain\Core\Acl\AclInterface;
use SP\Domain\Core\Acl\UnauthorizedPageException;
use SP\Domain\Core\Context\SessionContext;
use SP\Domain\Core\Exceptions\SPException;
use SP\Domain\Core\UI\ThemeIconsInterface;
use SP\Domain\Crypt\Ports\MasterPassService;
use SP\Domain\Http\Ports\RequestService;
use SP\Domain\User\Dtos\UserDto;
use SP\Domain\User\Services\UpdatedMasterPassException;
use SP\Modules\Web\Mvc\View\TemplateInterface;
use SP\Modules\Web\Presenters\Helpers\Account\AccountActionsHelper;
use SP\Modules\Web\Presenters\Helpers\Account\AccountHelperBase;
use SP\Tests\UnitaryTestCase;

#[Group('unitary')]
final class AccountHelperBaseTest extends UnitaryTestCase
{
    #[Test]
    public function initializeForThrowsUpdatedMasterPassExceptionWhenUserMasterPassIsStale(): void
    {
        $context = $this->createStub(SessionContext::class);
        $context->method('getUserData')->willReturn(UserDto::fromArray(['lastUpdateMPass' => 100]));

        $acl = $this->createStub(AclInterface::class);
        $acl->method('checkUserAccess')->willReturn(true);

        $masterPass = $this->createMock(MasterPassService::class);
        $masterPass->expects(self::once())
            ->method('checkUserUpdateMPass')
            ->with(100)
            ->willReturn(false);

        $helper = $this->makeHelper($context, $acl, $masterPass);

        try {
            $helper->initializeFor(1);
            self::fail('Expected UpdatedMasterPassException was not thrown.');
        } catch (UpdatedMasterPassException $e) {
            self::assertSame('The master password needs to be updated', $e->getMessage());
            self::assertSame(SPException::INFO, $e->getType());
            self::assertSame('Please, restart the session for update it', $e->getHint());
        }
    }

    #[Test]
    public function initializeForThrowsUnauthorizedPageExceptionWhenAccessDenied(): void
    {
        $context = $this->createStub(SessionContext::class);

        $acl = $this->createStub(AclInterface::class);
        $acl->method('checkUserAccess')->willReturn(false);

        $masterPass = $this->createMock(MasterPassService::class);
        $masterPass->expects(self::never())->method('checkUserUpdateMPass');

        $helper = $this->makeHelper($context, $acl, $masterPass);

        $this->expectException(UnauthorizedPageException::class);
        $helper->initializeFor(1);
    }

    private function makeHelper(
        SessionContext $context,
        AclInterface $acl,
        MasterPassService $masterPass
    ): AccountHelperBase {
        $template = $this->createStub(TemplateInterface::class);
        $request = $this->createStub(RequestService::class);
        $actionsHelper = new AccountActionsHelper(
            $this->config,
            $context,
            $this->eventDispatcherStub,
            $template,
            $request,
            $this->createStub(ThemeIconsInterface::class),
            $acl
        );

        return new class (
            $this->config,
            $context,
            $this->eventDispatcherStub,
            $template,
            $request,
            $acl,
            $actionsHelper,
            $masterPass
        ) extends AccountHelperBase {
        };
    }
}
