<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Mvc\View\Account;

use SP\Domain\Account\Adapters\AccountSearchItem;
use SP\Domain\Common\Adapters\Date;
use SP\Domain\Common\Providers\Html;
use SP\Domain\Core\UI\ThemeIconsInterface;
use SP\Modules\Web\Html\DataGrid\Action\DataGridActionInterface;
use SP\Modules\Web\Html\DataGrid\DataGridInterface;

use function SP\mb_ucfirst;

/**
 * @phpstan-type Action array{title: string, name: string, classes: string, icon: string, iconClass: string,
 *     route: string, click: ?string, full: ?string, clipboard: ?string}
 * @phpstan-type Details array{login: string, url: string, href: ?string, shortUrl: string, expired: bool,
 *     private: bool, privateGroup: bool, accesses: list<array{label: string, name: string}>,
 *     notes: list<string>, files: int, link: ?array{expiry: string, visits: ?int}, wiki: ?string,
 *     favorite: bool, tags: list<array{id: int, name: string}>}
 */
final readonly class SearchRowsViewModel
{
    /**
     * @param list<array{id: int, parent: int, client: string, initial: string, color: string,
     *     clientLink: ?string, shortClient: string, name: string, category: string, clickable: bool,
     *     details: ?Details, showActions: bool, buttons: list<Action>, menu: list<Action>}> $rows
     */
    private function __construct(
        public array $rows,
        public string $viewRoute,
        public string $favoriteRouteOn,
        public string $favoriteRouteOff,
        public string $warningIcon,
        public string $warningClass,
        public string $publicLinkIcon,
    ) {
    }

    public static function fromGrid(
        DataGridInterface $grid,
        ThemeIconsInterface $icons,
        string $viewRoute,
        string $favoriteRouteOn,
        string $favoriteRouteOff,
        string $wikiFilter,
        string $wikiPageUrl,
    ): self {
        $rows = [];
        /** @var AccountSearchItem $item */
        foreach ($grid->getData()->getData() as $key => $item) {
            if ($key === 'count') {
                continue;
            }

            $account = $item->getAccountSearchView();
            $show = $item->isShow();
            $actions = $show || $item->isShowRequest();
            $rows[] = [
                'id' => (int)$account->getId(),
                'parent' => $show ? (int)$account->getParentId() : 0,
                'client' => (string)$account->getClientName(),
                'initial' => mb_ucfirst((string)$account->getClientName()),
                'color' => ltrim((string)$item->getColor(), '#'),
                'clientLink' => $item->getClientLink(),
                'shortClient' => $item->getShortClientName(),
                'name' => (string)$account->getName(),
                'category' => (string)$account->getCategoryName(),
                'clickable' => $show && AccountSearchItem::$accountLink && $item->getLink(),
                'details' => $show ? self::details($item, $wikiFilter, $wikiPageUrl) : null,
                'showActions' => $actions,
                'buttons' => $actions ? self::actions($grid->getDataActionsFiltered($item)) : [],
                'menu' => $actions && $grid->getDataActionsMenuCount()
                    ? self::actions($grid->getDataActionsMenuFiltered($item)) : [],
            ];
        }

        $warning = $icons->getIconByName('warning');
        return new self(
            $rows,
            $viewRoute,
            $favoriteRouteOn,
            $favoriteRouteOff,
            (string)$warning->getIcon(),
            (string)$warning->getClass(),
            (string)$icons->getIconByName('publicLink')->getIcon(),
        );
    }

    /** @return Details */
    private static function details(AccountSearchItem $item, string $wikiFilter, string $wikiPageUrl): array
    {
        $account = $item->getAccountSearchView();
        $tags = [];
        foreach ($item->getTags() as $tag) {
            $tags[] = ['id' => (int)$tag->id, 'name' => (string)$tag->name];
        }

        $private = $account->getIsPrivate() === 1;
        $privateGroup = $account->getIsPrivateGroup() === 1;
        $link = AccountSearchItem::$publicLinkEnabled && $account->getPublicLinkHash() !== null;
        return [
            'login' => $item->getShortLogin(),
            'url' => (string)$account->getUrl(),
            'href' => $item->isUrlIslink() ? $item->getSafeUrl() : null,
            'shortUrl' => $item->getShortUrl(),
            'expired' => $item->isPasswordExpired(),
            'private' => $private,
            'privateGroup' => $privateGroup,
            'accesses' => $private || $privateGroup ? [] : $item->getAccesses(),
            'notes' => $account->getNotes() !== ''
                ? preg_split('/\r\n|\n\r|\r|\n/', $item->getShortNotes()) : [],
            'files' => $item->getNumFiles(),
            'link' => $link ? [
                'expiry' => (string)Date::getDateFromUnix($account->getPublicLinkDateExpire() ?? ''),
                'visits' => $account->getPublicLinkTotalCountViews(),
            ] : null,
            'wiki' => $wikiFilter && $item->isWikiMatch($wikiFilter)
                ? Html::getSafeUrl($wikiPageUrl . urlencode((string)$account->getName())) : null,
            'favorite' => $item->isFavorite(),
            'tags' => $tags,
        ];
    }

    /**
     * @param DataGridActionInterface[] $actions
     * @return list<Action>
     */
    private static function actions(array $actions): array
    {
        $items = [];
        foreach ($actions as $action) {
            $data = array_map('strval', $action->getData() ?? []);
            $items[] = [
                'title' => (string)$action->getTitle(),
                'name' => (string)$action->getName(),
                'classes' => (string)$action->getClassesAsString(),
                'icon' => (string)$action->getIcon()->getIcon(),
                'iconClass' => (string)$action->getIcon()->getClass(),
                'route' => $data['action-route'],
                'click' => $data['onclick'] ?? null,
                'full' => $data['action-full'] ?? null,
                'clipboard' => $data['useclipboard'] ?? null,
            ];
        }

        return $items;
    }
}
