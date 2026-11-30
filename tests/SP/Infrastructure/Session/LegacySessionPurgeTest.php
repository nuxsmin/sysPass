<?php
declare(strict_types=1);
/**
 * sysPass
 * @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
 * This file is part of sysPass, distributed under the GNU General Public License v3 or later.
 */

namespace SP\Tests\Infrastructure\Session;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use SP\Infrastructure\Session\LegacySessionPurge;

final class LegacySessionPurgeTest extends TestCase
{
    #[Test]
    public function removesOnlyOldRegularSessionFiles(): void
    {
        $directory = sys_get_temp_dir() . '/syspass-session-test-' . bin2hex(random_bytes(8));
        mkdir($directory, 0700);
        $outside = tempnam(sys_get_temp_dir(), 'syspass-other-');
        try {
            file_put_contents($directory . '/sess_old', 'synthetic session');
            file_put_contents($directory . '/sess_new', 'synthetic session');
            file_put_contents($directory . '/unrelated', 'other');
            symlink($outside, $directory . '/sess_link');
            touch($directory . '/sess_old', time() - 120);
            $removed = (new LegacySessionPurge())->purge($directory, time() - 60);
            self::assertSame(1, $removed);
            self::assertFileDoesNotExist($directory . '/sess_old');
            self::assertFileExists($directory . '/sess_new');
            self::assertFileExists($directory . '/unrelated');
            self::assertFileExists($outside);
            self::assertTrue(is_link($directory . '/sess_link'));
        } finally {
            foreach (glob($directory . '/*') as $file) {
                unlink($file);
            }
            rmdir($directory);
            unlink($outside);
        }
    }

    #[Test]
    public function refusesShardedDirectoriesBeforeDeletingAnySessions(): void
    {
        $directory = sys_get_temp_dir() . '/syspass-session-test-' . bin2hex(random_bytes(8));
        mkdir($directory, 0700);
        mkdir($directory . '/shard', 0700);
        file_put_contents($directory . '/sess_old', 'synthetic session');
        touch($directory . '/sess_old', time() - 120);
        try {
            try {
                (new LegacySessionPurge())->purge($directory, time() - 60);
                self::fail('Sharded directories must be rejected');
            } catch (\RuntimeException) {
                self::assertFileExists($directory . '/sess_old');
            }
        } finally {
            unlink($directory . '/sess_old');
            rmdir($directory . '/shard');
            rmdir($directory);
        }
    }

    #[Test]
    public function refusesToDeleteLockedSessionFiles(): void
    {
        $directory = sys_get_temp_dir() . '/syspass-session-test-' . bin2hex(random_bytes(8));
        mkdir($directory, 0700);
        $path = $directory . '/sess_old';
        file_put_contents($path, 'synthetic session');
        touch($path, time() - 120);
        $lock = fopen($path, 'rb');
        flock($lock, LOCK_EX);
        try {
            try {
                (new LegacySessionPurge())->purge($directory, time() - 60);
                self::fail('Locked sessions must be rejected');
            } catch (\RuntimeException) {
                self::assertFileExists($path);
            }
        } finally {
            fclose($lock);
            unlink($path);
            rmdir($directory);
        }
    }

    #[Test]
    public function maintenanceCommandRequiresExplicitConfirmation(): void
    {
        $directory = sys_get_temp_dir() . '/syspass-session-test-' . bin2hex(random_bytes(8));
        mkdir($directory, 0700);
        $path = $directory . '/sess_old';
        file_put_contents($path, 'synthetic session');
        touch($path, time() - 120);
        $script = dirname(__DIR__, 4) . '/scripts/purge-legacy-sessions.php';
        try {
            $run = static function (array $args): array {
                $process = proc_open($args, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
                $stdout = stream_get_contents($pipes[1]);
                $stderr = stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                return [proc_close($process), $stdout, $stderr];
            };
            [$status] = $run([PHP_BINARY, $script, $directory, (string)(time() - 60)]);
            self::assertSame(2, $status);
            self::assertFileExists($path);
            [$status, $stdout, $stderr] = $run([
                PHP_BINARY, $script, '--confirm-exclusive-session-directory', $directory, (string)(time() - 60),
            ]);
            self::assertSame(0, $status);
            self::assertFileDoesNotExist($path);
            self::assertStringNotContainsString('synthetic session', $stdout . $stderr);
        } finally {
            if (file_exists($path)) {
                unlink($path);
            }
            rmdir($directory);
        }
    }
}
