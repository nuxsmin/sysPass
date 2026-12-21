<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Mvc\View\Itemshow;

use SP\Domain\Core\UI\ThemeIconsInterface;
use SP\Domain\ItemPreset\Models\ItemPreset;
use SP\Domain\ItemPreset\Models\SessionTimeout;
use SP\Domain\ItemPreset\Ports\ItemPresetInterface;
use SP\Modules\Web\Html\Assets\FontIcon;
use SP\Modules\Web\Mvc\View\LatteRenderer;
use SP\Modules\Web\Mvc\View\TemplateCollection;
use SP\Modules\Web\Presenters\Helpers\CustomFields;

use function SP\__;

final readonly class ItemDialogFactory
{
    public function __construct(
        private TemplateCollection $vars,
        private ThemeIconsInterface $icons,
        private LatteRenderer $renderer,
    ) {
    }

    public function category(): CategoryViewModel
    {
        $get = $this->vars->get(...);
        $item = $get('category');

        return new CategoryViewModel(
            header: (string)$get('header'),
            route: (string)$get('route'),
            name: (string)$item->getName(),
            description: (string)$item->getDescription(),
            customFields: $get('customFields') ? $this->renderer->render('common', 'aux-customfields') : null,
            save: $this->save(),
        );
    }

    public function client(): ClientViewModel
    {
        $get = $this->vars->get(...);
        $item = $get('client');

        return new ClientViewModel(
            header: (string)$get('header'),
            route: (string)$get('route'),
            name: (string)$item->getName(),
            description: (string)$item->getDescription(),
            customFields: $get('customFields') ? $this->renderer->render('common', 'aux-customfields') : null,
            isGlobal: (bool)$item->getIsGlobal(),
            save: $this->save(),
        );
    }

    public function tag(): TagViewModel
    {
        $get = $this->vars->get(...);
        $item = $get('tag');

        return new TagViewModel(
            header: (string)$get('header'),
            route: (string)$get('route'),
            name: (string)$item->getName(),
            save: $this->save(),
        );
    }

    public function customField(): CustomFieldViewModel
    {
        $get = $this->vars->get(...);
        $field = $get('field');
        $types = [];
        foreach ($get('types') as $type) {
            $types[] = [
                'id' => $type->getId(),
                'name' => CustomFields::getTypeLabel($type->getName(), $type->getItemProperty('text')),
                'selected' => $type->getId() === $field->getTypeId(),
            ];
        }

        return new CustomFieldViewModel(
            header: (string)$get('header'),
            route: (string)$get('route'),
            name: (string)$field->getName(),
            help: (string)$field->getHelp(),
            required: (bool)$field->getRequired(),
            isEncrypted: (bool)$field->getIsEncrypted(),
            types: $types,
            modules: $this->options('modules'),
            save: $this->save(),
        );
    }

    public function accountBulkedit(): AccountBulkeditViewModel
    {
        $get = $this->vars->get(...);

        return new AccountBulkeditViewModel(
            header: (string)$get('header'),
            route: (string)$get('route'),
            itemsId: implode(',', $get('itemsId')),
            users: $this->options('users'),
            userGroups: $this->options('userGroups'),
            categories: $this->options('categories'),
            clients: $this->options('clients'),
            tags: $this->options('tags'),
            viewIcon: (string)$this->icons->getIconByName('view')->getIcon(),
            editIcon: (string)$this->icons->getIconByName('edit')->getIcon(),
            save: $this->save(),
        );
    }

    public function authToken(): AuthTokenViewModel
    {
        $get = $this->vars->get(...);

        return new AuthTokenViewModel(
            header: (string)$get('header'),
            route: (string)$get('route'),
            isView: (bool)$get('isView'),
            disabled: (bool)$get('disabled'),
            users: $this->options('users', showLogin: true),
            actions: $this->options('actions'),
            expireDateDisplay: (string)$get('expireDateDisplay'),
            expireDateValue: (string)$get('expireDateValue'),
            maxExpireDateValue: (string)$get('maxExpireDateValue'),
            expireDateInitial: (string)$get('expireDateInitial', '__new__'),
            expiryLabel: sprintf(__('Expiration Date (default: %d days)'), (int)$get('defaultTokenDays', 90)),
            isAdminApp: (bool)$get('isAdminApp'),
            isNoExpiry: (bool)$get('isNoExpiry'),
            save: $this->save(),
        );
    }

    public function itemPreset(): ItemPresetViewModel
    {
        $get = $this->vars->get(...);
        $preset = $get('preset');
        $type = $preset->getType();
        $password = $type === ItemPresetInterface::ITEM_TYPE_ACCOUNT_PASSWORD;
        $permission = $type === ItemPresetInterface::ITEM_TYPE_ACCOUNT_PERMISSION;
        $private = $type === ItemPresetInterface::ITEM_TYPE_ACCOUNT_PRIVATE;
        $timeout = $type === ItemPresetInterface::ITEM_TYPE_SESSION_TIMEOUT;
        $view = (bool)$get('isView');
        $titleKey = match (true) {
            $permission => $view ? 'View Permission Preset'
                : ($preset->getId() ? 'Edit Permission Preset' : 'New Permission Preset'),
            $private => $view ? 'View Private Account Preset'
                : ($preset->getId() ? 'Edit Private Account Preset' : 'New Private Account Preset'),
            default => null,
        };
        $dialogClass = match (true) {
            $password => 'sp-password-preset',
            $permission => 'sp-permission-preset',
            $private => 'sp-private-preset',
            $timeout => 'sp-timeout-preset',
            default => '',
        };
        $template = $get('typeTemplate');

        return new ItemPresetViewModel(
            header: (string)$get('header'),
            route: (string)$get('route'),
            type: (string)$type,
            presetName: (string)$get('presetName'),
            isPasswordPreset: $password,
            isPermissionPreset: $permission,
            isPrivatePreset: $private,
            isTimeoutPreset: $timeout,
            usesPresetDialog: $dialogClass !== '',
            isReadOnlyPreset: ($private || $timeout) && $view,
            disabled: (bool)$get('disabled'),
            dialogClass: $dialogClass,
            titleKey: $titleKey,
            dialogTitle: $get('header') . ($timeout ? ' — ' . $get('presetName') : ''),
            users: $this->options('users'),
            userGroups: $this->options('userGroups'),
            userProfiles: $this->options('userProfiles'),
            minPriority: ItemPreset::PRIORITY_MIN,
            maxPriority: $password || $permission || $private ? ItemPreset::PRIORITY_MAX : 128,
            priority: $preset->getPriority(),
            fixed: (bool)$preset->getFixed(),
            values: $template ? $this->renderer->render('itemshow', $template) : null,
            save: $this->save(),
        );
    }

    public function itemPresetPrivate(): ItemPresetPrivateViewModel
    {
        $get = $this->vars->get(...);
        $private = $get('private');

        return new ItemPresetPrivateViewModel(
            disabled: (bool)$get('disabled'),
            privateUser: $private->isPrivateUser(),
            privateGroup: $private->isPrivateGroup(),
        );
    }

    public function itemPresetPermission(): ItemPresetPermissionViewModel
    {
        return new ItemPresetPermissionViewModel(
            usersView: $this->options('usersView', omitSkipped: true),
            usersEdit: $this->options('usersEdit', omitSkipped: true),
            userGroupsView: $this->options('userGroupsView', omitSkipped: true),
            userGroupsEdit: $this->options('userGroupsEdit', omitSkipped: true),
            viewIcon: (string)$this->icons->getIconByName('view')->getIcon(),
            editIcon: (string)$this->icons->getIconByName('edit')->getIcon(),
        );
    }

    public function itemPresetSessionTimeout(): ItemPresetSessionTimeoutViewModel
    {
        $get = $this->vars->get(...);
        $session = $get('sessionTimeout');
        $timeout = $session->getTimeout();

        return new ItemPresetSessionTimeoutViewModel(
            disabled: (bool)$get('disabled'),
            address: $session->getAddress() . '/' . $session->getMask(),
            timeout: $timeout,
            minTimeout: min(SessionTimeout::MIN_TIMEOUT, $timeout),
            maxTimeout: max(SessionTimeout::MAX_TIMEOUT, $timeout),
        );
    }

    public function itemPresetPassword(): ItemPresetPasswordViewModel
    {
        $get = $this->vars->get(...);
        $password = $get('password');

        return new ItemPresetPasswordViewModel(
            length: $password->getLength() ?: 1,
            expiry: $password->getExpireTime() ? $password->getExpireTime() / $get('expireTimeMultiplier') : 1,
            score: $password->getScore(),
            regex: (string)$password->getRegex(),
            useNumbers: $password->isUseNumbers(),
            useLetters: $password->isUseLetters(),
            useSymbols: $password->isUseSymbols(),
            useUpper: $password->isUseUpper(),
            useLower: $password->isUseLower(),
            useImage: $password->isUseImage(),
        );
    }

    /** @return list<array{id: int|string, name: string, selected: bool}> */
    private function options(string $key, bool $omitSkipped = false, bool $showLogin = false): array
    {
        $options = [];
        foreach ($this->vars->get($key, []) as $item) {
            if ($omitSkipped && $item->isSkip()) {
                continue;
            }

            $options[] = [
                'id' => $item->getId(),
                'name' => $showLogin
                    ? sprintf('%s (%s)', $item->getName(), $item->getItemProperty('login'))
                    : $item->getName(),
                'selected' => $item->isSelected(),
            ];
        }

        return $options;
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
