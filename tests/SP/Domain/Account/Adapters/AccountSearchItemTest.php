<?php
// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org

declare(strict_types=1);

namespace SP\Tests\Domain\Account\Adapters;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use SP\Domain\Account\Adapters\AccountPermission;
use SP\Domain\Account\Adapters\AccountSearchItem;
use SP\Domain\Account\Models\AccountSearchView;
use SP\Domain\Config\Ports\ConfigDataInterface;
use SP\Domain\Core\Acl\AclActionsInterface;
use SP\Domain\Core\Bootstrap\UriContextInterface;

#[Group('unitary')]
final class AccountSearchItemTest extends TestCase
{
    #[Test]
    public function shortNotesTruncatePlainTextAtThreeHundredCharacters(): void
    {
        $prefix = "<&\"'\n" . str_repeat('é', 295);
        $item = new AccountSearchItem(
            new AccountSearchView(['notes' => $prefix . 'overflow']),
            new AccountPermission(AclActionsInterface::ACCOUNT_SEARCH),
            self::createStub(ConfigDataInterface::class),
            self::createStub(UriContextInterface::class),
            []
        );

        self::assertSame($prefix . '...', $item->getShortNotes());
    }
}
