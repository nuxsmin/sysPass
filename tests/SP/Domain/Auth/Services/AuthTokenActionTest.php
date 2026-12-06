<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Tests\Domain\Auth\Services;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use SP\Domain\Auth\Services\AuthTokenAction;
use SP\Domain\Core\Acl\AclActionsInterface;
use SP\Domain\Core\Acl\AclInterface;

#[Group('unitary')]
final class AuthTokenActionTest extends TestCase
{
    #[Test]
    public function tokenActionsAdvertiseLabelsForSupportedApiOperations(): void
    {
        $labels = [
            AclActionsInterface::ACCOUNT_SEARCH => 'Search accounts',
            AclActionsInterface::ACCOUNT_VIEW_PASS => 'View an account password',
            AclActionsInterface::CATEGORY_EDIT => 'Edit a category',
            AclActionsInterface::CLIENT_VIEW => 'View a client',
            AclActionsInterface::TAG_DELETE => 'Delete a tag',
            AclActionsInterface::GROUP_SEARCH => 'Search groups',
            AclActionsInterface::CONFIG_BACKUP_RUN => 'Run a backup',
            AclActionsInterface::CONFIG_EXPORT_RUN => 'Run an export',
        ];
        $acl = $this->createStub(AclInterface::class);
        $acl->method('getInfoFor')
            ->willReturnCallback(static fn(int $action): string => $labels[$action] ?? 'Other action');

        $actions = (new AuthTokenAction($acl))->getTokenActions();

        foreach ($labels as $action => $label) {
            self::assertSame($label, $actions[$action]);
        }
        self::assertArrayNotHasKey(AclActionsInterface::USER_EDIT, $actions);
        self::assertArrayNotHasKey(AclActionsInterface::CONFIG_GENERAL, $actions);
    }
}
