<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Mvc\View\Itemshow;

use Latte\Runtime\Html;
use SP\Domain\Core\UI\ThemeIconsInterface;
use SP\Modules\Web\Html\Assets\FontIcon;
use SP\Modules\Web\Mvc\View\LatteRenderer;
use SP\Modules\Web\Mvc\View\TemplateCollection;

final readonly class UserDialogFactory
{
    public function __construct(
        private TemplateCollection $vars,
        private ThemeIconsInterface $icons,
        private LatteRenderer $renderer,
    ) {
    }

    public function user(): UserViewModel
    {
        $get = $this->vars->get(...);
        $user = $get('user');
        $view = (bool)$get('isView');
        $detailsOnly = (bool)$get('detailsOnly');
        $showRoles = !$detailsOnly && (($get('canEditUserRoles') ?? $get('ctx_userIsAdminApp')) || $get('isDemo'));
        $sso = !$detailsOnly && $get('isUseSSO');
        $mail = !$detailsOnly && $get('mailEnabled');
        $ldap = $this->icons->getIconByName('ldapUser');
        $usage = null;
        if ($view && is_array($get('usage'))) {
            $usage = [];
            foreach ($get('usage') as $item) {
                $usage[] = [
                    'ref' => (string)$item->ref,
                    'icon' => (string)$item->icon,
                    'name' => (string)($item->name ?: $item->id),
                ];
            }
        }
        $updated = $view ? $user->getLastUpdateMPass() : null;

        return new UserViewModel(
            header: (string)$get('header'),
            route: (string)$get('route'),
            isView: $view,
            isCreate: (bool)$get('createAction'),
            detailsOnly: $detailsOnly,
            readOnly: (bool)$get('readonly'),
            name: (string)$user->getName(),
            notes: (string)$user->getNotes(),
            login: $detailsOnly ? '' : (string)$user->getLogin(),
            ldap: !$detailsOnly && $user->isLdap(),
            ldapIcon: [
                'class' => (string)$ldap->getClass(),
                'title' => (string)$ldap->getTitle(),
                'icon' => (string)$ldap->getIcon(),
            ],
            useSso: $sso,
            ssoLogin: $sso ? (string)$user->getSsoLogin() : '',
            email: $detailsOnly ? '' : (string)$user->getEmail(),
            profiles: $detailsOnly ? [] : $this->options('profiles', $user->getUserProfileId()),
            groups: $detailsOnly ? [] : $this->options('groups', $user->getUserGroupId()),
            customFields: $detailsOnly ? null : $this->customFields(),
            showRoles: $showRoles,
            adminApp: $showRoles && $user->isAdminApp(),
            adminAcc: $showRoles && $user->isAdminAcc(),
            mailEnabled: $mail,
            changePass: $mail && $user->isChangePass(),
            disabled: !$detailsOnly && $user->isDisabled(),
            loginCount: $view ? (string)$user->getLoginCount() : '',
            lastLogin: $view ? ($user->getLastLogin() ?: '—') : '',
            lastUpdate: $view ? ($user->getLastUpdate() ?: '—') : '',
            lastUpdateMPass: $updated ? gmdate('Y-m-d H:i:s', $updated) : '—',
            usage: $usage,
            save: $this->save(),
        );
    }

    public function password(): UserPassViewModel
    {
        $get = $this->vars->get(...);
        $user = $get('user');
        return new UserPassViewModel(
            (string)$get('header'),
            (string)$get('route'),
            (string)$user->getName(),
            (string)$user->getLogin(),
            $this->save(),
        );
    }

    public function group(): UserGroupViewModel
    {
        $get = $this->vars->get(...);
        $group = $get('group');
        $listed = false;
        $usedBy = [];
        foreach ($get('usedBy', []) as $user) {
            $member = $user->ref === 'UserGroup';
            $listed = $listed || $member;
            $usedBy[] = sprintf('%s (%s)%s', $user->name, $user->login, $member ? '*' : '');
        }

        return new UserGroupViewModel(
            (string)$get('header'),
            (string)$get('route'),
            (bool)$get('isView'),
            (string)$group->getName(),
            (string)$group->getDescription(),
            $this->options('users', null),
            $this->customFields(),
            $usedBy,
            $listed,
            $this->save(),
        );
    }

    public function profile(): UserProfileViewModel
    {
        $get = $this->vars->get(...);
        $profile = $get('profileData');
        $usedBy = [];
        if ($get('isView')) {
            foreach ($get('usedBy', []) as $user) {
                $usedBy[] = (string)$user->login;
            }
        }

        return new UserProfileViewModel(
            (string)$get('header'),
            (string)$get('route'),
            (bool)$get('isView'),
            (string)$get('profile')->getName(),
            [
                'profile_accadd' => (bool)$profile->isAccAdd(),
                'profile_accview' => (bool)$profile->isAccView(),
                'profile_accviewpass' => (bool)$profile->isAccViewPass(),
                'profile_accviewhistory' => (bool)$profile->isAccViewHistory(),
                'profile_accedit' => (bool)$profile->isAccEdit(),
                'profile_acceditpass' => (bool)$profile->isAccEditPass(),
                'profile_accdel' => (bool)$profile->isAccDelete(),
                'profile_accfiles' => (bool)$profile->isAccFiles(),
                'profile_accpublinks' => (bool)$profile->isAccPublicLinks(),
                'profile_accprivate' => (bool)$profile->isAccPrivate(),
                'profile_accprivategroup' => (bool)$profile->isAccPrivateGroup(),
                'profile_accpermissions' => (bool)$profile->isAccPermission(),
                'profile_accglobalsearch' => (bool)$profile->isAccGlobalSearch(),
                'profile_users' => (bool)$profile->isMgmUsers(),
                'profile_groups' => (bool)$profile->isMgmGroups(),
                'profile_profiles' => (bool)$profile->isMgmProfiles(),
                'profile_categories' => (bool)$profile->isMgmCategories(),
                'profile_tags' => (bool)$profile->isMgmTags(),
                'profile_customers' => (bool)$profile->isMgmCustomers(),
                'profile_customfields' => (bool)$profile->isMgmCustomFields(),
                'profile_apitokens' => (bool)$profile->isMgmApiTokens(),
                'profile_publinks' => (bool)$profile->isMgmPublicLinks(),
                'profile_accounts' => (bool)$profile->isMgmAccounts(),
                'profile_files' => (bool)$profile->isMgmFiles(),
                'profile_items_preset' => (bool)$profile->isMgmItemsPreset(),
                'profile_config' => (bool)$profile->isConfigGeneral(),
                'profile_configmpw' => (bool)$profile->isConfigEncryption(),
                'profile_configback' => (bool)$profile->isConfigBackup(),
                'profile_configimport' => (bool)$profile->isConfigImport(),
                'profile_eventlog' => (bool)$profile->isEvl(),
            ],
            $usedBy,
            $this->save(),
        );
    }

    /** @return list<array{id: int|string, name: string, selected: bool}> */
    private function options(string $key, ?int $selected): array
    {
        $options = [];
        $membersOnly = $key === 'users' && $this->vars->get('isView');
        foreach ($this->vars->get($key, []) as $item) {
            if ($membersOnly && !$item->isSelected()) {
                continue;
            }

            $options[] = [
                'id' => $item->getId(),
                'name' => $item->getName(),
                'selected' => $key === 'users' ? $item->isSelected() : $item->getId() === $selected,
            ];
        }
        return $options;
    }

    private function customFields(): ?Html
    {
        return $this->vars->get('customFields') ? $this->renderer->render('common', 'aux-customfields') : null;
    }

    /** @return array{class: string, title: string, icon: string} */
    private function save(): array
    {
        $save = $this->icons->getIconByName('save');
        return [
            'class' => $save instanceof FontIcon ? $save->getClassButton() : (string)$save->getClass(),
            'title' => (string)$save->getTitle(),
            'icon' => (string)$save->getIcon(),
        ];
    }
}
