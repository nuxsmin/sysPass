<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Mvc\View\Itemshow;

final readonly class ItemPresetPasswordViewModel
{
    public function __construct(
        public int $length,
        public int|float $expiry,
        public int $score,
        public string $regex,
        public bool $useNumbers,
        public bool $useLetters,
        public bool $useSymbols,
        public bool $useUpper,
        public bool $useLower,
        public bool $useImage,
    ) {
    }
}
