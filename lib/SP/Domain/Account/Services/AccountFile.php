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

namespace SP\Domain\Account\Services;

use SP\Domain\Account\Dtos\FileDto;
use SP\Domain\Account\Models\File as FileModel;
use SP\Domain\Account\Ports\AccountFileRepository;
use SP\Domain\Account\Ports\AccountFileService;
use SP\Domain\Account\Ports\AccountFilterBuilder;
use SP\Domain\Common\Services\Service;
use SP\Domain\Common\Services\ServiceException;
use SP\Domain\Config\Ports\ConfigFileService;
use SP\Domain\Core\Context\Context;
use SP\Domain\Core\Dtos\ItemSearchDto;
use SP\Domain\Core\Events\EventDispatcherInterface;
use SP\Domain\Core\Exceptions\ConstraintException;
use SP\Domain\Core\Exceptions\InvalidImageException;
use SP\Domain\Core\Exceptions\QueryException;
use SP\Domain\Core\Exceptions\SPException;
use SP\Domain\Image\Ports\ImageService;
use SP\Domain\Core\Exceptions\NoSuchItemException;
use SP\Domain\Database\Dtos\QueryResult;
use SP\Domain\Database\Exceptions\TransactionCommittedException;
use SP\Domain\File\Ports\FileSystemService;

use function SP\__u;

/**
 * Class AccountFile
 */
final class AccountFile extends Service implements AccountFileService
{

    public function __construct(
        ConfigFileService $config,
        EventDispatcherInterface $eventDispatcher,
        Context $context,
        private readonly AccountFileRepository $accountFileRepository,
        private readonly ImageService $imageUtil,
        private readonly FileSystemService $fileSystem,
        private readonly AccountFilterBuilder $accountFilter
    ) {
        parent::__construct($config, $eventDispatcher, $context);
    }

    /**
     * Creates an item
     *
     * @param FileModel $file
     *
     * @return int
     * @throws ConstraintException
     * @throws InvalidImageException
     * @throws QueryException
     */
    public function create(FileModel $file): int
    {
        if ($this->fileSystem->isImage($file->getType())) {
            $file->setThumb($this->imageUtil->createThumbnail($file->getContent()));
        } else {
            $file->setThumb('no_thumb');
        }

        return $this->accountFileRepository->create($file);
    }

    /**
     * @inheritDoc
     * @throws NoSuchItemException
     * @throws SPException
     */
    public function getById(int $id): FileDto
    {
        $data = $this->accountFileRepository->getById($id);

        if ($data->getNumRows() === 0) {
            throw new NoSuchItemException(__u('File not found'));
        }

        return FileDto::fromResult($data, FileModel::class);
    }

    /**
     * @inheritDoc
     * @throws NoSuchItemException
     * @throws SPException
     */
    public function getAccountIdById(int $id): int
    {
        $data = $this->accountFileRepository->getAccountIdById($id);

        if ($data->getNumRows() === 0) {
            throw new NoSuchItemException(__u('File not found'));
        }

        return (int)$data->getData(FileModel::class)->getAccountId();
    }

    /**
     * Deletes each distinct file ID in one transaction and returns the number deleted.
     *
     * @param int[] $ids
     *
     * @return int
     * @throws ConstraintException
     * @throws QueryException
     * @throws ServiceException
     */
    public function deleteByIdBatch(array $ids): int
    {
        $ids = array_values(array_unique($ids));

        if ($ids === []) {
            return 0;
        }

        $verifiedCount = null;
        try {
            return $this->accountFileRepository->transactionAware(function () use ($ids, &$verifiedCount): int {
                try {
                    $count = $this->accountFileRepository->deleteByIdBatch($ids);
                } catch (TransactionCommittedException $error) {
                    // This batch is still in progress when a query observer throws.
                    throw new ServiceException(__u('Error while deleting the files'), previous: $error);
                }

                if ($count !== count($ids)) {
                    throw new ServiceException(
                        __u('Error while deleting the files'),
                        SPException::WARNING
                    );
                }

                $verifiedCount = $count;
                return $count;
            }, $this);
        } catch (TransactionCommittedException $error) {
            if ($verifiedCount === null) {
                throw $error;
            }

            return $verifiedCount;
        }
    }

    /**
     * Deletes an item
     *
     * @param int $id
     *
     * @return AccountFileService
     * @throws ConstraintException
     * @throws QueryException
     * @throws NoSuchItemException
     */
    public function delete(int $id): AccountFileService
    {
        if (!$this->accountFileRepository->delete($id)) {
            throw new NoSuchItemException(__u('File not found'));
        }

        return $this;
    }

    /**
     * Searches for items by a given filter
     *
     * @param ItemSearchDto $searchData
     *
     * @return QueryResult
     */
    public function search(ItemSearchDto $searchData): QueryResult
    {
        return $this->accountFileRepository->search($searchData, $this->accountFilter);
    }

    /**
     * Returns the item for given id
     *
     * @param int $id
     * @return FileModel[]
     * @throws ConstraintException
     * @throws QueryException
     * @throws SPException
     */
    public function getByAccountId(int $id): array
    {
        return $this->accountFileRepository->getByAccountId($id)->getDataAsArray();
    }
}
