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

namespace SP\Modules\Web\Controllers\Resource;

use SP\Core\Bootstrap\PathsContext;
use SP\Domain\Core\Acl\UnauthorizedActionException;
use SP\Domain\Core\Exceptions\SessionTimeout;
use SP\Domain\Core\Exceptions\SPException;
use SP\Domain\File\Ports\FileHandlerFactoryInterface;
use SP\Domain\File\Ports\FileSystemService;
use SP\Domain\Html\Ports\MinifyService;
use SP\Modules\Web\Controllers\SimpleControllerBase;
use SP\Modules\Web\Mvc\Controller\SimpleControllerHelper;

/**
 * Class ResourceBase
 */
abstract class ResourceBase extends SimpleControllerBase
{

    /**
     * @throws SessionTimeout
     * @throws UnauthorizedActionException
     */
    public function __construct(
        SimpleControllerHelper           $simpleControllerHelper,
        protected readonly MinifyService $minify,
        protected readonly PathsContext  $pathsContext,
        protected readonly FileHandlerFactoryInterface $fileHandlerFactory,
        protected readonly FileSystemService $fileSystem
    ) {
        parent::__construct($simpleControllerHelper);

        $key = $this->configData->getPasswordSalt();
        try {
            $this->request->verifySignature($key);
        } catch (SPException $e) {
            throw new UnauthorizedActionException(previous: $e);
        }
    }
}
