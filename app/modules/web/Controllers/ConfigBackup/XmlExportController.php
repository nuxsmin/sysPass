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

namespace SP\Modules\Web\Controllers\ConfigBackup;

use SP\Core\Bootstrap\Path;
use SP\Core\Bootstrap\PathsContext;
use SP\Core\Context\Session;
use SP\Domain\Core\Events\Event;
use SP\Domain\Core\Events\EventMessage;
use SP\Domain\Common\Attributes\Action;
use SP\Domain\Common\Dtos\ActionResponse;
use SP\Domain\Common\Enums\ResponseType;
use SP\Domain\Common\Services\ServiceException;
use SP\Domain\Core\Acl\AclActionsInterface;
use SP\Domain\Core\Acl\UnauthorizedPageException;
use SP\Domain\Core\Exceptions\SessionTimeout;
use SP\Domain\Core\Exceptions\SPException;
use SP\Domain\Export\Ports\XmlExportService;
use SP\Domain\Export\Ports\XmlVerifyService;
use SP\Domain\Import\Services\ImportException;
use SP\Domain\File\Ports\ArchiveHandlerFactoryInterface;
use SP\Domain\File\Ports\DirectoryHandlerFactoryInterface;
use SP\Domain\Core\Exceptions\FileException;
use SP\Modules\Web\Controllers\SimpleControllerBase;
use SP\Modules\Web\Mvc\Controller\SimpleControllerHelper;
use Throwable;

use function SP\__u;

/**
 * Class XmlExportController
 */
final class XmlExportController extends SimpleControllerBase
{
    /**
     * @throws SessionTimeout
     * @throws SPException
     * @throws UnauthorizedPageException
     */
    public function __construct(
        SimpleControllerHelper            $simpleControllerHelper,
        private readonly XmlExportService $xmlExportService,
        private readonly XmlVerifyService $xmlVerifyService,
        private readonly PathsContext     $pathsContext,
        private readonly DirectoryHandlerFactoryInterface $directoryHandlerFactory,
        private readonly ArchiveHandlerFactoryInterface $archiveHandlerFactory
    ) {
        parent::__construct($simpleControllerHelper);

        $this->checks();
        $this->checkAccess(AclActionsInterface::CONFIG_BACKUP);
    }

    /**
     * @return ActionResponse
     * @throws ServiceException
     * @throws ImportException
     * @throws FileException
     */
    #[Action(ResponseType::JSON)]
    public function xmlExportAction(): ActionResponse
    {
        $exportPassword = $this->request->analyzeEncrypted('exportPwd');
        $exportPasswordR = $this->request->analyzeEncrypted('exportPwdR');

        if (($exportPassword ?? '') !== '' && $exportPassword !== $exportPasswordR) {
            return ActionResponse::error(__u('Passwords do not match'), ['code' => 'EXPORT_PASSWORD_MISMATCH']);
        }

        $this->eventDispatcher->notify(
            'run.export.start',
            new Event($this, EventMessage::build(__u('sysPass XML export')))
        );

        Session::close();

        $this->xmlExportService->export(
            $this->directoryHandlerFactory->create($this->pathsContext[Path::BACKUP]),
            $exportPassword,
            function (string $file) use ($exportPassword): void {
                $this->verifyAndCompress($file, $exportPassword);
            }
        );

        try {
            $this->eventDispatcher->notify(
                'run.export.end',
                new Event($this, EventMessage::build(__u('Export process finished')))
            );
        } catch (Throwable) {
            // A failed observer cannot undo publication.
            error_log('Unable to record export completion');
        }

        return ActionResponse::ok(__u('Export process finished'));
    }

    private function verifyAndCompress(string $file, ?string $exportPassword): void
    {
        $verifyResult = $this->xmlVerifyService->verify($file, $exportPassword);

        $nodes = $verifyResult->getNodes();

        $this->eventDispatcher->notify(
            'run.export.verify',
            new Event(
                $this,
                EventMessage::build(__u('Verification of exported data finished'))
                            ->addDetail(__u('Version'), $verifyResult->getVersion())
                            ->addDetail(__u('Encrypted'), $verifyResult->isEncrypted() ? __u('Yes') : __u('No'))
                            ->addDetail(__u('Accounts'), $nodes['Account'])
                            ->addDetail(__u('Clients'), $nodes['Client'])
                            ->addDetail(__u('Categories'), $nodes['Category'])
                            ->addDetail(__u('Tags'), $nodes['Tag'])
            )
        );

        // Create the XML archive after verifying the export integrity
        $archive = $this->archiveHandlerFactory->create($file);
        $archive->compressFile($file);
    }
}
