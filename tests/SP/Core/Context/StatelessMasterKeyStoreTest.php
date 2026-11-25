<?php

declare(strict_types=1);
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
 */

namespace SP\Tests\Core\Context;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use SP\Core\Context\Stateless;
use SP\Core\Context\StatelessMasterKeyStore;
use SP\Domain\Common\Services\ServiceException;
use SP\Domain\Core\Context\Context;
use SP\Domain\Core\Context\ContextException;

#[Group('unitary')]
final class StatelessMasterKeyStoreTest extends TestCase
{
    #[Test]
    public function clearingAStoredKeyIsIdempotentAndAllowsSettingANewKey(): void
    {
        $context = new Stateless();
        $store = new StatelessMasterKeyStore($context);
        $store->set('synthetic-first');
        self::assertSame('synthetic-first', $store->get());

        $store->clear();
        $store->clear();
        self::assertNull($context->getTrasientKey(Context::MASTER_PASSWORD_KEY));

        try {
            $store->get();
            self::fail('A cleared key must not be retrievable');
        } catch (ServiceException) {
            // Expected: the store has no key.
        }

        $store->set('synthetic-second');
        self::assertSame('synthetic-second', $store->get());
    }

    #[Test]
    public function clearingAnEmptyStoreDoesNotPreventItsFirstKey(): void
    {
        $store = new StatelessMasterKeyStore(new Stateless());
        $store->clear();
        $store->clear();
        $store->set('synthetic-first');
        self::assertSame('synthetic-first', $store->get());
    }

    #[Test]
    public function replacingAProtectedKeyWithoutClearingIsRejected(): void
    {
        $context = new Stateless();
        $store = new StatelessMasterKeyStore($context);
        $store->set('synthetic-first');

        try {
            $store->set('synthetic-second');
            self::fail('Replacing the protected key must fail');
        } catch (ServiceException) {
            self::assertSame('synthetic-first', $store->get());
        }
    }

    #[Test]
    public function otherProtectedKeysStillRejectClearing(): void
    {
        $context = new Stateless();
        $context->setTrasientKey('_other', 'synthetic-value');
        $this->expectException(ContextException::class);
        $context->setTrasientKey('_other', null);
    }
}
