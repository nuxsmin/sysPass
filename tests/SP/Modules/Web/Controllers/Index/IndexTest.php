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

namespace SP\Tests\Modules\Web\Controllers\Index;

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
 * Characterisation tests for the Index web area.
 */
#[Group('integration')]
final class IndexTest extends IntegrationTestCase
{
    private ?string $siteThemeMode = null;

    protected function getConfigData(): array
    {
        return parent::getConfigData() + ['getSiteThemeMode' => $this->siteThemeMode];
    }

    #[Test]
    #[BodyChecker('outputCheckerIndex')]
    public function index(): void
    {
        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('get', 'index.php', ['r' => 'index/index'])
        );

        IntegrationTestCase::runApp($container);
    }

    #[Test]
    #[BodyChecker('outputCheckerDarkIndex')]
    public function indexWithSavedDarkAppearance(): void
    {
        $this->siteThemeMode = 'light';
        $user = $this->getUserDataDto()->mutate(['preferences' => new UserPreferences(['themeMode' => 'dark'])]);
        $context = $this->createConfiguredStub(SessionContext::class, [
            'getUserData' => $user,
            'isLoggedIn' => true,
            'getAuthCompleted' => true,
            'getUserProfile' => $this->getUserProfile(),
        ]);
        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('get', 'index.php', ['r' => 'index/index']),
            [Context::class => $context]
        );

        IntegrationTestCase::runApp($container);
    }

    #[Test]
    #[BodyChecker('outputCheckerDarkIndex')]
    public function indexInheritsTheSiteAppearance(): void
    {
        $this->siteThemeMode = 'dark';
        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('get', 'index.php', ['r' => 'index/index'])
        );

        IntegrationTestCase::runApp($container);
    }

    private function outputCheckerDarkIndex(string $output): void
    {
        $crawler = new Crawler($output);
        self::assertCount(1, $crawler->filterXPath('//body[@data-theme="dark"]'));
        self::assertCount(1, $crawler->filterXPath(
            '//meta[@name="theme-color" and @content="#131B2B" and @media="all"]'
        ));
    }

    private function outputCheckerIndex(string $output): void
    {
        self::assertStringContainsString('<body', $output);
        self::assertStringContainsString('id="content"', $output);
        self::assertStringContainsString('data-theme="light"', $output);
        self::assertStringContainsString('sp-app', $output);
        self::assertStringContainsString('favicon.svg', $output);
        self::assertStringContainsString('icon-180.png', $output);
        self::assertStringContainsString('manifest.webmanifest', $output);
        $crawler = new Crawler($output);
        self::assertCount(1, $crawler->filterXPath(
            '//meta[@name="theme-color" and @content="#FFFFFF" and @media="all"]'
        ));
        self::assertStringContainsString('sp-header-primary', $output);
        self::assertStringContainsString('syspass-horizontal-reversed.svg', $output);
        self::assertStringContainsString('syspass-symbol-reversed.svg', $output);
        self::assertStringNotContainsString('mdl-color--indigo-400', $output);
        self::assertStringNotContainsString('logo_full_nobg_outline', $output);
        self::assertStringNotContainsString('logo_icon.png', $output);
        self::assertStringContainsString('sp-color-text--error', $output);
        self::assertStringContainsString('<span>HTTP</span>', $output);
        self::assertStringNotContainsString('mdl-color-text--red-900', $output);
        self::assertStringNotContainsString('mdl-color-text--teal-500', $output);
        self::assertStringNotContainsString('mdl-color-text--amber-200', $output);
    }
}
