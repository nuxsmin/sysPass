<?php
// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org

declare(strict_types=1);

namespace SP\Tests\Domain\User\Services;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use SP\Domain\CustomField\Models\CustomFieldData;
use SP\Domain\CustomField\Ports\CustomFieldDataService;
use SP\Domain\User\Services\IdentityCustomFields;

#[Group('unitary')]
final class IdentityCustomFieldsTest extends TestCase
{
    #[Test]
    public function creationPersistsOnlyPopulatedFields(): void
    {
        $storage = $this->createMock(CustomFieldDataService::class);
        $storage->expects(self::once())->method('create')->with(new CustomFieldData([
            'itemId' => 17,
            'moduleId' => 10,
            'definitionId' => 23,
            'data' => 'Operations',
        ]));
        $storage->expects(self::never())->method('deleteByDefinition');
        $storage->expects(self::never())->method('updateOrCreate');

        (new IdentityCustomFields($storage))->save(10, 17, [23 => 'Operations', 24 => ''], true);
    }

    #[Test]
    public function editUpsertsPopulatedFieldsAndDeletesClearedFields(): void
    {
        $storage = $this->createMock(CustomFieldDataService::class);
        $storage->expects(self::once())->method('updateOrCreate')->with(new CustomFieldData([
            'itemId' => 17,
            'moduleId' => 10,
            'definitionId' => 23,
            'data' => 'Finance',
        ]));
        $storage->expects(self::once())->method('deleteByDefinition')->with(17, 10, 24);
        $storage->expects(self::never())->method('create');

        (new IdentityCustomFields($storage))->save(10, 17, [23 => 'Finance', 24 => ''], false);
    }
}
