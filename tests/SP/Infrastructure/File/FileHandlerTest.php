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

namespace SP\Tests\Infrastructure\File;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use SP\Infrastructure\File\FileHandler;

/**
 * Class FileHandlerTest
 */
#[Group('unitary')]
class FileHandlerTest extends TestCase
{
    /**
     * PHP 8.4 deprecates calling fgetcsv() without the $escape argument.
     */
    #[Test]
    public function testReadFromCsvDoesNotTriggerEscapeDeprecation(): void
    {
        if (PHP_VERSION_ID < 80400) {
            self::markTestSkipped('The fgetcsv() $escape argument is deprecated on PHP >= 8.4');
        }

        $file = $this->createFixtureFile('one;two;three');
        $deprecations = [];

        set_error_handler(
            static function (int $errno, string $errstr) use (&$deprecations): bool {
                if ($errno === E_DEPRECATED) {
                    $deprecations[] = $errstr;

                    return true;
                }

                return false;
            }
        );

        try {
            $rows = iterator_to_array((new FileHandler($file))->readFromCsv(';'));
        } finally {
            restore_error_handler();
            unlink($file);
        }

        self::assertSame([['one', 'two', 'three']], $rows);
        self::assertSame([], $deprecations);
    }

    /**
     * The legacy backslash escape behaviour must be kept explicitly, because
     * the PHP 9 default will change to an empty escape character.
     */
    #[Test]
    public function testReadFromCsvKeepsBackslashEscapeBehaviour(): void
    {
        $file = $this->createFixtureFile('"foo\\"bar";baz');

        try {
            $rows = iterator_to_array((new FileHandler($file))->readFromCsv(';'));
        } finally {
            unlink($file);
        }

        self::assertSame([['foo\\"bar', 'baz']], $rows);
    }

    #[Test]
    public function testReadFromCsvIgnoresTrailingBlankLines(): void
    {
        $file = $this->createFixtureFile("one;two;three\n\n");

        try {
            $rows = iterator_to_array((new FileHandler($file))->readFromCsv(';'));
        } finally {
            unlink($file);
        }

        self::assertSame([['one', 'two', 'three']], $rows);
    }

    #[Test]
    public function testOpenFileSizeAndContentsSurviveReplacement(): void
    {
        $previous = 'prior export';
        $updated = 'replacement export with a different size';
        $file = $this->createFixtureFile($previous);
        $replacement = $this->createFixtureFile($updated);

        try {
            $open = new FileHandler($file);
            self::assertTrue(rename($replacement, $file));
            self::assertSame(strlen($previous), $open->getFileSize());
            self::assertSame($previous, $open->fread(strlen($previous)));
            self::assertSame($updated, file_get_contents($file));
        } finally {
            unlink($file);
            if (is_file($replacement)) {
                unlink($replacement);
            }
        }
    }

    private function createFixtureFile(string $contents): string
    {
        $file = tempnam(sys_get_temp_dir(), 'syspass-file-');

        if ($file === false) {
            self::fail('Unable to create a temporary file');
        }

        file_put_contents($file, $contents);

        return $file;
    }
}
