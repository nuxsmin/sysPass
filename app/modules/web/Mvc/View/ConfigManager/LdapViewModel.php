<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Mvc\View\ConfigManager;

use Latte\Runtime\Html;

final readonly class LdapViewModel
{
    /**
     * @param list<array{id: int|string, name: string, selected: bool}> $serverTypes
     * @param list<array{id: int|string, name: string, selected: bool}> $userGroups
     * @param list<array{id: int|string, name: string, selected: bool}> $userProfiles
     * @param list<array{id: int|string, name: string, selected: bool}> $userAttributes
     * @param list<array{id: int|string, name: string, selected: bool}> $groupAttributes
     */
    public function __construct(
        public bool $ldapIsAvailable,
        public bool $hasBindPass,
        public array $serverTypes,
        public array $userGroups,
        public array $userProfiles,
        public array $userAttributes,
        public array $groupAttributes,
        public string $serverTypeLabel,
        public string $bindUserLabel,
        public string $bindPasswordLabel,
        public string $defaultGroupLabel,
        public string $defaultProfileLabel,
        public string $advancedSettingsLabel,
        public string $userFilterLabel,
        public string $groupFilterLabel,
        public string $userAttributesLabel,
        public string $groupAttributesLabel,
        public string $loginAttributeLabel,
        public string $nameAttributeLabel,
        public string $importGroupsLabel,
        public string $groupNameAttributeLabel,
        public bool $isLdapEnabled,
        public bool $isLdapTlsEnabled,
        public string $ldapServer,
        public string $ldapBindUser,
        public string $ldapBase,
        public string $ldapGroup,
        public string $ldapFilterUserObject,
        public string $ldapFilterGroupObject,
        public Html $backAction,
    ) {
    }
}
