<?php
// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org

declare(strict_types=1);

namespace SP\Tests\Domain\CustomField\Services;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use SP\Domain\CustomField\Services\CustomFieldItem;

#[Group('unitary')]
final class CustomFieldItemTest extends TestCase
{
    #[Test]
    public function jsonCarriesFieldPresentationAndEncryptionState(): void
    {
        $item = new CustomFieldItem(
            required: true,
            showInList: false,
            help: 'Used for onboarding',
            definitionId: 23,
            definitionName: 'Team',
            typeId: 1,
            typeName: 'text',
            typeText: 'Text',
            moduleId: 10,
            formId: 'team',
            value: 'sample-ciphertext',
            isEncrypted: true,
            isValueEncrypted: true,
        );

        self::assertSame([
            'required' => true,
            'showInList' => false,
            'help' => 'Used for onboarding',
            'typeId' => 1,
            'typeName' => 'text',
            'typeText' => 'Text',
            'moduleId' => 10,
            'value' => 'sample-ciphertext',
            'isEncrypted' => true,
            'isValueEncrypted' => true,
        ], json_decode(json_encode($item, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR));
    }
}
