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

namespace Controllers\ConfigManager;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\Exception;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use SP\Domain\User\Models\ProfileData;
use SP\Modules\Web\Presenters\ConfigManagerPresenter;
use SP\Tests\BodyChecker;
use SP\Tests\IntegrationTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Class IndexControllerTest
 */
#[Group('integration')]
class IndexControllerTest extends IntegrationTestCase
{
    #[Test]
    #[RunInSeparateProcess]
    public function temporaryPasswordWarningIsRenderedInSpanish(): void
    {
        if (setlocale(LC_ALL, 'es_ES.UTF-8', 'es_ES.utf8') === false) {
            self::markTestSkipped('Spanish locale is not installed');
        }
        putenv('LANGUAGE=es_ES');
        bindtextdomain('messages', dirname(__DIR__, 6) . '/app/locales');
        bind_textdomain_codeset('messages', 'UTF-8');
        textdomain('messages');
        $container = $this->buildContainer(self::buildRequest('get', 'index.php', ['r' => 'configManager/index']));
        $html = $container->get(ConfigManagerPresenter::class)->getEncryption()->render();
        self::assertSame(
            'Copie ahora esta contraseña temporal. No se mostrará de nuevo.',
            (new Crawler($html))->filterXPath('//*[@id="frmTempMasterPass"]')->attr('data-key-hint')
        );
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[BodyChecker('outputCheckerIndex')]
    public function index()
    {
        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('get', 'index.php', ['r' => 'configManager/index'])
        );

        IntegrationTestCase::runApp($container);
    }

    protected function getUserProfile(): ProfileData
    {
        return new ProfileData(
            [
                'configGeneral' => true,
                'configEncryption' => true,
                'configBackup' => true,
                'configImport' => true,
                'mgmPublicLinks' => true
            ]
        );
    }

    /**
     * @param string $output
     * @return void
     */
    private function outputCheckerIndex(string $output): void
    {
        $crawler = new Crawler($output);

        $tabs = $crawler->filterXPath('//div[starts-with(@id, \'tabs-\')]');

        self::assertCount(9, $tabs);

        $forms = $crawler->filterXPath('//div[starts-with(@id, \'tabs-\')]//form')->extract(['id']);

        self::assertCount(8, $forms);

        foreach (['frmConfig', 'frmAccounts', 'frmWiki', 'frmLdap', 'frmMail', 'frmTempMasterPass', 'frmExport', 'fileUploadForm'] as $formId) {
            self::assertContains($formId, $forms);
        }
        self::assertNotContains('frmCrypt', $forms);
        self::assertStringNotContainsString('configEncryption/save"', $output);
        self::assertStringContainsString('sp:crypt:update-master-password', $output);
    }
}
