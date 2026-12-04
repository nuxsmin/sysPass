<?php

declare(strict_types=1);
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

namespace SP\Tests\Domain\Account\Services;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use SP\Domain\Account\Dtos\FileDto;
use SP\Domain\Account\Models\File;
use SP\Domain\Account\Ports\AccountFileRepository;
use SP\Domain\Account\Ports\AccountFilterBuilder;
use SP\Domain\Account\Services\AccountFile;
use SP\Domain\Common\Services\ServiceException;
use SP\Domain\Core\Exceptions\ConstraintException;
use SP\Domain\Core\Exceptions\InvalidImageException;
use SP\Domain\Core\Exceptions\QueryException;
use SP\Domain\Core\Exceptions\SPException;
use SP\Domain\Image\Ports\ImageService;
use SP\Domain\Core\Exceptions\NoSuchItemException;
use SP\Domain\Database\Dtos\QueryResult;
use SP\Domain\Database\Exceptions\TransactionCommittedException;
use SP\Tests\Generators\FileDataGenerator;
use SP\Tests\Generators\ItemSearchDataGenerator;
use SP\Tests\UnitaryTestCase;

/**
 * Class AccountFileServiceTest
 *
 */
#[Group('unitary')]
class AccountFileTest extends UnitaryTestCase
{

    private MockObject|AccountFileRepository $accountFileRepository;
    private ImageService|MockObject $imageUtil;
    private AccountFilterBuilder|MockObject $accountFilter;
    private AccountFile                      $accountFile;

    /**
     * @throws InvalidImageException
     * @throws QueryException
     * @throws ConstraintException
     */
    #[Test]
    public function testCreate(): void
    {
        $fileData = File::buildFromSimpleModel(FileDataGenerator::factory()->buildFileData())
            ->mutate(['type' => 'text/plain']);

        $this->imageUtil
            ->expects(self::never())
            ->method('createThumbnail');

        $this->accountFileRepository
            ->expects(self::once())
            ->method('create')
            ->with($fileData);

        $this->accountFile->create($fileData);
    }

    /**
     * @throws InvalidImageException
     * @throws QueryException
     * @throws ConstraintException
     */
    #[Test]
    public function testCreateWithThumbnail(): void
    {
        $fileData = File::buildFromSimpleModel(FileDataGenerator::factory()->buildFileData())
            ->mutate(['type' => 'image/png']);

        $this->accountFileRepository
            ->expects(self::once())
            ->method('create')
            ->with($fileData);

        $this->imageUtil
            ->expects(self::once())
            ->method('createThumbnail')
            ->with($fileData->getContent())
            ->willReturn(self::$faker->paragraph());

        $this->accountFile->create($fileData);
    }

    /**
     * @throws NoSuchItemException
     * @throws ConstraintException
     * @throws SPException
     * @throws QueryException
     */
    #[Test]
    public function testGetById(): void
    {
        $fileData = File::buildFromSimpleModel(FileDataGenerator::factory()->buildFileExtData());

        $queryResult = new QueryResult([$fileData]);

        $this->accountFileRepository
            ->expects(self::once())
            ->method('getById')
            ->with($fileData->getId())
            ->willReturn($queryResult);

        $out = $this->accountFile->getById($fileData->getId());

        $this->assertEquals(FileDto::fromModel($fileData), $out);
    }

    /**
     * @throws ConstraintException
     * @throws QueryException
     * @throws ServiceException
     */
    #[Test]
    public function testDeleteByIdBatch(): void
    {
        $ids = [101, 102, 101];
        $this->accountFileRepository
            ->expects(self::once())
            ->method('transactionAware')
            ->willReturnCallback(static fn(callable $delete): int => $delete());

        $this->accountFileRepository
            ->expects(self::once())
            ->method('deleteByIdBatch')
            ->with([101, 102])
            ->willReturn(2);

        $out = $this->accountFile->deleteByIdBatch($ids);

        self::assertSame(2, $out);
    }

    /**
     * @throws ConstraintException
     * @throws QueryException
     * @throws ServiceException
     */
    #[Test]
    public function testDeleteByIdBatchWithMissingUpdates(): void
    {
        $ids = [101, 102];
        $this->accountFileRepository
            ->expects(self::once())
            ->method('transactionAware')
            ->willReturnCallback(static fn(callable $delete): int => $delete());

        $this->accountFileRepository
            ->expects(self::once())
            ->method('deleteByIdBatch')
            ->with($ids)
            ->willReturn(1);

        $this->expectException(ServiceException::class);
        $this->expectExceptionMessage('Error while deleting the files');

        $this->accountFile->deleteByIdBatch($ids);
    }

    #[Test]
    public function batchDeleteReportsTheCommittedCountIfTheCompletionObserverFails(): void
    {
        $this->accountFileRepository
            ->expects(self::once())
            ->method('transactionAware')
            ->willReturnCallback(static function (callable $delete): never {
                $delete();
                throw new TransactionCommittedException('Synthetic transaction observer failure');
            });
        $this->accountFileRepository
            ->expects(self::once())
            ->method('deleteByIdBatch')
            ->with([101])
            ->willReturn(1);

        self::assertSame(1, $this->accountFile->deleteByIdBatch([101, 101]));
    }

    /**
     * @throws ConstraintException
     * @throws NoSuchItemException
     * @throws QueryException
     */
    #[Test]
    public function testDelete(): void
    {
        $id = self::$faker->randomNumber();

        $this->accountFileRepository
            ->expects(self::once())
            ->method('delete')
            ->with($id)
            ->willReturn(true);

        $this->accountFile->delete($id);
    }

    /**
     * @throws ConstraintException
     * @throws NoSuchItemException
     * @throws QueryException
     */
    #[Test]
    public function testDeleteWithMissingFile(): void
    {
        $id = self::$faker->randomNumber();

        $this->accountFileRepository
            ->expects(self::once())
            ->method('delete')
            ->with($id)
            ->willReturn(false);

        $this->expectException(NoSuchItemException::class);
        $this->expectExceptionMessage('File not found');

        $this->accountFile->delete($id);
    }

    #[Test]
    public function testSearch(): void
    {
        $files = array_map(
            static fn() => File::buildFromSimpleModel(FileDataGenerator::factory()->buildFileExtData()),
            range(0, 4)
        );
        $itemSearchData = ItemSearchDataGenerator::factory()->buildItemSearchData();

        $this->accountFileRepository
            ->expects(self::once())
            ->method('search')
            ->with($itemSearchData, $this->accountFilter)
            ->willReturn(new QueryResult($files));

        $out = $this->accountFile->search($itemSearchData);

        $this->assertEquals($files, $out->getDataAsArray());
    }

    #[Test]
    public function getAccountIdByIdReturnsTheOwnerAccountOfTheFile(): void
    {
        $file = File::buildFromSimpleModel(FileDataGenerator::factory()->buildFileData())
            ->mutate(['id' => 10, 'accountId' => 77]);

        $this->accountFileRepository
            ->expects(self::once())
            ->method('getAccountIdById')
            ->with(10)
            ->willReturn(new QueryResult([$file]));

        self::assertSame(77, $this->accountFile->getAccountIdById(10));
    }

    #[Test]
    public function getAccountIdByIdThrowsWhenTheFileDoesNotExist(): void
    {
        $this->accountFileRepository
            ->expects(self::once())
            ->method('getAccountIdById')
            ->with(10)
            ->willReturn(new QueryResult([]));

        $this->expectException(NoSuchItemException::class);
        $this->expectExceptionMessage('File not found');

        $this->accountFile->getAccountIdById(10);
    }

    /**
     * @throws ConstraintException
     * @throws QueryException
     * @throws SPException
     */
    #[Test]
    public function testGetByAccountId(): void
    {
        $fileData = File::buildFromSimpleModel(FileDataGenerator::factory()->buildFileData());

        $queryResult = new QueryResult([$fileData]);

        $this->accountFileRepository
            ->expects(self::once())
            ->method('getByAccountId')
            ->with($fileData->getId())
            ->willReturn($queryResult);

        $out = $this->accountFile->getByAccountId($fileData->getId());

        $this->assertEquals([$fileData], $out);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->accountFileRepository = $this->createMock(AccountFileRepository::class);
        $this->imageUtil = $this->createMock(ImageService::class);
        $this->accountFilter = $this->createMock(AccountFilterBuilder::class);

        $this->accountFile =
            new AccountFile(
                $this->config,
                $this->eventDispatcherStub,
                $this->context,
                $this->accountFileRepository,
                $this->imageUtil,
                $this->fileSystem,
                $this->accountFilter
            );
    }
}
