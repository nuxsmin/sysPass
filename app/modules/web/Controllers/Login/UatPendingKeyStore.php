<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Controllers\Login;

use Defuse\Crypto\Key;
use SP\Domain\Core\Crypt\CryptInterface;
use SP\Domain\Core\Exceptions\SPException;

use function SP\__u;

/** Single-node adapter for the disposable UAT mount. */
final readonly class UatPendingKeyStore
{
    public const DIRECTORY = '/run/syspass-uat-pending';
    public const LIFETIME = 300;

    public function __construct(private CryptInterface $crypt)
    {
        $mounts = @file('/proc/self/mountinfo', FILE_IGNORE_NEW_LINES);
        foreach ($mounts ?: [] as $mount) {
            [$location, $backend] = explode(' - ', $mount, 2);
            if (explode(' ', $location)[4] === self::DIRECTORY
                && str_starts_with($backend, 'tmpfs ')
                && in_array('noswap', explode(',', explode(' ', $backend)[2]), true)
                && (@fileperms(self::DIRECTORY) & 0777) === 0700
            ) {
                return;
            }
        }
        throw self::unavailable();
    }

    public function issue(string $binding, #[\SensitiveParameter] string $payload): string
    {
        $handle = bin2hex(random_bytes(32));
        $key = Key::createNewRandomKey();
        $ciphertext = $this->crypt->encrypt($payload, $key);
        $this->locked(function () use ($handle, $binding, $key, $ciphertext): void {
            $this->write("$handle.payload", $ciphertext);
            try {
                $this->write("$handle.claim", json_encode([
                    'binding' => $binding,
                    'key' => $key->saveToAsciiSafeString(),
                    'expires' => time() + self::LIFETIME,
                ], JSON_THROW_ON_ERROR));
            } catch (\Throwable $error) {
                $this->remove($handle);
                throw $error;
            }
        });

        return $handle;
    }

    public function claim(string $handle, string $binding): string
    {
        return $this->read($handle, $binding, consume: true);
    }

    public function readForEnrollment(string $handle, string $binding): string
    {
        return $this->read($handle, $binding, consume: false);
    }

    private function read(string $handle, string $binding, bool $consume): string
    {
        $this->checkHandle($handle);
        [$encodedKey, $ciphertext] = $this->locked(function () use ($handle, $binding, $consume): array {
            $claim = $this->readClaim($handle);
            if ($claim === null || $claim['expires'] <= time() || !hash_equals($claim['binding'], $binding)) {
                throw self::unavailable();
            }
            // Delete the claim while holding the lock, before reading or returning the ciphertext.
            if ($consume && !@unlink(self::DIRECTORY . "/$handle.claim")) {
                throw self::unavailable();
            }
            $ciphertext = @file_get_contents(self::DIRECTORY . "/$handle.payload");
            if ($consume) {
                $this->remove($handle);
            }
            if (!is_string($ciphertext)) {
                throw self::unavailable();
            }

            return [$claim['key'], $ciphertext];
        });

        return $this->crypt->decrypt($ciphertext, Key::loadFromAsciiSafeString($encodedKey));
    }

    public function cancel(string $handle): void
    {
        $this->checkHandle($handle);
        $this->locked(fn() => $this->remove($handle));
    }

    private function readClaim(string $handle): ?array
    {
        $raw = @file_get_contents(self::DIRECTORY . "/$handle.claim");
        $claim = is_string($raw) ? json_decode($raw, true) : null;

        return is_string($claim['key'] ?? null) && is_string($claim['binding'] ?? null)
            && is_int($claim['expires'] ?? null) ? $claim : null;
    }

    private function write(string $name, #[\SensitiveParameter] string $contents): void
    {
        if (@file_put_contents(self::DIRECTORY . "/$name", $contents) !== strlen($contents)) {
            throw self::unavailable();
        }
    }

    private function remove(string $handle): void
    {
        foreach (['claim', 'payload'] as $suffix) {
            $path = self::DIRECTORY . "/$handle.$suffix";
            if (is_file($path) && !@unlink($path)) {
                throw self::unavailable();
            }
        }
    }

    private function locked(callable $operation): mixed
    {
        $lock = @fopen(self::DIRECTORY . '/store.lock', 'c');
        if ($lock === false) {
            throw self::unavailable();
        }
        try {
            if (!flock($lock, LOCK_EX)) {
                throw self::unavailable();
            }
            $records = glob(self::DIRECTORY . '/*');
            if ($records === false) {
                throw self::unavailable();
            }
            foreach ($records as $record) {
                if (preg_match('/\A[a-f0-9]{64}\.(?:claim|payload)\z/', basename($record)) !== 1) {
                    continue;
                }
                $handle = pathinfo($record, PATHINFO_FILENAME);
                $claim = $this->readClaim($handle);
                if ($claim === null || $claim['expires'] <= time()) {
                    $this->remove($handle);
                }
            }

            return $operation();
        } finally {
            fclose($lock);
        }
    }

    private function checkHandle(string $handle): void
    {
        if (preg_match('/\A[a-f0-9]{64}\z/', $handle) !== 1) {
            throw self::unavailable();
        }
    }

    private static function unavailable(): SPException
    {
        return SPException::error(__u('Sign-in challenge unavailable. Sign in again.'));
    }
}
