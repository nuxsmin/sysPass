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

declare(strict_types=1);

namespace SP\Tests\Domain\Import\Services;

use DOMDocument;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\MockObject\Exception;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Rule\InvokedCount;
use RuntimeException;
use SP\Domain\Account\Dtos\AccountCreateDto;
use SP\Domain\Account\Ports\AccountService;
use SP\Domain\Category\Models\Category;
use SP\Domain\Category\Ports\CategoryService;
use SP\Domain\Client\Models\Client;
use SP\Domain\Client\Ports\ClientService;
use SP\Domain\Config\Ports\ConfigService;
use SP\Domain\Core\Crypt\Crypt;
use SP\Domain\Core\Crypt\CryptInterface;
use SP\Domain\Core\Exceptions\CryptException;
use SP\Domain\Core\Exceptions\NoSuchItemException;
use SP\Domain\Crypt\Adapters\HashServiceAdapter;
use SP\Domain\Crypt\Services\Hash;
use SP\Domain\Import\Dtos\ImportParamsDto;
use SP\Domain\Import\Services\ImportException;
use SP\Domain\Import\Services\ImportHelper;
use SP\Domain\Import\Services\SyspassImport;
use SP\Domain\Tag\Exceptions\TagException;
use SP\Domain\Tag\Models\Tag;
use SP\Domain\Tag\Ports\TagService;
use SP\Tests\UnitaryTestCase;

/**
 * Class SyspassImportTest
 *
 */
#[Group('unitary')]
class SyspassImportTest extends UnitaryTestCase
{

    private const SYSPASS_FILE = RESOURCE_PATH . DIRECTORY_SEPARATOR . 'import' . DIRECTORY_SEPARATOR .
                                 'data_syspass.xml';

    private const SYSPASS_ENCRYPTED_FILE = RESOURCE_PATH . DIRECTORY_SEPARATOR . 'import' . DIRECTORY_SEPARATOR .
                                           'data_syspass_encrypted.xml';

    private AccountService|MockObject  $accountService;
    private MockObject|CategoryService $categoryService;
    private ClientService|MockObject   $clientService;
    private TagService|MockObject      $tagService;
    private CryptInterface|MockObject  $crypt;
    private SyspassImport              $sysPassImport;
    private ConfigService|MockObject   $configService;

    /**
     * @throws ImportException
     * @throws Exception
     */
    #[Test]
    public function testDoImportWithNoMasterPassword()
    {
        $importParamsDto = $this->createStub(ImportParamsDto::class);
        $importParamsDto->method('getDefaultUser')->willReturn(100);
        $importParamsDto->method('getDefaultGroup')->willReturn(200);

        $this->clientService
            ->expects(self::exactly(4))
            ->method('getByName')
            ->with(...self::withConsecutive(['Apple'], ['CSV Client 1'], ['Google'], ['KK']))
            ->willThrowException(NoSuchItemException::error('test'));

        $this->clientService
            ->expects(self::exactly(4))
            ->method('create')
            ->with(self::callback(static fn(Client $client) => !empty($client->getName())))
            ->willReturn(1001, 1002, 1003, 1004);

        $this->categoryService
            ->expects(self::exactly(5))
            ->method('getByName')
            ->with(...self::withConsecutive(['CSV Category 1'], ['Linux'], ['SSH'], ['Test'], ['Web']))
            ->willThrowException(NoSuchItemException::error('test'));

        $this->categoryService
            ->expects(self::exactly(5))
            ->method('create')
            ->with(
                self::callback(
                    static fn(Category $category) => !empty($category->getName()) &&
                                                     empty($category->getDescription())
                )
            )
            ->willReturn(2001, 2002, 2003, 2004, 2005);

        $this->tagService
            ->expects(self::exactly(7))
            ->method('getByName')
            ->with(
                ...self::withConsecutive(['Apache'], ['Debian'], ['JBoss'], ['MySQL'], ['server'], ['SSH'], ['www'])
            )
            ->willThrowException(NoSuchItemException::error('test'));

        $this->tagService
            ->expects(self::exactly(7))
            ->method('create')
            ->with(self::callback(static fn(Tag $tag) => !empty($tag->getName())))
            ->willReturn(3001, 3002, 3003, 3004, 3005, 3006, 3007);

        $this->crypt
            ->expects(self::never())
            ->method('decrypt');

        $this->accountService->expects(self::never())->method('create');
        $this->expectException(ImportException::class);
        $this->expectExceptionMessage('Invalid or missing master password');
        $this->sysPassImport->doImport($importParamsDto);
    }

    /**
     * @param InvokedCount $accountCounter
     * @param AccountCreateDto $dto
     * @return bool
     */
    protected function getCommonAccountMatcher(InvokedCount $accountCounter, AccountCreateDto $dto): bool
    {
        $tagsCount = count(array_filter($dto->tags ?? [], static fn($value) => is_int($value)));

        return match ($accountCounter->numberOfInvocations()) {
            1 => $tagsCount === 3
                 && $dto->name === 'Google'
                 && $dto->login === 'admin'
                 && $dto->url === 'https://google.com'
                 && empty($dto->notes),
            2 => $tagsCount === 3
                 && $dto->name === 'Google'
                 && $dto->login === 'admin'
                 && $dto->url === 'https://google.com'
                 && $dto->notes === 'blablacar',
            3 => $tagsCount === 0
                 && $dto->name === 'Test CSV 1'
                 && $dto->login === 'csv_login1'
                 && $dto->url === 'http://test.me'
                 && $dto->notes === 'CSV Notes',
            4 => $tagsCount === 0
                 && $dto->name === 'Test CSV 2'
                 && $dto->login === 'csv_login2'
                 && $dto->url === 'http://linux.org'
                 && str_starts_with($dto->notes, 'CSV Notes 2'),
            5 => $tagsCount === 0
                 && $dto->name === 'Test CSV 3'
                 && $dto->login === 'csv_login2'
                 && $dto->url === 'http://apple.com'
                 && $dto->notes === 'CSV Notes 3',
        };
    }

    /**
     * @throws ImportException
     * @throws Exception
     */
    #[Test]
    public function testDoImportWithMasterPassword()
    {
        $importParamsDto = $this->createMock(ImportParamsDto::class);
        $importParamsDto->method('getDefaultUser')->willReturn(100);
        $importParamsDto->method('getDefaultGroup')->willReturn(200);
        $importParamsDto->expects(self::atLeast(7))
                        ->method('getMasterPassword')
                        ->willReturn('a_password');

        $this->clientService
            ->expects(self::exactly(4))
            ->method('getByName')
            ->with(...self::withConsecutive(['Apple'], ['CSV Client 1'], ['Google'], ['KK']))
            ->willThrowException(NoSuchItemException::error('test'));

        $this->clientService
            ->expects(self::exactly(4))
            ->method('create')
            ->with(self::callback(static fn(Client $client) => !empty($client->getName())))
            ->willReturn(...range(1001, 1004));

        $this->categoryService
            ->expects(self::exactly(5))
            ->method('getByName')
            ->with(...self::withConsecutive(['CSV Category 1'], ['Linux'], ['SSH'], ['Test'], ['Web']))
            ->willThrowException(NoSuchItemException::error('test'));

        $this->categoryService
            ->expects(self::exactly(5))
            ->method('create')
            ->with(
                self::callback(
                    static fn(Category $category) => !empty($category->getName()) &&
                                                     empty($category->getDescription())
                )
            )
            ->willReturn(...range(2001, 2005));

        $this->tagService
            ->expects(self::exactly(7))
            ->method('getByName')
            ->with(
                ...self::withConsecutive(['Apache'], ['Debian'], ['JBoss'], ['MySQL'], ['server'], ['SSH'], ['www'])
            )
            ->willThrowException(NoSuchItemException::error('test'));

        $this->tagService
            ->expects(self::exactly(7))
            ->method('create')
            ->with(self::callback(static fn(Tag $tag) => !empty($tag->getName())))
            ->willReturn(...range(3001, 3007));

        $this->configService
            ->expects(self::once())
            ->method('getByParam')
            ->with('masterPwd')
            ->willReturn(password_hash('a_password', PASSWORD_BCRYPT));

        $this->crypt
            ->expects(self::exactly(5))
            ->method('decrypt')
            ->with(self::anything(), self::anything(), 'a_password')
            ->willReturn('super_secret');

        $accountCounter = new InvokedCount(5);

        $this->accountService
            ->expects($accountCounter)
            ->method('create')
            ->with(
                self::callback(function (AccountCreateDto $dto) use ($accountCounter) {
                    return $dto->clientId > 0
                           && $dto->categoryId > 0
                           && $dto->userId === 100
                           && $dto->userGroupId === 200
                           && $dto->pass === 'super_secret'
                           && empty($dto->key)
                           && $this->getCommonAccountMatcher($accountCounter, $dto);
                })
            );

        $out = $this->sysPassImport->doImport($importParamsDto);

        $this->assertEquals(5, $out->getCounter());
    }

    /**
     * @throws ImportException
     * @throws Exception
     */
    #[Test]
    public function testDoImportWithItemsByName()
    {
        $importParamsDto = $this->createStub(ImportParamsDto::class);
        $importParamsDto->method('getDefaultUser')->willReturn(100);
        $importParamsDto->method('getDefaultGroup')->willReturn(200);
        $importParamsDto->method('getMasterPassword')->willReturn('synthetic master');
        $this->configService->method('getByParam')->with('masterPwd')
            ->willReturn(Hash::hashMasterKey('synthetic master'));


        $this->clientService
            ->expects(self::exactly(4))
            ->method('getByName')
            ->with(...self::withConsecutive(['Apple'], ['CSV Client 1'], ['Google'], ['KK']))
            ->willReturn(...array_map(static fn(int $id) => new Client(['id' => $id]), range(1001, 1004)));

        $this->clientService
            ->expects(self::never())
            ->method('create');

        $this->categoryService
            ->expects(self::exactly(5))
            ->method('getByName')
            ->with(...self::withConsecutive(['CSV Category 1'], ['Linux'], ['SSH'], ['Test'], ['Web']))
            ->willReturn(
                ...array_map(static fn(int $id) => new Category(['id' => $id]), range(2001, 2005))
            );

        $this->categoryService
            ->expects(self::never())
            ->method('create');

        $this->tagService
            ->expects(self::exactly(7))
            ->method('getByName')
            ->with(
                ...self::withConsecutive(['Apache'], ['Debian'], ['JBoss'], ['MySQL'], ['server'], ['SSH'], ['www'])
            )
            ->willReturn(...array_map(static fn(int $id) => new Tag(['id' => $id]), range(3001, 3007)));

        $this->tagService
            ->expects(self::never())
            ->method('create');

        $this->crypt
            ->expects(self::exactly(5))
            ->method('decrypt')
            ->willReturn('synthetic credential');

        $accountCounter = new InvokedCount(5);

        $this->accountService
            ->expects($accountCounter)
            ->method('create')
            ->with(
                self::callback(function (AccountCreateDto $dto) use ($accountCounter) {
                    return $dto->clientId > 0
                           && $dto->categoryId > 0
                           && $dto->userId === 100
                           && $dto->userGroupId === 200
                           && !empty($dto->pass)
                        && $dto->key === ''
                           && $this->getCommonAccountMatcher($accountCounter, $dto);
                })
            );

        $out = $this->sysPassImport->doImport($importParamsDto);

        $this->assertEquals(5, $out->getCounter());
    }

    /**
     * @throws ImportException
     * @throws Exception
     */
    #[Test]
    public function testDoImportWithMasterPasswordAndNoConfigHash()
    {
        $importParamsDto = $this->createMock(ImportParamsDto::class);
        $importParamsDto->method('getDefaultUser')->willReturn(100);
        $importParamsDto->method('getDefaultGroup')->willReturn(200);
        $importParamsDto->expects(self::atLeastOnce())
                        ->method('getMasterPassword')
                        ->willReturn('a_password');

        $this->clientService
            ->expects(self::exactly(4))
            ->method('getByName')
            ->with(...self::withConsecutive(['Apple'], ['CSV Client 1'], ['Google'], ['KK']))
            ->willThrowException(NoSuchItemException::error('test'));

        $this->clientService
            ->expects(self::exactly(4))
            ->method('create')
            ->with(self::callback(static fn(Client $client) => !empty($client->getName())))
            ->willReturn(...range(1001, 1004));

        $this->categoryService
            ->expects(self::exactly(5))
            ->method('getByName')
            ->with(...self::withConsecutive(['CSV Category 1'], ['Linux'], ['SSH'], ['Test'], ['Web']))
            ->willThrowException(NoSuchItemException::error('test'));

        $this->categoryService
            ->expects(self::exactly(5))
            ->method('create')
            ->with(
                self::callback(
                    static fn(Category $category) => !empty($category->getName()) &&
                                                     empty($category->getDescription())
                )
            )
            ->willReturn(...range(2001, 2005));

        $this->tagService
            ->expects(self::exactly(7))
            ->method('getByName')
            ->with(
                ...self::withConsecutive(['Apache'], ['Debian'], ['JBoss'], ['MySQL'], ['server'], ['SSH'], ['www'])
            )
            ->willThrowException(NoSuchItemException::error('test'));

        $this->tagService
            ->expects(self::exactly(7))
            ->method('create')
            ->with(self::callback(static fn(Tag $tag) => !empty($tag->getName())))
            ->willReturn(...range(3001, 3007));

        $this->configService
            ->expects(self::once())
            ->method('getByParam')
            ->with('masterPwd')
            ->willThrowException(NoSuchItemException::error('test'));

        $this->crypt
            ->expects(self::never())
            ->method('decrypt');

        $this->accountService->expects(self::never())->method('create');
        $this->expectException(ImportException::class);
        $this->expectExceptionMessage('Invalid or missing master password');
        $this->sysPassImport->doImport($importParamsDto);
    }

    /**
     * @throws ImportException
     * @throws Exception
     */
    #[Test]
    #[TestWith([false], 'unexpected lookup failure')]
    #[TestWith([true], 'tag error other than not found')]
    public function testDoImportWithTagException(bool $domainError): void
    {
        $importParamsDto = $this->createStub(ImportParamsDto::class);
        $importParamsDto->method('getDefaultUser')->willReturn(100);
        $importParamsDto->method('getDefaultGroup')->willReturn(200);

        $this->clientService
            ->expects(self::exactly(4))
            ->method('getByName')
            ->with(...self::withConsecutive(['Apple'], ['CSV Client 1'], ['Google'], ['KK']))
            ->willReturn(...array_map(static fn(int $id) => new Client(['id' => $id]), range(1001, 1004)));

        $this->clientService
            ->expects(self::never())
            ->method('create');

        $this->categoryService
            ->expects(self::exactly(5))
            ->method('getByName')
            ->with(...self::withConsecutive(['CSV Category 1'], ['Linux'], ['SSH'], ['Test'], ['Web']))
            ->willReturn(
                ...array_map(static fn(int $id) => new Category(['id' => $id]), range(2001, 2005))
            );

        $this->categoryService
            ->expects(self::never())
            ->method('create');

        $this->tagService
            ->expects(self::once(1))
            ->method('getByName')
            ->with('Apache')
            ->willThrowException($domainError ? TagException::nameRequired() : new RuntimeException('test'));

        $this->tagService
            ->expects(self::never())
            ->method('create');

        $this->crypt
            ->expects(self::never())
            ->method('decrypt');

        $this->accountService
            ->expects(self::never())
            ->method('create');

        $this->expectException(ImportException::class);
        $this->expectExceptionCode($domainError ? TagException::NAME_REQUIRED : 0);
        $this->expectExceptionMessage($domainError ? 'A tag name is needed' : 'test');

        $this->sysPassImport->doImport($importParamsDto);
    }

    /**
     * @throws Exception
     */
    #[Test]
    public function testDoImportWithCategoryException()
    {
        $importParamsDto = $this->createStub(ImportParamsDto::class);
        $importParamsDto->method('getDefaultUser')->willReturn(100);
        $importParamsDto->method('getDefaultGroup')->willReturn(200);

        $this->clientService
            ->expects(self::never())
            ->method('getByName');

        $this->clientService
            ->expects(self::never())
            ->method('create');

        $this->categoryService
            ->expects(self::once())
            ->method('getByName')
            ->with('CSV Category 1')
            ->willThrowException(new RuntimeException('test'));

        $this->categoryService
            ->expects(self::never())
            ->method('create');

        $this->tagService
            ->expects(self::never(1))
            ->method('getByName');

        $this->tagService
            ->expects(self::never())
            ->method('create');

        $this->crypt
            ->expects(self::never())
            ->method('decrypt');

        $this->accountService
            ->expects(self::never())
            ->method('create');

        $this->expectException(ImportException::class);
        $this->expectExceptionMessage('test');

        $this->sysPassImport->doImport($importParamsDto);
    }

    /**
     * @throws Exception
     */
    #[Test]
    public function testDoImportWithClientException()
    {
        $importParamsDto = $this->createStub(ImportParamsDto::class);
        $importParamsDto->method('getDefaultUser')->willReturn(100);
        $importParamsDto->method('getDefaultGroup')->willReturn(200);

        $this->clientService
            ->expects(self::once())
            ->method('getByName')
            ->with('Apple')
            ->willThrowException(new RuntimeException('test'));

        $this->clientService
            ->expects(self::never())
            ->method('create');

        $this->categoryService
            ->expects(self::exactly(5))
            ->method('getByName')
            ->with(...self::withConsecutive(['CSV Category 1'], ['Linux'], ['SSH'], ['Test'], ['Web']))
            ->willReturn(
                ...array_map(static fn(int $id) => new Category(['id' => $id]), range(2001, 2005))
            );

        $this->categoryService
            ->expects(self::never())
            ->method('create');

        $this->tagService
            ->expects(self::never(1))
            ->method('getByName');

        $this->tagService
            ->expects(self::never())
            ->method('create');

        $this->crypt
            ->expects(self::never())
            ->method('decrypt');

        $this->accountService
            ->expects(self::never())
            ->method('create');

        $this->expectException(ImportException::class);
        $this->expectExceptionMessage('test');

        $this->sysPassImport->doImport($importParamsDto);
    }

    /**
     * @throws ImportException
     * @throws Exception
     */
    #[Test]
    #[TestWith([false], 'compact decrypted sections')]
    #[TestWith([true], 'formatted decrypted sections')]
    #[TestWith([false, '3211.22070201'], '3.2.11 base64-wrapped ciphertext')]
    #[TestWith([false, '3211.22070201', true], '3.2.11 unwrapped ciphertext')]
    #[TestWith([false, '400.0', true], 'current unwrapped ciphertext')]
    public function testDoImportWithEncryptedFile(
        bool $formatSections,
        ?string $version = null,
        bool $unwrapCiphertext = false
    ): void {
        $importHelper = new ImportHelper(
            $this->accountService,
            $this->categoryService,
            $this->clientService,
            $this->tagService,
            $this->configService
        );

        $document = new DOMDocument();
        $document->load(self::SYSPASS_ENCRYPTED_FILE, LIBXML_NOBLANKS);

        if ($version !== null) {
            $document->getElementsByTagName('Version')->item(0)->nodeValue = $version;
        }

        if ($unwrapCiphertext) {
            foreach ($document->getElementsByTagName('Data') as $node) {
                $node->nodeValue = base64_decode($node->nodeValue, true);
            }
        }

        $importParamsDto = $this->createStub(ImportParamsDto::class);
        $importParamsDto->method('getPassword')->willReturn('test_encrypt');
        $importParamsDto->method('getDefaultUser')->willReturn(100);
        $importParamsDto->method('getDefaultGroup')->willReturn(200);
        $importParamsDto->method('getMasterPassword')->willReturn('synthetic master');
        $this->configService->method('getByParam')->with('masterPwd')
            ->willReturn(Hash::hashMasterKey('synthetic master'));


        $this->clientService
            ->expects(self::exactly(3))
            ->method('getByName')
            ->with(...self::withConsecutive(['Amazon'], ['Apple'], ['Google']))
            ->willThrowException(NoSuchItemException::error('test'));

        $this->clientService
            ->expects(self::exactly(3))
            ->method('create')
            ->with(self::callback(static fn(Client $client) => !empty($client->getName())))
            ->willReturn(...range(1001, 1004));

        $this->categoryService
            ->expects(self::exactly(4))
            ->method('getByName')
            ->with(...self::withConsecutive(['AWS'], ['GCP'], ['SSH'], ['Web']))
            ->willThrowException(NoSuchItemException::error('test'));

        $this->categoryService
            ->expects(self::exactly(4))
            ->method('create')
            ->with(
                self::callback(
                    static fn(Category $category) => !empty($category->getName()) &&
                                                     empty($category->getDescription())
                )
            )
            ->willReturn(...range(2001, 2005));

        $this->tagService
            ->expects(self::exactly(6))
            ->method('getByName')
            ->with(
                ...self::withConsecutive(['Apache'], ['Email'], ['JBoss'], ['SaaS'], ['SSH'], ['Tomcat'])
            )
            ->willThrowException(NoSuchItemException::error('test'));

        $this->tagService
            ->expects(self::exactly(6))
            ->method('create')
            ->with(self::callback(static fn(Tag $tag) => !empty($tag->getName())))
            ->willReturn(...range(3001, 3007));

        $this->crypt
            ->expects(self::exactly(6))
            ->method('decrypt')
            ->willReturnCallback(static function (string $encrypted, string $key, string $password) use ($formatSections) {
                if ($password !== 'test_encrypt') {
                    return 'synthetic credential';
                }

                $section = (new Crypt())->decrypt($encrypted, $key, $password);

                if (!$formatSections) {
                    return $section;
                }

                $document = new DOMDocument();
                $document->formatOutput = true;
                self::assertTrue($document->loadXML($section, LIBXML_NOBLANKS));
                $formattedSection = $document->saveXML($document->documentElement);
                self::assertIsString($formattedSection);
                self::assertStringContainsString("\n  <", $formattedSection);

                return $formattedSection;
            });

        $accountCounter = new InvokedCount(2);

        $this->accountService
            ->expects($accountCounter)
            ->method('create')
            ->with(
                self::callback(function (AccountCreateDto $dto) use ($accountCounter) {
                    $tagsCount = count(array_filter($dto->tags ?? [], static fn($value) => is_int($value)));

                    $accountMatcher = match ($accountCounter->numberOfInvocations()) {
                        1 => $tagsCount === 1
                             && $dto->name === 'Amazon SES'
                             && $dto->login === 'admin'
                             && $dto->url === 'https://aws.amazon.com/'
                             && $dto->notes === 'Simple Email Service',
                        2 => $tagsCount === 1
                             && $dto->name === 'Google GCP'
                             && $dto->login === 'admin'
                             && $dto->url === 'https://cloud.google.com/'
                             && $dto->notes === 'Google Cloud'
                    };

                    return $dto->clientId > 0
                           && $dto->categoryId > 0
                           && $dto->userId === 100
                           && $dto->userGroupId === 200
                           && !empty($dto->pass)
                        && $dto->key === ''
                           && $accountMatcher;
                })
            );

        $sysPassImport = new SyspassImport(
            $this->config,
            $this->eventDispatcherStub,
            $this->context,
            $importHelper,
            $this->crypt,
            new HashServiceAdapter(),
            $document
        );

        $out = $sysPassImport->doImport($importParamsDto);

        $this->assertEquals(2, $out->getCounter());
    }

    #[Test]
    #[TestWith(['3211.22070201', true, 'source'], 'protected 3.2.11 with correct source password')]
    #[TestWith(['3211.22070201', true, 'source', false, 'not found'], 'protected 3.2.11 creates a missing source tag')]
    #[TestWith(['3211.22070201', true, 'source', false, 'null'], 'protected 3.2.11 creates a tag after a null lookup')]
    #[TestWith(['3211.22070201', true, 'destination'], 'protected 3.2.11 with destination password')]
    #[TestWith(['3211.22070201', true, null], 'protected 3.2.11 without source password')]
    #[TestWith(['3211.22070201', true, 'source', true], 'protected 3.2.11 aborts on a corrupt second credential')]
    #[TestWith(['3211.22070201', false, 'source'], '3.2.11 with accounts outside the encrypted section')]
    #[TestWith(['400.0', true, 'source'], 'protected current export keeps destination password validation')]
    public function testProtected3211ImportWithDifferentMasterPasswords(
        string $version,
        bool $protectAccounts,
        ?string $enteredPassword,
        bool $corruptSecondCredential = false,
        string $tagLookupResult = 'existing'
    ): void {
        $crypt = new Crypt();
        $sourcePassword = 'synthetic source master';
        $destinationPassword = 'synthetic destination master';
        $exportPassword = 'synthetic export password';
        $password = match ($enteredPassword) {
            'source' => $sourcePassword,
            'destination' => $destinationPassword,
            default => null,
        };
        $this->configService->method('getByParam')->with('masterPwd')
            ->willReturn(Hash::hashMasterKey($destinationPassword));
        $this->categoryService->method('getByName')->willReturn(new Category(['id' => 1]));
        $this->clientService->method('getByName')->willReturn(new Client(['id' => 1]));
        $destinationTagId = 99;
        $tagLookup = $this->tagService->expects(self::once())->method('getByName')->with('Imported tag');
        match ($tagLookupResult) {
            'not found' => $tagLookup->willThrowException(TagException::notFound()),
            'null' => $tagLookup->willReturn(null),
            default => $tagLookup->willReturn(new Tag(['id' => $destinationTagId])),
        };
        if ($tagLookupResult !== 'existing') {
            $this->tagService->expects(self::once())->method('create')
                ->with(self::callback(static fn(Tag $tag): bool => $tag->getName() === 'Imported tag'))
                ->willReturn($destinationTagId);
        } else {
            $this->tagService->expects(self::never())->method('create');
        }

        $document = new DOMDocument();
        $document->loadXML("<Root><Meta><Generator>sysPass</Generator><Version>$version</Version></Meta><Encrypted/></Root>");
        $sections = [
            '<Categories><Category id="1"><name>Category</name></Category></Categories>',
            '<Clients><Client id="1"><name>Client</name></Client></Clients>',
            '<Tags><Tag id="42"><name>Imported tag</name></Tag></Tags>',
        ];
        $accounts = '<Accounts>';
        $credentials = ['First' => 'synthetic credential one', 'Second' => 'synthetic credential two'];
        foreach ($credentials as $name => $credential) {
            $key = $crypt->makeSecuredKey($sourcePassword);
            $ciphertext = $crypt->encrypt($credential, $key, $sourcePassword);
            if ($corruptSecondCredential && $name === 'Second') {
                $ciphertext = 'invalid ciphertext';
            }
            $accounts .= "<Account><name>$name</name><clientId>1</clientId><categoryId>1</categoryId>"
                . "<pass>$ciphertext</pass><key>$key</key><tags><tag id=\"42\"/></tags></Account>";
        }
        $accounts .= '</Accounts>';

        if ($protectAccounts) {
            $sections[] = $accounts;
        } else {
            $fragment = $document->createDocumentFragment();
            $fragment->appendXML($accounts);
            $document->documentElement->appendChild($fragment);
        }

        $encrypted = $document->getElementsByTagName('Encrypted')->item(0);
        $encrypted->setAttribute('hash', Hash::hashKey($exportPassword));
        foreach ($sections as $section) {
            $key = $crypt->makeSecuredKey($exportPassword);
            $ciphertext = $crypt->encrypt($section, $key, $exportPassword);
            $data = $document->createElement('Data', $version === '3211.22070201' ? base64_encode($ciphertext) : $ciphertext);
            $data->setAttribute('key', $key);
            $encrypted->appendChild($data);
        }

        $params = $this->createStub(ImportParamsDto::class);
        $params->method('getDefaultUser')->willReturn(100);
        $params->method('getDefaultGroup')->willReturn(200);
        $params->method('getPassword')->willReturn($exportPassword);
        $params->method('getMasterPassword')->willReturn($password);
        $importer = new SyspassImport(
            $this->config,
            $this->eventDispatcherStub,
            $this->context,
            new ImportHelper($this->accountService, $this->categoryService, $this->clientService, $this->tagService, $this->configService),
            $crypt,
            new HashServiceAdapter(),
            $document
        );

        if ($version !== '3211.22070201' || !$protectAccounts || $enteredPassword !== 'source' || $corruptSecondCredential) {
            $this->accountService->expects(self::exactly($corruptSecondCredential ? 1 : 0))->method('create')
                ->willReturn(1);
            $this->expectException(ImportException::class);
            $this->expectExceptionMessage('Invalid or missing master password');
            $importer->doImport($params);
            return;
        }

        $created = [];
        $this->accountService->expects(self::exactly(2))->method('create')
            ->willReturnCallback(static function (AccountCreateDto $dto) use (&$created, $destinationTagId): int {
                self::assertSame('', $dto->key);
                self::assertSame([$destinationTagId], $dto->tags);
                $created[$dto->name] = $dto->pass;
                return count($created);
            });
        self::assertSame(2, $importer->doImport($params)->getCounter());
        self::assertTrue($credentials === $created, 'Both recovered credentials match the fixture');
    }

    /**
     * @throws ImportException
     * @throws Exception
     */
    #[Test]
    #[TestWith([false], 'decryption failure')]
    #[TestWith([true], 'malformed 3.2.11 base64 envelope')]
    public function testDoImportWithEncryptedFileAndCryptoException(bool $malformedLegacyEnvelope): void
    {
        $importHelper = new ImportHelper(
            $this->accountService,
            $this->categoryService,
            $this->clientService,
            $this->tagService,
            $this->configService
        );

        $document = new DOMDocument();
        $document->load(self::SYSPASS_ENCRYPTED_FILE, LIBXML_NOBLANKS);

        if ($malformedLegacyEnvelope) {
            $document->getElementsByTagName('Version')->item(0)->nodeValue = '3211.22070201';
            foreach ($document->getElementsByTagName('Data') as $node) {
                $node->nodeValue = '!' . $node->nodeValue;
            }
        }

        $importParamsDto = $this->createStub(ImportParamsDto::class);
        $importParamsDto->method('getPassword')->willReturn('test_encrypt');
        $importParamsDto->method('getDefaultUser')->willReturn(100);
        $importParamsDto->method('getDefaultGroup')->willReturn(200);

        $this->clientService
            ->expects(self::never())
            ->method('getByName');

        $this->clientService
            ->expects(self::never())
            ->method('create');

        $this->categoryService
            ->expects(self::never())
            ->method('getByName');

        $this->categoryService
            ->expects(self::never())
            ->method('create');

        $this->tagService
            ->expects(self::never())
            ->method('getByName');

        $this->tagService
            ->expects(self::never())
            ->method('create');

        $this->crypt
            ->expects(self::exactly(4))
            ->method('decrypt')
            ->with(self::anything(), self::anything(), 'test_encrypt')
            ->willReturnCallback(static function (string $ciphertext, string $key, string $password) use ($malformedLegacyEnvelope) {
                if ($malformedLegacyEnvelope) {
                    return (new Crypt())->decrypt($ciphertext, $key, $password);
                }

                throw CryptException::error('test');
            });

        $this->accountService
            ->expects(self::never())
            ->method('create');

        $sysPassImport = new SyspassImport(
            $this->config,
            $this->eventDispatcherStub,
            $this->context,
            $importHelper,
            $this->crypt,
            new HashServiceAdapter(),
            $document
        );

        $out = $sysPassImport->doImport($importParamsDto);

        $this->assertEquals(0, $out->getCounter());
    }

    /**
     * @throws ImportException
     * @throws Exception
     */
    #[Test]
    public function testDoImportWithAccountException()
    {
        $importParamsDto = $this->createStub(ImportParamsDto::class);
        $importParamsDto->method('getDefaultUser')->willReturn(100);
        $importParamsDto->method('getDefaultGroup')->willReturn(200);
        $importParamsDto->method('getMasterPassword')->willReturn('synthetic master');
        $this->configService->method('getByParam')->with('masterPwd')
            ->willReturn(Hash::hashMasterKey('synthetic master'));


        $this->clientService
            ->expects(self::exactly(4))
            ->method('getByName')
            ->with(...self::withConsecutive(['Apple'], ['CSV Client 1'], ['Google'], ['KK']))
            ->willThrowException(NoSuchItemException::error('test'));

        $this->clientService
            ->expects(self::exactly(4))
            ->method('create')
            ->with(self::callback(static fn(Client $client) => !empty($client->getName())))
            ->willReturn(1001, 1002, 1003, 1004);

        $this->categoryService
            ->expects(self::exactly(5))
            ->method('getByName')
            ->with(...self::withConsecutive(['CSV Category 1'], ['Linux'], ['SSH'], ['Test'], ['Web']))
            ->willThrowException(NoSuchItemException::error('test'));

        $this->categoryService
            ->expects(self::exactly(5))
            ->method('create')
            ->with(
                self::callback(
                    static fn(Category $category) => !empty($category->getName()) &&
                                                     empty($category->getDescription())
                )
            )
            ->willReturn(2001, 2002, 2003, 2004, 2005);

        $this->tagService
            ->expects(self::exactly(7))
            ->method('getByName')
            ->with(
                ...self::withConsecutive(['Apache'], ['Debian'], ['JBoss'], ['MySQL'], ['server'], ['SSH'], ['www'])
            )
            ->willThrowException(NoSuchItemException::error('test'));

        $this->tagService
            ->expects(self::exactly(7))
            ->method('create')
            ->with(self::callback(static fn(Tag $tag) => !empty($tag->getName())))
            ->willReturn(3001, 3002, 3003, 3004, 3005, 3006, 3007);

        $this->crypt
            ->expects(self::exactly(5))
            ->method('decrypt')
            ->willReturn('synthetic credential');

        $this->accountService
            ->expects(self::exactly(5))
            ->method('create')
            ->willThrowException(new RuntimeException('test'));

        $out = $this->sysPassImport->doImport($importParamsDto);

        $this->assertEquals(0, $out->getCounter());
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->accountService = $this->createMock(AccountService::class);
        $this->categoryService = $this->createMock(CategoryService::class);
        $this->clientService = $this->createMock(ClientService::class);
        $this->tagService = $this->createMock(TagService::class);
        $this->configService = $this->createMock(ConfigService::class);

        $importHelper = new ImportHelper(
            $this->accountService,
            $this->categoryService,
            $this->clientService,
            $this->tagService,
            $this->configService
        );

        $this->crypt = $this->createMock(CryptInterface::class);

        $document = new DOMDocument();
        $document->load(self::SYSPASS_FILE, LIBXML_NOBLANKS);

        $this->sysPassImport = new SyspassImport(
            $this->config,
            $this->eventDispatcherStub,
            $this->context,
            $importHelper,
            $this->crypt,
            new HashServiceAdapter(),
            $document
        );
    }
}
