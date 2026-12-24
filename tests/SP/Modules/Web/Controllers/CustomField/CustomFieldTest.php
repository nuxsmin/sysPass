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

namespace SP\Modules\Web\Controllers\CustomField;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\Exception;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use SP\Domain\CustomField\Models\CustomFieldDefinition;
use SP\Domain\CustomField\Models\CustomFieldDefinitionSearchResult;
use SP\Domain\CustomField\Models\CustomFieldType;
use SP\Domain\Database\Dtos\QueryResult;
use SP\Modules\Web\Presenters\Helpers\CustomFields;
use SP\Tests\BodyChecker;
use SP\Tests\Generators\CustomFieldDefinitionGenerator;
use SP\Tests\IntegrationTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Characterisation tests for the CustomField web area.
 */
#[Group('integration')]
class CustomFieldTest extends IntegrationTestCase
{
    private Crawler $rendered;

    public static function dialogLocales(): iterable
    {
        foreach (glob(dirname(__DIR__, 6) . '/app/locales/*/LC_MESSAGES/messages.po') as $catalog) {
            $locale = basename(dirname($catalog, 2));
            if ($locale !== 'en_US') {
                yield $locale => [$locale];
            }
        }
    }

    #[Test]
    #[DataProvider('dialogLocales')]
    #[RunInSeparateProcess]
    public function dialogMessagesAreLocalized(string $locale): void
    {
        if (setlocale(LC_ALL, 'es_ES.UTF-8', 'es_ES.utf8') === false) {
            self::markTestSkipped('A non-C locale is required for gettext');
        }
        putenv('LANGUAGE=' . $locale);
        bindtextdomain('messages', dirname(__DIR__, 6) . '/app/locales');
        bind_textdomain_codeset('messages', 'UTF-8');
        textdomain('messages');

        $typeLabels = [
            'hu_HU' => ['date' => 'Dátum'],
            'pt_BR' => ['date' => 'Data'],
            'ja_JP' => ['password' => 'パスワード'],
        ];
        foreach ($typeLabels[$locale] ?? [] as $key => $label) {
            self::assertSame($label, CustomFields::getTypeLabel($key, ''), $locale);
        }

        foreach ([
            'New Field', 'Edit Field', 'Close', 'Field name', 'Help Text', "Field's help", 'Required', 'Encrypted', 'Save',
            'Supported inputs require a value when editing an item in the selected module. Changing this switch alone leaves existing values unchanged.',
            'This setting controls encryption the next time a value is written in the selected module. Changing this switch alone keeps the storage format of existing values.',
            'The save could not be confirmed. Reopen the field and check its saved settings before trying again.',
        ] as $message) {
            self::assertNotSame($message, \SP\__($message), $locale . ' missing translation for ' . $message);
        }
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[BodyChecker('outputCheckerForm')]
    public function create()
    {
        $this->provideFieldTypes();
        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('get', 'index.php', ['r' => 'customField/create'])
        );

        IntegrationTestCase::runApp($container);
        $this->assertTypeOptions();
        $this->assertEditorActions('customField/saveCreate');
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[BodyChecker('outputCheckerDeleteMultiple')]
    public function deleteMultiple()
    {
        $this->databaseQueryResolver = fn($queryData) => new QueryResult(null, 3);

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest(
                'get',
                'index.php',
                ['r' => 'customField/delete', 'items' => [100, 200, 300]]
            )
        );

        IntegrationTestCase::runApp($container);
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[BodyChecker('outputCheckerDeleteSingle')]
    public function deleteSingle()
    {
        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('get', 'index.php', ['r' => 'customField/delete/100'])
        );

        IntegrationTestCase::runApp($container);
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[BodyChecker('outputCheckerForm')]
    public function edit()
    {
        $this->provideFieldTypes();
        $this->addDatabaseMapperResolver(
            CustomFieldDefinition::class,
            new QueryResult([new CustomFieldDefinition(['id' => 100, 'name' => 'Reference', 'typeId' => 42, 'moduleId' => 1])])
        );

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('get', 'index.php', ['r' => 'customField/edit/100'])
        );

        IntegrationTestCase::runApp($container);
        $this->assertTypeOptions();
        self::assertCount(1, $this->rendered->filterXPath('//select[@name="type"]/option[@value="42" and @selected]'));
        $this->assertEditorActions('customField/saveEdit/100');
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[BodyChecker('outputCheckerSaveCreate')]
    public function saveCreate()
    {
        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest(
                'post',
                'index.php',
                ['r' => 'customField/saveCreate'],
                $this->buildFormData()
            )
        );

        IntegrationTestCase::runApp($container);
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[BodyChecker('outputCheckerSaveEdit')]
    public function saveEdit()
    {
        $this->addDatabaseMapperResolver(
            CustomFieldDefinition::class,
            new QueryResult([CustomFieldDefinitionGenerator::factory()->buildCustomFieldDefinition()])
        );

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest(
                'post',
                'index.php',
                ['r' => 'customField/saveEdit/100'],
                $this->buildFormData()
            )
        );

        IntegrationTestCase::runApp($container);
    }

    #[Test]
    #[BodyChecker('outputCheckerSearch')]
    public function searchReturnsLastRemainingPage(): void
    {
        $offsets = [];
        $this->databaseQueryResolver = function ($queryData) use (&$offsets): QueryResult {
            if ($queryData->getMapClassName() !== CustomFieldDefinitionSearchResult::class) {
                return $this->resolveDatabaseQuery($queryData);
            }
            $query = $queryData->getQuery();
            $offsets[] = $query->getOffset();
            self::assertSame('%Reference%', $query->getBindValues()['name']);
            return QueryResult::withTotalNumRows([], 10);
        };
        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest(
                'get',
                'index.php',
                ['r' => 'customField/search', 'search' => 'Reference', 'start' => 10, 'count' => 10]
            )
        );

        IntegrationTestCase::runApp($container);
        self::assertSame([10, 0], $offsets);
        $summary = $this->rendered->filterXPath('//span[contains(@class, "sp-pager__summary")]');
        self::assertSame('Results: 1–10 / 10', $summary->text());
        $pager = $this->rendered->filterXPath('//div[contains(@class, "sp-pager")]');
        self::assertSame('0', $pager->attr('data-field-start'));
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[BodyChecker('outputCheckerSearch')]
    public function search()
    {
        $this->addDatabaseMapperResolver(
            CustomFieldDefinitionSearchResult::class,
            QueryResult::withTotalNumRows(
                [
                    new CustomFieldDefinitionSearchResult([
                        'id' => 100, 'name' => 'Reference', 'moduleId' => 1,
                        'typeId' => 42, 'typeKey' => 'text', 'typeName' => 'Texto',
                    ]),
                    new CustomFieldDefinitionSearchResult([
                        'id' => 101, 'name' => 'Other', 'moduleId' => 1,
                        'typeId' => 43, 'typeKey' => 'custom', 'typeName' => '<b>Other</b>',
                    ]),
                ],
                2
            )
        );

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest(
                'get',
                'index.php',
                ['r' => 'customField/search', 'search' => 'test']
            )
        );

        IntegrationTestCase::runApp($container);
        self::assertSame('Text', $this->rendered->filterXPath('//tr[@data-item-id="100"]/td[@class="cell-data"][3]')->text());
        self::assertSame('<b>Other</b>', $this->rendered->filterXPath('//tr[@data-item-id="101"]/td[@class="cell-data"][3]')->text());
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[BodyChecker('outputCheckerForm')]
    public function view()
    {
        $this->addDatabaseMapperResolver(
            CustomFieldDefinition::class,
            new QueryResult([CustomFieldDefinitionGenerator::factory()->buildCustomFieldDefinition()])
        );

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('get', 'index.php', ['r' => 'customField/view/100'])
        );

        IntegrationTestCase::runApp($container);
    }

    private function buildFormData(): array
    {
        return [
            'name' => self::$faker->colorName(),
            'type' => self::$faker->numberBetween(1, 99),
            'module' => self::$faker->numberBetween(1, 99),
            'help' => self::$faker->text(),
            'required' => self::$faker->boolean(),
            'encrypted' => self::$faker->boolean(),
        ];
    }

    private function provideFieldTypes(): void
    {
        $this->addDatabaseMapperResolver(CustomFieldType::class, new QueryResult([
            new CustomFieldType(['id' => 42, 'name' => 'text', 'text' => 'Texto']),
            new CustomFieldType(['id' => 43, 'name' => 'custom', 'text' => '<b>Other</b>']),
            new CustomFieldType(['id' => 44, 'name' => 'password', 'text' => 'Clave']),
            new CustomFieldType(['id' => 45, 'name' => 'date', 'text' => 'Fecha']),
            new CustomFieldType(['id' => 46, 'name' => 'number', 'text' => 'Número']),
            new CustomFieldType(['id' => 47, 'name' => 'email', 'text' => 'Correo']),
            new CustomFieldType(['id' => 48, 'name' => 'telephone', 'text' => 'Teléfono']),
            new CustomFieldType(['id' => 49, 'name' => 'url', 'text' => 'Enlace']),
            new CustomFieldType(['id' => 50, 'name' => 'color', 'text' => 'Couleur']),
            new CustomFieldType(['id' => 51, 'name' => 'wiki', 'text' => 'Legacy wiki']),
            new CustomFieldType(['id' => 52, 'name' => 'textarea', 'text' => 'Área de Texto']),
        ]));
    }

    private function outputCheckerForm(string $output): void
    {
        $json = $this->decodeSuccessfulResponse($output);

        $crawler = new Crawler($json['data']['html']);
        $filter = $crawler->filterXPath('//div[@id="box-popup"]//form[@name="frmCustomFields"]//input[@name="name"]');

        self::assertCount(1, $filter);
        $this->rendered = $crawler;
    }

    private function assertEditorActions(string $route): void
    {
        $form = $this->rendered->filterXPath('//form[@id="frmCustomFields"]');
        self::assertSame($route, $form->attr('data-action-route'));

        $save = $form->filterXPath('.//button[@type="submit"]');
        self::assertCount(1, $save);
        self::assertSame('Save', $save->text());
        self::assertContains('sp-btn-primary', explode(' ', $save->attr('class')));

        $cancel = $form->filterXPath('.//button[@type="button" and normalize-space(.)="Cancel"]');
        self::assertCount(1, $cancel);
        $cancelClasses = explode(' ', $cancel->attr('class'));
        self::assertContains('btn-popup-close', $cancelClasses);
        self::assertContains('sp-btn-secondary', $cancelClasses);
    }

    private function assertTypeOptions(): void
    {
        $options = $this->rendered->filterXPath('//select[@name="type"]/option');
        self::assertSame([
            ['42', 'Text'], ['43', '<b>Other</b>'], ['44', 'Password'], ['45', 'Date'],
            ['46', 'Number'], ['47', 'Email'], ['48', 'Phone'], ['49', 'URL'],
            ['50', 'Color'], ['51', 'Wiki'], ['52', 'Text Area'],
        ], $options->extract(['value', '_text']));
    }

    private function outputCheckerDeleteMultiple(string $output): void
    {
        $this->assertSuccessDescription($output, 'Fields deleted');
    }

    private function outputCheckerDeleteSingle(string $output): void
    {
        $this->assertSuccessDescription($output, 'Field deleted');
    }

    private function outputCheckerSaveCreate(string $output): void
    {
        $this->assertSuccessDescription($output, 'Field added');
    }

    private function outputCheckerSaveEdit(string $output): void
    {
        $this->assertSuccessDescription($output, 'Field updated');
    }

    private function outputCheckerSearch(string $output): void
    {
        $json = $this->decodeSuccessfulResponse($output);

        self::assertStringContainsString('tblCustomFields', $json['data']['html']);
        $this->rendered = new Crawler($json['data']['html']);
    }

    private function assertSuccessDescription(string $output, string $description): void
    {
        $json = $this->decodeSuccessfulResponse($output);

        self::assertSame($description, $json['description']);
    }

    /**
     * Accepts both the legacy integer status and the ActionResponse status name.
     */
    private function decodeSuccessfulResponse(string $output): array
    {
        $json = json_decode($output, true);

        self::assertIsArray($json, $output);
        self::assertTrue(in_array($json['status'] ?? null, [0, 'OK'], true), $output);

        return $json;
    }
}
