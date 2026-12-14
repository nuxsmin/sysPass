<?php
declare(strict_types=1);
/**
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

namespace SP\Domain\Export\Ports;

use Closure;
use SP\Domain\Common\Services\ServiceException;
use SP\Domain\File\Ports\DirectoryHandlerService;
use SP\Domain\Core\Exceptions\FileException;

/**
 * Interface XmlExportService
 */
interface XmlExportService
{
    /**
     * Export the accounts and related objects into a XML file
     *
     * @param DirectoryHandlerService $exportPath The path where to store the exported file
     * @param string|null $password The password to encrypt the exported data
     *
     * @param (Closure(string): void)|null $prepareArchive Verify and compress the staged XML into a tar.gz archive
     * @return string The published XML file or archive
     * @throws ServiceException
     * @throws FileException
     */
    public function export(
        DirectoryHandlerService $exportPath,
        ?string $password = null,
        ?Closure $prepareArchive = null
    ): string;
}
