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

namespace SP\Domain\Export\Services;

use Closure;
use DOMDocument;
use DOMElement;
use DOMException;
use DOMNode;
use Exception;
use SP\Domain\Common\Providers\Version;
use SP\Domain\Common\Providers\XmlIntegrity;
use SP\Domain\Common\Services\Service;
use SP\Domain\Common\Services\ServiceException;
use SP\Domain\Config\Ports\ConfigDataInterface;
use SP\Domain\Config\Ports\ConfigFileService;
use SP\Domain\Core\AppInfoInterface;
use SP\Domain\Core\Context\Context;
use SP\Domain\Core\Crypt\CryptInterface;
use SP\Domain\Crypt\Ports\HashService;
use SP\Domain\Core\Events\EventDispatcherInterface;
use SP\Domain\Core\Exceptions\CheckException;
use SP\Domain\Core\PhpExtensionCheckerService;
use SP\Domain\Export\Dtos\BackupFile as BackupFileDto;
use SP\Domain\Export\Dtos\BackupType;
use SP\Domain\Export\Ports\XmlAccountExportService;
use SP\Domain\Export\Ports\XmlCategoryExportService;
use SP\Domain\Export\Ports\XmlClientExportService;
use SP\Domain\Export\Ports\XmlExportService;
use SP\Domain\Export\Ports\XmlTagExportService;
use SP\Domain\File\Ports\DirectoryHandlerService;

use function SP\__u;

/**
 * Class XmlExport
 */
final class XmlExport extends Service implements XmlExportService
{
    private ConfigDataInterface $configData;
    private DOMDocument $document;

    /**
     * @throws ServiceException
     */
    public function __construct(
        ConfigFileService $config,
        EventDispatcherInterface $eventDispatcher,
        Context $context,
        private readonly PhpExtensionCheckerService $extensionChecker,
        private readonly XmlClientExportService     $xmlClientExportService,
        private readonly XmlAccountExportService    $xmlAccountExportService,
        private readonly XmlCategoryExportService   $xmlCategoryExportService,
        private readonly XmlTagExportService        $xmlTagExportService,
        private readonly CryptInterface             $crypt,
        private readonly HashService                $hashService
    ) {
        parent::__construct($config, $eventDispatcher, $context);
    }

    /**
     * @throws ServiceException
     */
    private function createDocument(): void
    {
        try {
            $this->document = new DOMDocument('1.0', 'UTF-8');
            $this->document->formatOutput = true;
            $this->document->preserveWhiteSpace = false;

            $this->document->appendChild($this->document->createElement('Root'));
        } catch (Exception $e) {
            throw ServiceException::error($e->getMessage(), __FUNCTION__);
        }
    }

    /**
     * @inheritDoc
     * @throws CheckException
     */
    public function export(
        DirectoryHandlerService $exportPath,
        ?string $password = null,
        ?Closure $prepareArchive = null
    ): string {
        set_time_limit(0);

        $exportPath->checkOrCreate();
        $path = $exportPath->getPath();
        $stageDirectory = $path . DIRECTORY_SEPARATOR . '.syspass-export-' . bin2hex(random_bytes(16));
        $stageCreated = false;
        $lock = $this->acquireExportLock($path);

        try {
            $this->configData = $this->config->reload();
            $this->createDocument();
            $previousHash = $this->configData->getExportHash() ?? '';
            $previousArchive = new BackupFileDto(BackupType::export, $previousHash, $path, 'tar.gz');
            $hasWebArchive = $previousHash !== '' && ctype_alnum($previousHash) && is_file((string)$previousArchive);
            $replaceArchive = $prepareArchive !== null && $hasWebArchive;
            $hash = $replaceArchive ? $previousHash : bin2hex(random_bytes(20));
            $extension = $prepareArchive === null ? 'xml' : 'tar.gz';
            $stagedXml = new BackupFileDto(BackupType::export, $hash, $stageDirectory, 'xml');
            $candidate = (string)$stagedXml->withExtension($extension);
            $published = (string)$stagedXml->withPath($path)->withExtension($extension);

            $previousUmask = umask(0077);
            try {
                if (!@mkdir($stageDirectory, 0700)) {
                    throw ServiceException::error('Unable to create private export staging directory');
                }
                $stageCreated = true;
                $this->buildAndSaveXml((string)$stagedXml, $password);
                if ($prepareArchive !== null) {
                    $prepareArchive((string)$stagedXml);
                }
            } finally {
                umask($previousUmask);
            }

            $this->publishFile($candidate, $published);

            // Raw XML must not replace the reference to a published Web archive.
            if (!$hasWebArchive) {
                // A failed config save can have written the reference before its cache write failed.
                // Keep both complete artifacts in that case.
                $this->config->save($this->config->reload()->setExportHash($hash));
            }
            self::deleteExportFiles($path, $published, $hasWebArchive ? (string)$previousArchive : null);

            return $published;
        } finally {
            if ($stageCreated) {
                foreach (@scandir($stageDirectory) ?: [] as $name) {
                    if ($name !== '.' && $name !== '..') {
                        @unlink($stageDirectory . DIRECTORY_SEPARATOR . $name);
                    }
                }
                @rmdir($stageDirectory);
            }
            fclose($lock);
        }
    }

    private function publishFile(string $candidate, string $published): void
    {
        if (!is_file($candidate) || !@chmod($candidate, 0600)) {
            throw ServiceException::error('Unable to prepare export file for publication');
        }
        $identity = @lstat($candidate);
        if ($identity === false) {
            throw ServiceException::error('Unable to identify staged export file');
        }
        if (!@rename($candidate, $published)) {
            // A network filesystem can report a failed rename after moving the file.
            clearstatcache(true, $published);
            $result = @lstat($published);
            if ($result === false || $result['dev'] !== $identity['dev'] || $result['ino'] !== $identity['ino']) {
                throw ServiceException::error('Unable to publish export file');
            }
        }
    }

    /** @return resource */
    private function acquireExportLock(string $path)
    {
        $previousUmask = umask(0077);
        try {
            $lock = @fopen($path . DIRECTORY_SEPARATOR . '.syspass-export.lock', 'c+b');
        } finally {
            umask($previousUmask);
        }
        if ($lock === false) {
            throw ServiceException::error('Unable to open the export lock');
        }
        if (!flock($lock, LOCK_EX)) {
            fclose($lock);
            throw ServiceException::error('Unable to acquire the export lock');
        }
        return $lock;
    }

    private static function deleteExportFiles(string $path, string $published, ?string $webArchive): void
    {
        foreach (@scandir($path) ?: [] as $name) {
            $file = $path . DIRECTORY_SEPARATOR . $name;
            $isExport = fnmatch(AppInfoInterface::APP_NAME . '_export-*', $name)
                || fnmatch(AppInfoInterface::APP_NAME . '*.xml', $name);
            if ($isExport && $file !== $published && $file !== $webArchive) {
                @unlink($file);
            }
        }
    }

    /**
     * @throws ServiceException
     */
    private function buildAndSaveXml(string $file, ?string $password = null): void
    {
        $password = $password === '' ? null : $password;

        try {
            $this->appendMeta();
            $this->appendNode($this->xmlCategoryExportService->export(), $password);
            $this->appendNode($this->xmlClientExportService->export(), $password);
            $this->appendNode($this->xmlTagExportService->export(), $password);
            $this->appendNode($this->xmlAccountExportService->export(), $password);
            $this->appendHash($password);

            if (!$this->document->save($file)) {
                throw ServiceException::error(__u('Error while creating the XML file'));
            }
        } catch (ServiceException $e) {
            throw $e;
        } catch (Exception $e) {
            throw ServiceException::error(
                __u('Error while exporting'),
                __u('Please check out the event log for more details'),
                $e->getCode(),
                $e
            );
        }
    }

    /**
     * @throws ServiceException
     */
    private function appendMeta(): void
    {
        try {
            $userDto = $this->context->getUserData();

            $nodeUser = $this->document->createElement(
                'User',
                $this->document->createTextNode($userDto->login)->nodeValue
            );
            $nodeUser->setAttribute('id', (string)$userDto->id);

            $nodeUserGroup = $this->document->createElement(
                'Group',
                $this->document->createTextNode($userDto->userGroupName)->nodeValue
            );
            $nodeUserGroup->setAttribute('id', (string)$userDto->userGroupId);


            $nodeMeta = $this->document->createElement('Meta');
            $nodeMeta->append(
                $this->document->createElement('Generator', 'sysPass'),
                $this->document->createElement('Version', Version::getVersionStringNormalized()),
                $this->document->createElement('Time', (string)time()),
                $nodeUser,
                $nodeUserGroup
            );

            $this->document->documentElement->appendChild($nodeMeta);
        } catch (Exception $e) {
            throw ServiceException::error($e->getMessage(), __FUNCTION__);
        }
    }

    /**
     * @throws ServiceException
     */
    private function appendNode(DOMElement $node, ?string $password = null): void
    {
        try {
            $selfNode = $this->document->importNode($node, true);

            if ($password !== null) {
                $securedKey = $this->crypt->makeSecuredKey($password, false);
                $encrypted = $this->crypt->encrypt(
                    $this->document->saveXML($selfNode),
                    $securedKey->unlockKey($password)
                );

                $encryptedData = $this->document->createElement('Data', $encrypted);
                $encryptedData->setAttribute('key', $securedKey->saveToAsciiSafeString());

                $newNode = $this->getEncryptedNode($password);

                $newNode->appendChild($encryptedData);

                $this->document->documentElement->appendChild($newNode);
            } else {
                $this->document->documentElement->appendChild($selfNode);
            }
        } catch (Exception $e) {
            throw ServiceException::error($e->getMessage(), __FUNCTION__);
        }
    }

    /**
     * @param string $password
     * @return DOMElement|DOMNode|false|null
     * @throws DOMException
     */
    private function getEncryptedNode(string $password): DOMElement|null|false|DOMNode
    {
        $encryptedNode = $this->document->documentElement->getElementsByTagName('Encrypted');

        if ($encryptedNode->length === 0) {
            $node = $this->document->createElement('Encrypted');
            $node->setAttribute('hash', $this->hashService->hashKey($password));

            return $node;
        }

        return $encryptedNode->item(0);
    }

    /**
     * @throws ServiceException
     */
    private function appendHash(?string $password = null): void
    {
        try {
            $hash = XmlIntegrity::generateHash($this->document);
            $key = $password ?? sha1($this->configData->getPasswordSalt());

            $hashNode = $this->document->createElement('Hash', $hash);
            $hashNode->setAttribute('sign', $this->hashService->signMessage($hash, $key));

            $this->document
                ->documentElement
                ->getElementsByTagName('Meta')
                ->item(0)
                ->appendChild($hashNode);
        } catch (Exception $e) {
            throw ServiceException::error($e->getMessage(), __FUNCTION__);
        }
    }
}
