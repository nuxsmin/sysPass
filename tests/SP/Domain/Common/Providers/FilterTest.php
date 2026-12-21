<?php
// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org

declare(strict_types=1);

namespace SP\Tests\Domain\Common\Providers;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use SP\Domain\Common\Providers\Filter;

#[Group('unitary')]
final class FilterTest extends TestCase
{
    #[Test]
    public function stringsAndArrayValuesPreserveLegacyInputEncoding(): void
    {
        $input = " \t<'\"&amp;>\xFF\n";
        $expected = "&lt;'\"&amp;amp;&gt;\u{FFFD}";
        self::assertSame($expected, Filter::getString($input));
        self::assertSame([$expected, 42, null], Filter::getArray([$input, '42', null]));
    }
}
