<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Mvc\View\Account;

use Latte\Runtime\Html;
use SP\Domain\Account\Adapters\AccountSearchItem;
use SP\Domain\Core\UI\IconInterface;
use SP\Domain\Core\UI\ThemeIconsInterface;
use SP\Modules\Web\Html\Assets\FontIcon;
use SP\Modules\Web\Mvc\View\LatteRenderer;
use SP\Modules\Web\Mvc\View\TemplateCollection;

use function SP\__;

/** Only the explicit reveal view receives a credential. */
final readonly class AccountViewFactory
{
    public function __construct(
        private TemplateCollection $vars,
        private ThemeIconsInterface $icons,
        private LatteRenderer $renderer,
    ) {
    }

    private function partial(string $name): Html
    {
        return $this->renderer->render('account', $name);
    }

    /** @return array{name: string, icon: string, class: string} */
    private function title(): array
    {
        $title = $this->vars->get('title');
        return [
            'name' => (string)($title['name'] ?? ''),
            'icon' => (string)($title['icon'] ?? ''),
            'class' => (string)($title['class'] ?? 'titleNormal'),
        ];
    }

    /** @return list<array{id: int|string, name: string, selected: bool}> */
    private function options(string $key, bool $omitSkipped = false): array
    {
        $options = [];
        foreach ($this->vars->get($key, []) as $item) {
            if ($omitSkipped && $item->isSkip()) {
                continue;
            }
            $options[] = [
                'id' => $item->getId(),
                'name' => $item->getName(),
                'selected' => $item->isSelected(),
            ];
        }
        return $options;
    }

    private static function buttonClass(IconInterface $icon): string
    {
        return $icon instanceof FontIcon ? $icon->getClassButton() : (string)$icon->getClass();
    }

    /**
     * @return list<array{id: int, name: string, title: string, classes: string, buttonClass: string,
     *     icon: string, iconClass: string, data: array<string, string>, type: string, form: string}>
     */
    private function actionItems(string $key): array
    {
        $items = [];
        foreach ($this->vars->get($key, []) as $action) {
            $icon = $action->getIcon();
            $attributes = $action->getAttributes();
            $items[] = [
                'id' => (int)$action->getId(),
                'name' => (string)$action->getName(),
                'title' => (string)$action->getTitle(),
                'classes' => (string)$action->getClassesAsString(),
                'buttonClass' => self::buttonClass($icon),
                'icon' => (string)$icon->getIcon(),
                'iconClass' => (string)$icon->getClass(),
                'data' => array_map('strval', $action->getData() ?? []),
                'type' => (string)$attributes['type'],
                'form' => (string)($attributes['form'] ?? ''),
            ];
        }
        return $items;
    }

    private static function fileSize(int $bytes): string
    {
        if ($bytes < 1024) {
            return $bytes . ' B';
        }
        [$unit, $divisor] = $bytes < 1048576 ? ['KB', 1024] : ['MB', 1048576];
        return rtrim(rtrim(number_format($bytes / $divisor, 1, '.', ''), '0'), '.') . ' ' . $unit;
    }

    public function account(): AccountViewModel
    {
        $get = $this->vars->get(...);
        $account = $get('gotData') ? $get('accountData') : null;
        $acl = $get('accountAcl');
        $linked = $account && $get('linkedAccounts');
        $files = $account && $get('configData')->isFilesEnabled() && $acl->isShowFiles();
        $permissions = $acl->isShowPermission() || $get('allowPrivate') || $get('allowPrivateGroup');
        $lastModification = $get('editAction') && $get('isModified') && $account?->getUserEditName()
            ? sprintf('%s (%s)', $account->getDateEdit(), $account->getUserEditName())
            : null;

        return new AccountViewModel(
            title: $this->title(),
            binder: (string)($get('accountBinder') ?? 'account-view'),
            isCopy: (bool)$get('copyAction'),
            copySourceId: (int)$get('copySourceId'),
            accountId: (int)$get('accountId'),
            formRoute: (string)$get('formRoute'),
            isView: (bool)$get('isView'),
            passwordSourceName: (string)$get('passwordSourceName'),
            name: (string)$account?->getName(),
            url: (string)$account?->getUrl(),
            login: (string)$account?->getLogin(),
            notes: (string)$account?->getNotes(),
            parentId: $account?->getParentId(),
            clientId: $account?->getClientId(),
            categoryId: $account?->getCategoryId(),
            clients: $this->options('clients'),
            categories: $this->options('categories'),
            tags: $this->options('tags'),
            historyData: $acl->isShowHistory() ? $this->options('historyData') : [],
            addClientEnabled: (bool)$get('addClientEnabled'),
            addClientRoute: (string)$get('addClientRoute'),
            addCategoryEnabled: (bool)$get('addCategoryEnabled'),
            addCategoryRoute: (string)$get('addCategoryRoute'),
            addTagEnabled: (bool)$get('addTagEnabled'),
            addTagRoute: (string)$get('addTagRoute'),
            addIcon: (string)$this->icons->getIconByName('add')->getIcon(),
            showPass: $acl->isShowPass(),
            expireEnabled: $get('configData')->isAccountExpireEnabled(),
            accountPassDateChange: (string)$get('accountPassDateChange'),
            sk: $linked ? '' : (string)$get('sk'),
            lastModification: $lastModification,
            publicLinkUrl: $get('publicLinkShow') === true ? $get('publicLinkUrl') : null,
            deepLink: $get('accountId') ? (string)$get('deepLink') : '',
            publicLinkIcon: (string)$this->icons->getIconByName('publicLink')->getIcon(),
            customFields: $get('customFields') ? $this->renderer->render('common', 'aux-customfields') : null,
            permissions: $permissions ? $this->partial('account-permissions') : null,
            files: $files ? $this->partial('files') : null,
            details: $account && $acl->isShowDetails() ? $this->partial('details') : null,
            linked: $linked ? $this->partial('linkedAccounts') : null,
            actions: $this->partial('actions'),
        );
    }

    public function history(): HistoryViewModel
    {
        $get = $this->vars->get(...);
        $account = $get('accountData');
        $acl = $get('accountAcl');

        return new HistoryViewModel(
            title: $this->title(),
            revisionId: (int)$account->id,
            historyRevisionLabel: (string)$get('historyRevisionLabel'),
            formRoute: (string)$get('formRoute'),
            accountId: (int)$get('accountId'),
            name: (string)$account->name,
            url: (string)$account->url,
            login: (string)$account->login,
            notes: (string)$account->notes,
            dateEdit: (string)$account->dateEdit,
            editor: (string)($account->userEditName ?: $account->userEditLogin),
            accountPassDateChange: (string)$get('accountPassDateChange'),
            clients: $this->options('clients'),
            categories: $this->options('categories'),
            historyData: $acl->isShowHistory() ? $this->options('historyData') : [],
            details: $acl->isShowDetails() ? $this->partial('details') : null,
            actions: $this->partial('actions'),
        );
    }

    public function permissions(): PermissionsViewModel
    {
        $get = $this->vars->get(...);
        $account = $get('gotData') ? $get('accountData') : null;
        $view = (bool)$get('isView');
        $copy = (bool)$get('copyAction');
        $show = $get('accountAcl')->isShowPermission();
        $admin = $get('ctx_userIsAdminApp') || $get('ctx_userIsAdminAcc');
        $owner = $account && $get('ctx_userId') === $account->getUserId();
        $group = $account && $get('ctx_userGroupId') === $account->getUserGroupId();
        $private = (!$copy && $account?->getIsPrivate()) || $get('privateUserCheck');
        $privateGroup = (!$copy && $account?->getIsPrivateGroup()) || $get('privateUserGroupCheck');

        return new PermissionsViewModel(
            showPermission: $show,
            isView: $view,
            isCopy: $copy,
            otherUsersView: $show ? $this->options('otherUsersView', !$view) : [],
            otherUsersEdit: $show ? $this->options('otherUsersEdit', !$view) : [],
            otherUserGroupsView: $show ? $this->options('otherUserGroupsView', !$view) : [],
            otherUserGroupsEdit: $show ? $this->options('otherUserGroupsEdit', !$view) : [],
            users: !$view && ($admin || $owner) ? $this->options('users') : null,
            userGroups: !$view && ($admin || $owner || $group) ? $this->options('userGroups') : null,
            privateUser: $get('allowPrivate') === true ? $private : null,
            privateGroup: $get('allowPrivateGroup') === true ? $privateGroup : null,
            viewIcon: (string)$this->icons->getIconByName('view')->getIcon(),
            editIcon: (string)$this->icons->getIconByName('edit')->getIcon(),
        );
    }

    public function actions(): ActionsViewModel
    {
        return new ActionsViewModel(
            buttons: $this->actionItems('accountActions'),
            menu: $this->actionItems('accountActionsMenu'),
        );
    }

    public function details(): DetailsViewModel
    {
        $get = $this->vars->get(...);
        $account = $get('accountData');
        $lastModification = $get('isModified') && $account->userEditName
            ? sprintf('%s (%s)', $account->dateEdit, $account->userEditName)
            : null;

        return new DetailsViewModel(
            history: (bool)$get('accountIsHistory'),
            id: (int)$account->id,
            views: (int)$account->countView,
            decryptions: (int)$account->countDecrypt,
            dateAdd: (string)$account->dateAdd,
            userName: (string)$account->userName,
            userGroupName: (string)$account->userGroupName,
            lastModification: $lastModification,
            modified: $get('accountAcl')->isModified(),
            dateEdit: (string)$account->dateEdit,
            editor: (string)($account->userEditName ?: $account->userEditLogin),
            accountPassDate: (string)$get('accountPassDate'),
            accountPassDateChange: (string)$get('accountPassDateChange'),
        );
    }

    public function files(): FilesViewModel
    {
        $get = $this->vars->get(...);
        $acl = $get('accountAcl');

        return new FilesViewModel(
            fileListRoute: (string)$get('fileListRoute'),
            accountId: (int)$get('accountId'),
            accountIsHistory: (string)$get('accountIsHistory'),
            showDelete: (int)$acl->isShowDelete(),
            upload: $get('editAction') && $get('fileUploadEnabled') && $acl->isResultEdit(),
            filesAllowedExts: (string)$get('filesAllowedExts'),
            fileUploadRoute: (string)$get('fileUploadRoute'),
            sizeHint: sprintf(__('Maximum file size: %d MB'), $get('maxFileSize')),
        );
    }

    public function filesList(): FilesListViewModel
    {
        $get = $this->vars->get(...);
        $files = [];
        foreach ($get('files') as $file) {
            $thumb = $file->getThumb();
            $files[] = [
                'id' => (int)$file->getId(),
                'name' => (string)$file->getName(),
                'extension' => mb_strtoupper((string)$file->getExtension()),
                'thumb' => $thumb && $thumb !== 'no_thumb' ? (string)$thumb : null,
                'size' => self::fileSize(max(0, (int)$file->getSize())),
            ];
        }

        return new FilesListViewModel(
            files: $files,
            fileViewRoute: (string)$get('fileViewRoute'),
            fileDownloadRoute: (string)$get('fileDownloadRoute'),
            fileDeleteRoute: (string)$get('fileDeleteRoute'),
            deleteEnabled: $get('deleteEnabled') === 1,
            viewClass: (string)$this->icons->getIconByName('view')->getClass(),
            viewIcon: (string)$this->icons->getIconByName('view')->getIcon(),
            downloadClass: (string)$this->icons->getIconByName('download')->getClass(),
            downloadIcon: (string)$this->icons->getIconByName('download')->getIcon(),
            deleteClass: (string)$this->icons->getIconByName('delete')->getClass(),
            deleteIcon: (string)$this->icons->getIconByName('delete')->getIcon(),
        );
    }

    public function linkedAccounts(): LinkedAccountsViewModel
    {
        $get = $this->vars->get(...);
        $linked = [];
        foreach ($get('linkedAccounts') as $item) {
            $linked[] = [
                'id' => (int)$item->id,
                'name' => (string)$item->name,
                'clientName' => (string)$item->clientName,
            ];
        }

        return new LinkedAccountsViewModel(
            linkedAccounts: $linked,
            editClass: (string)$this->icons->getIconByName('edit')->getClass(),
            editIcon: (string)$this->icons->getIconByName('edit')->getIcon(),
            viewClass: (string)$this->icons->getIconByName('view')->getClass(),
            viewIcon: (string)$this->icons->getIconByName('view')->getIcon(),
        );
    }

    public function request(): RequestViewModel
    {
        $get = $this->vars->get(...);
        $account = $get('accountData');

        return new RequestViewModel(
            formRoute: (string)$get('formRoute'),
            accountId: (int)$get('accountId'),
            name: (string)$account->getName(),
            clientName: (string)$account->getClientName(),
            backClassButton: self::buttonClass($this->icons->getIconByName('back')),
            backIcon: (string)$this->icons->getIconByName('back')->getIcon(),
            saveClassButton: self::buttonClass($this->icons->getIconByName('save')),
            saveIcon: (string)$this->icons->getIconByName('save')->getIcon(),
        );
    }

    public function editPass(): EditPassViewModel
    {
        $get = $this->vars->get(...);
        $account = $get('accountData');
        // The read-only context accepts legacy entity-encoded values.
        $normalize = static fn(?string $value): string => html_entity_decode(trim((string)$value), ENT_QUOTES);
        $url = $normalize($account->getUrl());
        $linkable = in_array(strtolower((string)parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true)
            && filter_var($url, FILTER_VALIDATE_URL) !== false;

        return new EditPassViewModel(
            title: $this->title(),
            accountName: $normalize($account->getName()),
            clientName: $normalize($account->getClientName()),
            accountUrl: $url,
            accountLogin: $normalize($account->getLogin()),
            isLinkableUrl: $linkable,
            formRoute: (string)$get('formRoute'),
            accountId: (int)$get('accountId'),
            expireEnabled: $get('configData')->isAccountExpireEnabled(),
            accountPassDateChange: (string)$get('accountPassDateChange'),
            backClassButton: self::buttonClass($this->icons->getIconByName('back')),
            backIcon: (string)$this->icons->getIconByName('back')->getIcon(),
            saveClassButton: self::buttonClass($this->icons->getIconByName('save')),
            saveIcon: (string)$this->icons->getIconByName('save')->getIcon(),
        );
    }

    public function viewPass(): ViewPassViewModel
    {
        $get = $this->vars->get(...);
        return new ViewPassViewModel(
            isImage: (bool)$get('isImage'),
            isLinked: (bool)$get('isLinked'),
            header: (string)$get('header'),
            login: (string)$get('login'),
            pass: (string)$get('pass'),
            publicLinkIcon: (string)$this->icons->getIconByName('publicLink')->getIcon(),
            clipboardIcon: (string)$this->icons->getIconByName('clipboard')->getIcon(),
        );
    }

    public function searchBox(): SearchSearchboxViewModel
    {
        $get = $this->vars->get(...);
        $pager = $get('data')->getPager();

        return new SearchSearchboxViewModel(
            searchRoute: (string)$get('searchRoute'),
            searchTxt: (string)$get('searchTxt'),
            help: $this->renderer->render('grid', 'search-help'),
            clients: $this->options('clients'),
            categories: $this->options('categories'),
            tags: $this->options('tags'),
            createRoute: $get('canCreateAccount') ? (string)$get('createAccountRoute') : '',
            showGlobalSearch: $get('showGlobalSearch') && !$get('isAdmin'),
            searchGlobal: (bool)$get('searchGlobal'),
            favorites: $get('searchFavorites') === true,
            hasSelectedTags: (bool)array_filter(array_map('strval', (array)$get('searchTags'))),
            showTags: AccountSearchItem::$showTags,
            clearIcon: (string)$this->icons->getIconByName('clear')->getIcon(),
            count: $pager->getLimitCount(),
            start: $pager->getLimitStart(),
            sortKey: $pager->getSortKey(),
            sortOrder: $pager->getSortOrder(),
        );
    }

    public function searchIndex(): SearchIndexViewModel
    {
        $empty = $this->vars->get('data')->getData()->getDataCount() === 0;
        return new SearchIndexViewModel(
            filtered: (bool)$this->vars->get('hasActiveFilters'),
            clearIcon: (string)$this->icons->getIconByName('clear')->getIcon(),
            header: $empty ? null : $this->partial('search-header'),
            rows: $empty ? null : $this->partial('search-rows'),
            pager: $empty ? null : $this->renderer->render('grid', 'pager'),
            topNavbar: AccountSearchItem::$topNavbar,
        );
    }
}
