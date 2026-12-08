<?php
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

declare(strict_types=1);

namespace SP\Tests\Modules\Web\Controllers\AccountFile;

use PHPUnit\Framework\Attributes\Group;
use Klein\Response;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\Exception;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use SP\Domain\Account\Models\File;
use SP\Domain\Account\Ports\AccountFileRepository;
use SP\Domain\Account\Ports\AccountFileService;
use SP\Domain\Account\Ports\AccountService;
use SP\Domain\Core\Events\Event;
use SP\Domain\Core\Events\EventDispatcherInterface;
use SP\Domain\Core\Exceptions\QueryException;
use SP\Tests\Generators\AccountDataGenerator;
use SP\Infrastructure\Database\QueryData;
use SP\Domain\Database\Dtos\QueryResult;
use SP\Tests\BodyChecker;
use SP\Tests\Generators\FileDataGenerator;
use SP\Tests\IntegrationTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Class AccountFileTest
 */
#[Group('integration')]
class AccountFileTest extends IntegrationTestCase
{
    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    public function deleteSingleFile()
    {
        $this->addDatabaseMapperResolver(
            File::class,
            new QueryResult([File::buildFromSimpleModel(FileDataGenerator::factory()->buildFileData())])
        );

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('post', 'index.php', ['r' => 'accountFile/delete/100']),
            $this->accessibleAccount()
        );

        IntegrationTestCase::runApp($container);

        $this->expectOutputString('{"status":"OK","description":"File deleted","data":null}');
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    public function deleteMultipleFiles()
    {
        $this->databaseQueryResolver = function (QueryData $queryData): QueryResult {
            /** @noinspection SqlWithoutWhere */
            if (str_starts_with($queryData->getQuery()->getStatement(), 'DELETE FROM `AccountFile`')) {
                return new QueryResult([], 3);
            }

            // Owner lookup used to authorize each file
            if ($queryData->getMapClassName() === File::class) {
                return new QueryResult([File::buildFromSimpleModel(FileDataGenerator::factory()->buildFileData())]);
            }

            return new QueryResult();
        };

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest(
                'post',
                'index.php',
                ['r' => 'accountFile/delete'],
                ['items' => [100, 200, 300]]
            ),
            $this->accessibleAccount()
        );

        IntegrationTestCase::runApp($container);

        $this->expectOutputString('{"status":"OK","description":"Files deleted","data":null}');
    }

    /**
     * @return void
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    public function downloadFile()
    {
        $fileData = FileDataGenerator::factory()->buildFileData();

        $this->addDatabaseMapperResolver(
            File::class,
            new QueryResult(
                [File::buildFromSimpleModel($fileData)]
            )
        );

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('get', 'index.php', ['r' => 'accountFile/download/100']),
            $this->accessibleAccount()
        );

        IntegrationTestCase::runApp($container);

        $this->expectOutputString($fileData['content']);
    }

    /**
     * @return void
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[BodyChecker('outputCheckerList')]
    public function listFiles()
    {
        $fileDataGenerator = FileDataGenerator::factory();

        $this->addDatabaseMapperResolver(
            File::class,
            new QueryResult(
                [
                    File::buildFromSimpleModel($fileDataGenerator->buildFileData()),
                    File::buildFromSimpleModel($fileDataGenerator->buildFileData())
                ]
            )
        );

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('get', 'index.php', ['r' => 'accountFile/list/100']),
            $this->accessibleAccount()
        );

        IntegrationTestCase::runApp($container);
    }

    #[Test]
    public function listFilesReturnsGenericHttpErrorWhenStorageFails(): void
    {
        $repository = $this->createMock(AccountFileRepository::class);
        $repository->expects(self::once())
            ->method('getByAccountId')
            ->with(100)
            ->willThrowException(QueryException::error('Synthetic attachment storage failure'));
        $container = $this->buildContainer(
            self::buildRequest('get', 'index.php', ['r' => 'accountFile/list/100', 'isAjax' => '1']),
            $this->accessibleAccount() + [AccountFileRepository::class => $repository]
        );
        $this->expectOutputString('Internal error');

        self::runApp($container);

        $response = $container->get(\Klein\Response::class);
        self::assertSame(500, $response->code());
        self::assertSame('Internal error', $response->body());
    }

    /**
     * @return void
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[BodyChecker('outputCheckerSearch')]
    public function search()
    {
        $fileDataGenerator = FileDataGenerator::factory();

        $this->addDatabaseMapperResolver(
            File::class,
            QueryResult::withTotalNumRows(
                [
                    File::buildFromSimpleModel($fileDataGenerator->buildFileData()),
                    File::buildFromSimpleModel($fileDataGenerator->buildFileData())
                ],
                2
            )
        );

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('get', 'index.php', ['r' => 'accountFile/search'])
        );

        IntegrationTestCase::runApp($container);
    }

    /**
     * @return void
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[BodyChecker('outputCheckerUpload')]
    public function upload()
    {
        $file = sprintf('%s.txt', self::$faker->filePath());

        file_put_contents($file, self::$faker->text());

        $files = [
            'inFile' => [
                'name' => self::$faker->name(),
                'tmp_name' => $file,
                'size' => filesize($file),
                'type' => 'text/plain'
            ]
        ];

        $accounts = $this->createStub(AccountService::class);
        $accounts->method('isVisible')->willReturn(true);
        $accounts->method('getByIdEnriched')->willReturn(
            AccountDataGenerator::factory()->buildAccountDataView()->mutate(['id' => 100])
        );
        $accounts->method('withUsers')->willReturnArgument(0);
        $accounts->method('withUserGroups')->willReturnArgument(0);
        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('post', 'index.php', ['r' => 'accountFile/upload/100'], [], $files),
            [AccountService::class => $accounts]
        );

        IntegrationTestCase::runApp($container);
    }

    #[Test]
    #[BodyChecker('outputCheckerUpload')]
    public function uploadEvaluatesTheSavedFileEvent(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'upload-test-');
        file_put_contents($file, 'synthetic file');
        $accounts = $this->createStub(AccountService::class);
        $accounts->method('isVisible')->willReturn(true);
        $accounts->method('getByIdEnriched')->willReturn(
            AccountDataGenerator::factory()->buildAccountDataView()->mutate(['id' => 100])
        );
        $accounts->method('withUsers')->willReturnArgument(0);
        $accounts->method('withUserGroups')->willReturnArgument(0);
        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->expects(self::once())->method('notify')
            ->with('upload.accountFile', self::isInstanceOf(Event::class))
            ->willReturnCallback(static function (string $name, Event $event): void {
                self::assertNotNull($event->getEventMessage());
            });
        try {
            $request = self::buildRequest('post', 'index.php', ['r' => 'accountFile/upload/100'], [], [
                'inFile' => ['name' => 'fixture.txt', 'tmp_name' => $file, 'size' => filesize($file), 'type' => 'text/plain']
            ]);
            $container = $this->buildContainer($request, [
                AccountService::class => $accounts,
                EventDispatcherInterface::class => $dispatcher,
            ]);
            self::runApp($container);
        } finally {
            unlink($file);
        }
    }

    #[Test]
    public function unsupportedUploadReturnsADisplayableValidationError(): void
    {
        $file = dirname(__DIR__, 5) . '/res/imgs/add.png';
        $request = self::buildRequest('post', 'index.php', ['r' => 'accountFile/upload/100'], [], [
            'inFile' => [
                'name' => 'add.png',
                'tmp_name' => $file,
                'size' => filesize($file),
                'type' => 'image/png',
            ],
        ]);
        $files = $this->createMock(AccountFileService::class);
        $files->expects(self::never())->method('create');
        $container = $this->buildContainer($request, $this->accessibleAccount() + [
            AccountFileService::class => $files,
        ]);

        $this->expectOutputString('{"status":"ERROR","description":"File type not allowed","data":null}');
        self::runApp($container);

        self::assertSame(200, $container->get(Response::class)->code());
    }

    /**
     * @return void
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[BodyChecker('outputCheckerView')]
    public function view()
    {
        $fileDataGenerator = FileDataGenerator::factory();

        $this->addDatabaseMapperResolver(
            File::class,
            new QueryResult([File::buildFromSimpleModel($fileDataGenerator->buildFileData())])
        );

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('get', 'index.php', ['r' => 'accountFile/view/100']),
            $this->accessibleAccount()
        );

        IntegrationTestCase::runApp($container);
    }

    /**
     * The account owning the files is visible and accessible for the user
     *
     * @return array<class-string, AccountService>
     * @throws Exception
     */
    private function accessibleAccount(): array
    {
        $accounts = $this->createStub(AccountService::class);
        $accounts->method('isVisible')->willReturn(true);
        $accounts->method('getByIdEnriched')->willReturn(
            AccountDataGenerator::factory()->buildAccountDataView()->mutate(['id' => 100])
        );
        $accounts->method('withUsers')->willReturnArgument(0);
        $accounts->method('withUserGroups')->willReturnArgument(0);

        return [AccountService::class => $accounts];
    }

    protected function getConfigData(): array
    {
        $configData = parent::getConfigData();
        $configData['isFilesEnabled'] = true;
        $configData['getFilesAllowedMime'] = ['text/plain'];
        $configData['getFilesAllowedSize'] = 1000;

        return $configData;
    }

    /**
     * @param string $output
     * @return void
     */

    private function outputCheckerUpload(string $output): void
    {
        $json = json_decode($output);

        self::assertEquals('OK', $json->status);
        self::assertEquals('File saved', $json->description);
    }

    /**
     * @param string $output
     * @return void
     */
    private function outputCheckerSearch(string $output): void
    {
        $crawler = new Crawler(json_decode($output, true, flags: JSON_THROW_ON_ERROR)['data']['html']);
        $filter = $crawler->filterXPath('//table/tbody//tr[string-length(@data-item-id) > 0]')
                          ->extract(['class']);

        self::assertCount(2, $filter);
        $downloadStatuses = $crawler->filterXPath(
            '//table/tbody//button[@data-onclick="file/download"]'
            . '/following-sibling::*[1][@data-file-download-status and @role="status" and @aria-atomic="true"]'
        );
        self::assertCount(2, $downloadStatuses);
        self::assertSame(['', ''], $downloadStatuses->each(static fn(Crawler $status): string => $status->text()));
    }

    /**
     * @param string $output
     * @return void
     */
    private function outputCheckerView(string $output): void
    {
        $decoded = json_decode($output, true);
        $html = is_array($decoded) && isset($decoded['data']['html'])
            ? $decoded['data']['html']
            : $output;

        $crawler = new Crawler($html);
        $filter = $crawler->filterXPath('//img|//div[@class="title"]')->count();

        self::assertEquals(2, $filter, $output);
    }

    #[Test]
    public function listFilesRendersAccessibleRowsFullLongFilenamesAndScopedActions(): void
    {
        $longName = 'very-long-production-database-credentials-and-recovery-bundle-export-'
            . str_repeat('segment-', 8)
            . '2026.pdf';

        $pdfFile = File::buildFromSimpleModel(
            FileDataGenerator::factory()->buildFileData()->mutate([
                'id' => 201,
                'accountId' => 100,
                'name' => $longName,
                'extension' => 'pdf',
                'thumb' => 'no_thumb',
                'size' => 1536,
            ])
        );

        $txtFile = File::buildFromSimpleModel(
            FileDataGenerator::factory()->buildFileData()->mutate([
                'id' => 202,
                'accountId' => 100,
                'name' => 'notes.txt',
                'extension' => 'txt',
                'thumb' => 'no_thumb',
                'size' => 512,
            ])
        );

        $this->addDatabaseMapperResolver(File::class, new QueryResult([$pdfFile, $txtFile]));

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('get', 'index.php', ['r' => 'accountFile/list/100', 'del' => 1]),
            $this->accessibleAccount()
        );

        ob_start();
        try {
            IntegrationTestCase::runApp($container);
        } finally {
            $output = (string)ob_get_clean();
        }

        $crawler = new Crawler($output);

        self::assertCount(1, $crawler->filterXPath('//div[@id="files-wrap"]/ul[@id="files-list"]'));
        $rows = $crawler->filterXPath('//div[@id="files-wrap"]/ul[@id="files-list"]/li[contains(@class, "sp-file-row")]');
        self::assertCount(2, $rows);

        $pdfRow = $rows->eq(0);
        self::assertSame($longName, trim($pdfRow->filterXPath('.//*[contains(@class, "sp-file-row__name")]')->text()));
        self::assertSame('1.5 KB', trim($pdfRow->filterXPath('.//*[contains(@class, "sp-file-row__size")]')->text()));
        self::assertCount(1, $pdfRow->filterXPath('.//*[contains(@class, "sp-file-row__media")]//*[local-name()="svg" and contains(@class, "bi-file-earmark")]'));
        self::assertCount(0, $pdfRow->filterXPath('.//button[@data-onclick="file/view"]'));
        $pdfDownloadBtn = $pdfRow->filterXPath('.//button[@type="button" and @data-onclick="file/download"]');
        self::assertCount(1, $pdfDownloadBtn);
        self::assertSame('Download File: ' . $longName, $pdfDownloadBtn->attr('aria-label'));
        $downloadStatus = $pdfRow->filterXPath(
            './/button[@data-onclick="file/download"]'
            . '/following-sibling::*[1][@data-file-download-status and @role="status" and @aria-atomic="true"]'
        );
        self::assertCount(1, $downloadStatus);
        self::assertSame('', $downloadStatus->text());
        self::assertCount(1, $pdfRow->filterXPath('.//button[@type="button" and @data-onclick="file/delete"]'));

        $txtRow = $rows->eq(1);
        self::assertSame('notes.txt', trim($txtRow->filterXPath('.//*[contains(@class, "sp-file-row__name")]')->text()));
        self::assertSame('512 B', trim($txtRow->filterXPath('.//*[contains(@class, "sp-file-row__size")]')->text()));
        self::assertCount(1, $txtRow->filterXPath('.//*[contains(@class, "sp-file-row__media")]//*[local-name()="svg" and contains(@class, "bi-file-earmark")]'));
        $txtViewBtn = $txtRow->filterXPath('.//button[@type="button" and @data-onclick="file/view"]');
        self::assertCount(1, $txtViewBtn);
        self::assertSame('View File: notes.txt', $txtViewBtn->attr('aria-label'));
        $txtDownloadBtn = $txtRow->filterXPath('.//button[@type="button" and @data-onclick="file/download"]');
        self::assertCount(1, $txtDownloadBtn);
        self::assertSame('Download File: notes.txt', $txtDownloadBtn->attr('aria-label'));
        self::assertCount(1, $txtRow->filterXPath('.//button[@type="button" and @data-onclick="file/delete"]'));

        $imgFile = File::buildFromSimpleModel(
            FileDataGenerator::factory()->buildFileData()->mutate([
                'id' => 203,
                'accountId' => 100,
                'name' => 'diagram.png',
                'extension' => 'png',
                'thumb' => 'iVBORw0KGgo=',
                'size' => 2048,
            ])
        );

        $this->addDatabaseMapperResolver(File::class, new QueryResult([$imgFile]));
        $readOnlyContainer = $this->buildContainer(
            IntegrationTestCase::buildRequest('get', 'index.php', ['r' => 'accountFile/list/100', 'del' => 0]),
            $this->accessibleAccount()
        );

        ob_start();
        try {
            IntegrationTestCase::runApp($readOnlyContainer);
        } finally {
            $readOnlyOutput = (string)ob_get_clean();
        }

        $readOnlyCrawler = new Crawler($readOnlyOutput);
        $imgRow = $readOnlyCrawler->filterXPath('//ul[@id="files-list"]/li[contains(@class, "sp-file-row")]')->eq(0);
        self::assertCount(1, $imgRow->filterXPath('.//*[contains(@class, "sp-file-row__media")]//img[contains(@class, "sp-file-row__thumb") and @alt=""]'));
        self::assertCount(1, $imgRow->filterXPath('.//button[contains(@class, "sp-file-row__media") and @data-onclick="file/view"]'));
        self::assertSame('2 KB', trim($imgRow->filterXPath('.//*[contains(@class, "sp-file-row__size")]')->text()));
        self::assertCount(2, $imgRow->filterXPath('.//button[@type="button" and @data-onclick="file/view"]'));
        self::assertCount(1, $imgRow->filterXPath('.//button[@type="button" and @data-onclick="file/download"]'));
        self::assertCount(0, $imgRow->filterXPath('.//button[@data-onclick="file/delete"]'));
    }

    /**
     * @param string $output
     * @return void
     */
    private function outputCheckerList(string $output): void
    {
        $crawler = new Crawler($output);
        $list = $crawler->filterXPath('//div[@id="files-wrap"]/ul[@id="files-list"]');
        self::assertCount(1, $list);

        $rows = $crawler->filterXPath('//div[@id="files-wrap"]/ul[@id="files-list"]/li[contains(@class, "sp-file-row")]');
        self::assertCount(2, $rows);

        self::assertSame(
            $rows->count(),
            $crawler->filterXPath('//ul[@id="files-list"]//button[@type="button" and @data-onclick="file/download" and string-length(@aria-label) > 0]')->count()
        );
        self::assertCount(
            0,
            $crawler->filterXPath('//ul[@id="files-list"]//i[contains(@class, "btn-action")]')
        );
        self::assertCount(
            0,
            $crawler->filterXPath('//ul[@id="files-list"]//span[contains(@class, "btn-action")]')
        );
    }

    #[Test]
    public function viewImageRendersAccessiblePreviewDialogValidDataUriAndEscapedFilename(): void
    {
        $untrustedName = 'report "q1" <script>alert(1)</script> very-long-attachment-filename.png';
        $payload = 'PNG_SYNTHETIC_BYTES';

        $file = File::buildFromSimpleModel(
            FileDataGenerator::factory()->buildFileData()->mutate([
                'id' => 301,
                'accountId' => 100,
                'name' => $untrustedName,
                'type' => 'image/png',
                'extension' => 'png',
                'content' => $payload,
            ])
        );

        $this->addDatabaseMapperResolver(File::class, new QueryResult([$file]));

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('get', 'index.php', ['r' => 'accountFile/view/301']),
            $this->accessibleAccount()
        );

        ob_start();
        try {
            IntegrationTestCase::runApp($container);
        } finally {
            $output = (string)ob_get_clean();
        }

        $decoded = json_decode($output, true);
        self::assertIsArray($decoded);
        self::assertSame('OK', $decoded['status']);

        $html = $decoded['data']['html'] ?? '';
        self::assertStringNotContainsString('<script>', $html);
        self::assertStringNotContainsString("src=\"data:'", $html);

        $crawler = new Crawler($html);
        $dialog = $crawler->filterXPath('//div[@id="box-popup"]');
        self::assertCount(1, $dialog);
        self::assertSame('dialog', $dialog->attr('role'));
        self::assertSame('true', $dialog->attr('aria-modal'));
        self::assertSame('box-popup-title', $dialog->attr('aria-labelledby'));
        self::assertStringContainsString('sp-attachment-preview', (string)$dialog->attr('class'));
        self::assertStringContainsString('image', (string)$dialog->attr('class'));

        $title = $crawler->filterXPath('//div[@id="box-popup"]//div[@class="title" and @id="box-popup-title"]');
        self::assertCount(1, $title);
        self::assertSame($untrustedName, $title->text());

        $closeBtn = $crawler->filterXPath('//div[@id="box-popup"]//button[@type="button" and contains(@class, "btn-popup-close")]');
        self::assertCount(1, $closeBtn);
        self::assertSame('Close preview', $closeBtn->attr('aria-label'));
        self::assertSame('Close preview', $closeBtn->attr('title'));

        $img = $crawler->filterXPath('//div[@id="box-popup"]//img');
        self::assertCount(1, $img);
        self::assertSame($untrustedName, $img->attr('alt'));
        self::assertSame('data:image/png;base64,' . trim(chunk_split(base64_encode($payload))), trim((string)$img->attr('src')));
    }

    #[Test]
    public function viewTextRendersAccessiblePreviewDialogWithEscapedFilenameAndPreContent(): void
    {
        $untrustedName = 'notes <unsafe> "2026".txt';

        $file = File::buildFromSimpleModel(
            FileDataGenerator::factory()->buildFileData()->mutate([
                'id' => 302,
                'accountId' => 100,
                'name' => $untrustedName,
                'type' => 'text/plain',
                'extension' => 'txt',
                'content' => "Line 1 <ok>\nLine 2",
            ])
        );

        $this->addDatabaseMapperResolver(File::class, new QueryResult([$file]));

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('get', 'index.php', ['r' => 'accountFile/view/302']),
            $this->accessibleAccount()
        );

        ob_start();
        try {
            IntegrationTestCase::runApp($container);
        } finally {
            $output = (string)ob_get_clean();
        }

        $decoded = json_decode($output, true);
        self::assertIsArray($decoded);
        self::assertSame('OK', $decoded['status']);

        $html = $decoded['data']['html'] ?? '';
        self::assertStringNotContainsString('<unsafe>', $html);
        self::assertStringNotContainsString('<ok>', $html);

        $crawler = new Crawler($html);
        $dialog = $crawler->filterXPath('//div[@id="box-popup"]');
        self::assertCount(1, $dialog);
        self::assertSame('dialog', $dialog->attr('role'));
        self::assertSame('true', $dialog->attr('aria-modal'));
        self::assertSame('box-popup-title', $dialog->attr('aria-labelledby'));
        self::assertStringContainsString('sp-attachment-preview--text', (string)$dialog->attr('class'));

        $title = $crawler->filterXPath('//div[@id="box-popup"]//div[@class="title" and @id="box-popup-title"]');
        self::assertCount(1, $title);
        self::assertSame($untrustedName, $title->text());

        $closeBtn = $crawler->filterXPath('//div[@id="box-popup"]//button[@type="button" and contains(@class, "btn-popup-close")]');
        self::assertCount(1, $closeBtn);
        self::assertSame('Close preview', $closeBtn->attr('aria-label'));

        $pre = $crawler->filterXPath('//div[@id="box-popup"]//pre');
        self::assertCount(1, $pre);
        self::assertStringContainsString('Line 1 <ok>', $pre->text());
    }

    #[Test]
    public function viewUnsupportedMimeReturnsWarningWithoutPreviewHtml(): void
    {
        $file = File::buildFromSimpleModel(
            FileDataGenerator::factory()->buildFileData()->mutate([
                'id' => 303,
                'accountId' => 100,
                'name' => 'archive.zip',
                'type' => 'application/zip',
                'extension' => 'zip',
                'content' => 'PK...',
            ])
        );

        $this->addDatabaseMapperResolver(File::class, new QueryResult([$file]));

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('get', 'index.php', ['r' => 'accountFile/view/303']),
            $this->accessibleAccount()
        );

        ob_start();
        try {
            IntegrationTestCase::runApp($container);
        } finally {
            $output = (string)ob_get_clean();
        }

        $decoded = json_decode($output, true);
        self::assertIsArray($decoded);
        self::assertSame('WARNING', $decoded['status']);
        self::assertSame('File not supported for preview', $decoded['description']);
        self::assertNull($decoded['data']);
    }

    #[Test]
    public function viewUnavailableAttachmentReturnsErrorWithoutHtml(): void
    {
        $this->addDatabaseMapperResolver(File::class, new QueryResult([]));

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('get', 'index.php', ['r' => 'accountFile/view/999']),
            $this->accessibleAccount()
        );

        ob_start();
        try {
            IntegrationTestCase::runApp($container);
        } finally {
            $output = (string)ob_get_clean();
        }

        $decoded = json_decode($output, true);
        self::assertIsArray($decoded);
        self::assertSame('ERROR', $decoded['status']);
        self::assertSame('You don\'t have permission to access this account', $decoded['description']);
        self::assertNull($decoded['data']);
    }
}
