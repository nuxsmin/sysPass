<?php
declare(strict_types=1);
/**
 * sysPass
 * @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
 * This file is part of sysPass, distributed under the GNU General Public License v3 or later.
 */

namespace SP\Infrastructure\Session;

use DirectoryIterator;
use RuntimeException;
use SplFileInfo;

/** Deletes old files in a dedicated, unsharded PHP file-session directory during maintenance. */
final class LegacySessionPurge
{
    public function purge(string $directory, int $before): int
    {
        if ($directory === '' || $directory[0] !== '/' || is_link($directory)
            || !is_dir($directory) || $before <= 0 || $before > time()) {
            throw new RuntimeException('Invalid session directory or cutoff');
        }
        $entries = [];
        foreach (new DirectoryIterator($directory) as $entry) {
            if ($entry->isDot()) {
                continue;
            }
            if (!$entry->isLink() && $entry->isDir()) {
                throw new RuntimeException('Sharded session directories are not supported');
            }
            $entries[] = new SplFileInfo($entry->getPathname());
        }
        $removed = 0;
        foreach ($entries as $entry) {
            $path = $entry->getPathname();
            if (!preg_match('/^sess_[a-zA-Z0-9,-]+$/D', $entry->getFilename()) || $entry->isLink() || !$entry->isFile()) {
                continue;
            }
            $stream = @fopen($path, 'rb');
            if ($stream === false) {
                throw new RuntimeException('Cannot open session file');
            }
            try {
                if (!flock($stream, LOCK_EX | LOCK_NB)) {
                    throw new RuntimeException('Session file is locked; stop all web workers before retrying');
                }
                clearstatcache(true, $path);
                $disk = lstat($path);
                $opened = fstat($stream);
                if ($disk === false || $opened === false || is_link($path)
                    || $disk['dev'] !== $opened['dev'] || $disk['ino'] !== $opened['ino']) {
                    throw new RuntimeException('Session file changed during cleanup');
                }
                if ($opened['mtime'] < $before) {
                    if (!unlink($path)) {
                        throw new RuntimeException('Cannot remove session file');
                    }
                    ++$removed;
                }
            } finally {
                fclose($stream);
            }
        }
        return $removed;
    }
}
