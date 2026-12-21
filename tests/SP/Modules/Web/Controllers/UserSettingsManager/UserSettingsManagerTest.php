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

namespace SP\Tests\Modules\Web\Controllers\UserSettingsManager;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use SP\Domain\Core\Context\Context;
use SP\Domain\Core\Context\SessionContext;
use SP\Domain\User\Models\UserPreferences;
use SP\Tests\BodyChecker;
use SP\Tests\IntegrationTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Characterisation tests for the UserSettingsManager web area.
 */
#[Group('integration')]
final class UserSettingsManagerTest extends IntegrationTestCase
{
    #[Test]
    #[BodyChecker('outputCheckerIndex')]
    public function index(): void
    {
        $this->loadSettings('userSettingsManager/index');
    }

    #[Test]
    #[BodyChecker('checkSettingsFragment')]
    public function indexFragment(): void
    {
        $this->loadSettings('userSettingsManager/indexFragment');
    }

    private function loadSettings(string $route): void
    {
        $user = $this->getUserDataDto()->mutate(['preferences' => new UserPreferences(['themeMode' => 'auto'])]);
        $context = $this->createConfiguredStub(SessionContext::class, [
            'getUserData' => $user,
            'isLoggedIn' => true,
            'getAuthCompleted' => true,
            'getUserProfile' => $this->getUserProfile(),
        ]);
        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('get', 'index.php', ['r' => $route, 'tab' => 'preferences']),
            [Context::class => $context]
        );

        IntegrationTestCase::runApp($container);
    }

    private function outputCheckerIndex(string $output): void
    {
        $crawler = new Crawler($output);
        self::assertCount(1, $crawler->filterXPath('//*[@id="content" and @data-page="user-settings"]/*[@data-sp-view="user-settings"]'));
        $this->checkPreferences($crawler);
    }

    private function checkSettingsFragment(string $output): void
    {
        $response = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('OK', $response['status']);
        self::assertSame(['renderedMarkup'], array_keys($response['data']));
        $markup = $response['data']['renderedMarkup'];
        self::assertStringNotContainsString('id="content"', $markup);
        $crawler = new Crawler('<main>' . $markup . '</main>');
        self::assertCount(1, $crawler->filterXPath('//main/*[@data-sp-view="user-settings" and last()=1]'));
        self::assertSame('User preferences', $crawler->filterXPath('//main/*')->attr('data-screen-title'));
        $this->checkPreferences($crawler);
    }

    private function checkPreferences(Crawler $crawler): void
    {

        self::assertCount(1, $crawler->filterXPath(
            '//div[@data-tab-set]//div[@role="tabpanel"]//form[@id="frmPreferences"'
            . ' and @data-onsubmit="user/saveSettings" and @data-action-route="userSettingsGeneral/save"'
            . ' and @data-appearance-save="themeMode"]'
        ));
        self::assertCount(1, $crawler->filterXPath('//button[@form="frmPreferences"]'));
        self::assertCount(0, $crawler->filterXPath('//form[@data-totp-management]'));
        $themeOption = $crawler->filterXPath('//select[@id="sel-usertheme"]/option[@value="material-blue"]');
        self::assertCount(1, $themeOption);
        self::assertSame('Material Blue', trim($themeOption->text()));
        $appearance = $crawler->filterXPath('//select[@name="themeMode"]');
        self::assertCount(1, $appearance);
        self::assertCount(4, $appearance->filterXPath('//option'));
        self::assertCount(1, $appearance->filterXPath('//option[@value=""]'));
        self::assertCount(1, $appearance->filterXPath('//option[@value="auto" and @selected]'));
    }
}
