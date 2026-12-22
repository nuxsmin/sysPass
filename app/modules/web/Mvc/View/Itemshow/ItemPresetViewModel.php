<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Mvc\View\Itemshow;

use Latte\Runtime\Html;

final readonly class ItemPresetViewModel
{
    /**
     * @param list<array{id: int|string, name: string, selected: bool}> $users
     * @param list<array{id: int|string, name: string, selected: bool}> $userGroups
     * @param list<array{id: int|string, name: string, selected: bool}> $userProfiles
     * @param array{class: string, title: string, icon: string} $save
     */
    public function __construct(
        public string $header,
        public string $route,
        public string $type,
        public string $presetName,
        public bool $isPasswordPreset,
        public bool $isPermissionPreset,
        public bool $isPrivatePreset,
        public bool $isTimeoutPreset,
        public bool $usesPresetDialog,
        public bool $isReadOnlyPreset,
        public bool $disabled,
        public string $dialogClass,
        public ?string $titleKey,
        public string $dialogTitle,
        public array $users,
        public array $userGroups,
        public array $userProfiles,
        public int $minPriority,
        public int $maxPriority,
        public ?int $priority,
        public bool $fixed,
        public ?Html $values,
        public array $save,
    ) {
    }
}
