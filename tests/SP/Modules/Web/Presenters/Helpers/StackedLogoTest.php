<?php
declare(strict_types=1);
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

namespace SP\Tests\Modules\Web\Presenters\Helpers;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('unitary')]
final class StackedLogoTest extends TestCase
{
    #[Test]
    public function reversedStackedLogoPreservesPrimaryGeometry(): void
    {
        $brand = dirname(__DIR__, 6) . '/public/images/brand/';
        $primary = file_get_contents($brand . 'syspass-stacked-primary.svg');
        self::assertIsString($primary);

        // Only the palette and variant label change on dark surfaces.
        $reversed = str_replace(
            ['#3949AB', '#263544', 'stacked primary'],
            ['#FFFFFF', '#FFFFFF', 'stacked reversed'],
            $primary
        );
        self::assertXmlStringEqualsXmlFile($brand . 'syspass-stacked-reversed.svg', $reversed);
    }
}
