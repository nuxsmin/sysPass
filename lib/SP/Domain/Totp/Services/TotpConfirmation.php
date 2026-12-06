<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Domain\Totp\Services;

use SP\Domain\Totp\Ports\TotpSeedConfirmation;

/** Verifies six-digit SHA-1 TOTP for decoded enrollment seeds. */
final class TotpConfirmation implements TotpSeedConfirmation
{
    public function matchingStep(
        #[\SensitiveParameter] string $seed,
        #[\SensitiveParameter] string $code,
        int $now
    ): ?int {
        if (strlen($seed) < 10 || strlen($seed) > 64 || $now < 0 || preg_match('/\A[0-9]{6}\z/', $code) !== 1) {
            return null;
        }

        $step = intdiv($now, 30);
        for ($counter = $step + 1; $counter >= max(0, $step - 1); $counter--) {
            $digest = hash_hmac('sha1', pack('J', $counter), $seed, true);
            $offset = ord($digest[19]) & 0xf;
            $value = unpack('N', substr($digest, $offset, 4))[1] & 0x7fffffff;
            if (hash_equals(sprintf('%06d', $value % 1_000_000), $code)) {
                return $counter;
            }
        }

        return null;
    }
}
