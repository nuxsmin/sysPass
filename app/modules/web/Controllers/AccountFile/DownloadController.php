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

namespace SP\Modules\Web\Controllers\AccountFile;

use SP\Domain\Core\Events\Event;
use SP\Domain\Core\Events\EventMessage;
use SP\Domain\Common\Attributes\Action;
use SP\Domain\Common\Dtos\ActionResponse;
use SP\Domain\Common\Enums\ResponseType;
use SP\Domain\Core\Acl\AclActionsInterface;
use SP\Domain\Core\Exceptions\ConstraintException;
use SP\Domain\Core\Exceptions\QueryException;

use SP\Modules\Web\Mvc\Controller\WebControllerHelper;

use function SP\__u;

/**
 * Class DownloadController
 *
 * @package SP\Modules\Web\Controllers
 */
final class DownloadController extends AccountFileBase
{
    /**
     * Download action
     *
     * @param int $id
     *
     * @return ActionResponse
     * @throws ConstraintException
     * @throws QueryException
     */
    #[Action(ResponseType::BINARY)]
    public function downloadAction(int $id): ActionResponse
    {
        $denied = $this->authorizeFiles(AclActionsInterface::ACCOUNT_FILE_DOWNLOAD, [$id]);

        if ($denied !== null) {
            return $denied;
        }

        $fileDto = $this->accountFileService->getById($id);

        $this->eventDispatcher->notify(
            'download.accountFile',
            new Event(
                $this,
                EventMessage::build(__u('File downloaded'))
                            ->addDetail(__u('File'), $fileDto->name)
            )
        );

        $response = $this->router->response();
        $response->header('Content-Length', $fileDto->size);
        $response->header('Content-Type', $fileDto->type);
        $response->header('Content-Description', ' sysPass file');
        $response->header('Content-Transfer-Encoding', 'binary');
        $response->header('Accept-Ranges', 'bytes');

        // Account file uploads store a single layer of HTML escaping.
        $filename = htmlspecialchars_decode((string)$fileDto->name, ENT_QUOTES);
        $asciiFilename = str_replace(['"', '\\', '%'], '_', preg_replace('/[^\x20-\x7E]/', '_', $filename));
        $response->header(
            'Content-Disposition',
            sprintf("attachment; filename=\"%s\"; filename*=UTF-8''%s", $asciiFilename, rawurlencode($filename))
        );
        WebControllerHelper::signalFileDownload($this->request, $response);

        return ActionResponse::ok($fileDto->content);
    }
}
