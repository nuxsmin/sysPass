<?php
/*
 * sysPass
 *
 * @author nuxsmin
 * @link https://syspass.org
 * @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
 *
 * This file is part of sysPass.
 *
 * sysPass is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * sysPass is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with sysPass.  If not, see <http://www.gnu.org/licenses/>.
 */

namespace SP\Modules\Web\Controllers\Account;

use Defuse\Crypto\Exception\EnvironmentIsBrokenException;
use SP\Domain\Core\Events\Event;
use SP\Domain\Core\Events\EventMessage;
use SP\Modules\Web\UI\ThemeIcons;
use SP\Domain\Account\Dtos\AccountViewDto;
use SP\Domain\Account\Ports\AccountService;
use SP\Domain\Account\Ports\PublicLinkService;
use SP\Domain\Common\Adapters\Serde;
use SP\Domain\Common\Adapters\SerializedPayloadReader;
use SP\Domain\Common\Attributes\Action;
use SP\Domain\Common\Dtos\ActionResponse;
use SP\Domain\Common\Enums\ResponseType;
use SP\Domain\Common\Models\Simple;
use SP\Domain\Core\Acl\AclActionsInterface;
use SP\Domain\Core\Crypt\Vault;
use SP\Domain\Core\Exceptions\ConstraintException;
use SP\Domain\Core\Exceptions\CryptException;
use SP\Domain\Core\Exceptions\InvalidClassException;
use SP\Domain\Core\Exceptions\QueryException;
use SP\Domain\Core\Exceptions\SPException;
use SP\Domain\Http\Providers\Uri;
use SP\Domain\Image\Ports\ImageService;
use SP\Domain\Core\Exceptions\NoSuchItemException;
use SP\Modules\Web\Util\ErrorUtil;
use SP\Modules\Web\Mvc\Controller\WebControllerHelper;

use function SP\__;
use function SP\__u;
use function SP\logger;
use function SP\processException;

/**
 * Class ViewLinkController
 */
final class ViewLinkController extends AccountControllerBase
{
    private readonly ThemeIcons $icons;

    public function __construct(
        WebControllerHelper                $webControllerHelper,
        private readonly AccountService    $accountService,
        private readonly PublicLinkService $publicLinkService,
        private readonly ImageService      $imageUtil
    ) {
        parent::__construct($webControllerHelper);

        $this->icons = $this->theme->getIcons();
    }

    /**
     * View public link action
     *
     * @param string $hash Link's hash
     * @return ActionResponse
     * @throws EnvironmentIsBrokenException
     * @throws ConstraintException
     * @throws CryptException
     * @throws QueryException
     * @throws SPException
     * @throws NoSuchItemException
     */
    #[Action(ResponseType::PLAIN_TEXT)]
    public function viewLinkAction(string $hash): ActionResponse
    {
        $this->layoutHelper->getPublicLayout('account-link', 'account');

        $publicLink = $this->publicLinkService->getByHash($hash);

        if (time() < $publicLink->getDateExpire()
            && $publicLink->getCountViews() < $publicLink->getMaxCountViews()
        ) {
            $payload = $publicLink->getData();

            if ($payload === null || $payload === '') {
                logger('Public link data is empty', 'ERROR');

                ErrorUtil::showErrorInView(
                    $this->view,
                    ErrorUtil::ERR_EXCEPTION,
                    false,
                    'account-link'
                );

                return ActionResponse::ok($this->render());
            }

            try {
                $vault = SerializedPayloadReader::read($payload, Vault::class);
            } catch (InvalidClassException $e) {
                processException($e);

                ErrorUtil::showErrorInView(
                    $this->view,
                    ErrorUtil::ERR_EXCEPTION,
                    false,
                    'account-link'
                );

                return ActionResponse::ok($this->render());
            }

            $decryptedAccount = Serde::deserialize(
                $vault->getData(
                    $this->publicLinkService->getPublicLinkKey($publicLink->getHash())->getKey()
                ),
                Simple::class
            );
            $accountProps = $decryptedAccount->toArray(includeOuter: true);
            $accountViewDto = AccountViewDto::fromArray(
                array_merge(
                    [
                        'id' => $publicLink->getItemId(),
                        'name' => '',
                        'login' => '',
                        'clientId' => 0,
                        'categoryId' => 0,
                        'pass' => '',
                        'userId' => 0,
                        'userName' => '',
                        'key' => '',
                        'url' => '',
                        'notes' => '',
                        'userEditId' => 0,
                        'userEditName' => '',
                        'userEditLogin' => '',
                        'isPrivate' => false,
                        'isPrivateGroup' => false,
                        'userGroupId' => 0,
                        'userGroupName' => '',
                        'otherUserEdit' => false,
                        'otherUserGroupEdit' => false,
                        'countView' => 0,
                        'countDecrypt' => 0,
                        'dateAdd' => '',
                    ],
                    array_filter($accountProps, static fn ($value) => $value !== null)
                )
            );

            if (!$this->publicLinkService->addLinkView($publicLink)) {
                ErrorUtil::showErrorInView(
                    $this->view,
                    ErrorUtil::ERR_PAGE_NO_PERMISSION,
                    false,
                    'account-link'
                );

                return ActionResponse::ok($this->render());
            }

            $this->accountService->incrementViewCounter($publicLink->getItemId());
            $this->accountService->incrementDecryptCounter($publicLink->getItemId());

            $this->view->assign(
                'title',
                [
                    'class' => 'titleNormal',
                    'name' => __('Account Details'),
                    'icon' => $this->icons->view()->getIcon(),
                ]
            );

            $this->view->assign('isView', true);
            $useImage = $this->configData->isPublinksImageEnabled()
                        || $this->configData->isAccountPassToImage();
            $this->view->assign('useImage', $useImage);

            if ($useImage) {
                $this->view->assign(
                    'accountPassImage',
                    $this->imageUtil->convertText($accountViewDto->pass)
                );
            } else {
                $this->view->assign(
                    'copyPassRoute',
                    $this->acl->getRouteFor(AclActionsInterface::ACCOUNT_VIEW_PASS)
                );
            }

            $this->view->assign('accountData', $accountViewDto);

            $clientAddress = $this->configData->isDemoEnabled()
                ? '***'
                : $this->request->getClientAddress(true);

            $baseUrl = ($this->configData->getApplicationUrl() ?: $this->uriContext->getWebUri()) .
                       $this->uriContext->getSubUri();

            $deepLink = new Uri($baseUrl);
            $deepLink->addParam(
                'r',
                sprintf(
                    "%s/%s",
                    $this->acl->getRouteFor(AclActionsInterface::ACCOUNT_VIEW),
                    $accountViewDto->getId()
                )
            );

            $this->eventDispatcher->notify(
                'show.account.link',
                new Event(
                    $this,
                    EventMessage::build(__u('Link viewed'))
                                ->addDetail(__u('Account'), $accountViewDto->getName())
                                ->addDetail(__u('Client'), $accountViewDto->getClientName())
                                ->addDetail(__u('Agent'), $this->request->getHeader('User-Agent'))
                                ->addDetail(__u('HTTPS'), $this->request->isHttps() ? __u('ON') : __u('OFF'))
                                ->addDetail(__u('IP'), $clientAddress)
                                ->addDetail(
                                    __u('Link'),
                                    $deepLink->getUriSigned($this->configData->getPasswordSalt())
                                )
                                ->addExtra('userId', $publicLink->getUserId())
                                ->addExtra('notify', $publicLink->isNotify())
                )
            );
        } else {
            ErrorUtil::showErrorInView(
                $this->view,
                ErrorUtil::ERR_PAGE_NO_PERMISSION,
                false,
                'account-link'
            );
        }

        return ActionResponse::ok($this->render());
    }
}
