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

namespace SP\Tests\Modules\Web\Controllers\UserSettingsGeneral;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use SP\Domain\Core\Context\Context;
use SP\Domain\Core\Context\SessionContext;
use SP\Domain\Core\Exceptions\QueryException;
use SP\Domain\User\Dtos\UserDto;
use SP\Domain\User\Models\UserPreferences;
use SP\Domain\User\Ports\UserService;
use SP\Tests\BodyChecker;
use SP\Tests\IntegrationTestCase;

/**
 * Characterisation tests for the UserSettingsGeneral web area.
 */
#[Group('integration')]
final class UserSettingsGeneralTest extends IntegrationTestCase
{
    private ?string $siteThemeMode = null;

    protected function getConfigData(): array
    {
        return parent::getConfigData() + ['getSiteThemeMode' => $this->siteThemeMode];
    }

    #[Test]
    #[BodyChecker('outputCheckerSave')]
    public function save(): void
    {
        $userService = $this->createMock(UserService::class);
        $userService->expects(self::once())->method('patchPreferencesById')
            ->with(
                self::isInt(),
                self::callback(static fn(array $changes): bool => $changes['themeMode'] === 'auto'
                    && $changes['theme'] === 'material-blue')
            )
            ->willReturn(new UserPreferences(['theme' => 'material-blue', 'themeMode' => 'auto']));

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest(
                'post',
                'index.php',
                ['r' => 'userSettingsGeneral/save'],
                [
                    'userlang' => 'en_US',
                    'usertheme' => 'material-blue',
                    'themeMode' => 'auto',
                    'resultsperpage' => 12,
                    'account_link' => 1,
                    'sort_views' => 1,
                    'top_navbar' => 1,
                    'optional_actions' => 1,
                    'resultsascards' => 1,
                    'check_notifications' => 1,
                    'show_account_search_filters' => 1,
                ]
            ),
            [UserService::class => $userService]
        );

        IntegrationTestCase::runApp($container);
    }

    #[Test]
    #[BodyChecker('outputCheckerSave')]
    public function saveWithEmptyThemeStoresNull(): void
    {
        $persistedPreferences = null;

        $userService = $this->createMock(UserService::class);
        $userService->expects(self::once())
                    ->method('patchPreferencesById')
                    ->willReturnCallback(
                        static function (int $userId, array $changes) use (&$persistedPreferences): UserPreferences {
                            return $persistedPreferences = new UserPreferences($changes);
                        }
                    );

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest(
                'post',
                'index.php',
                ['r' => 'userSettingsGeneral/save'],
                [
                    'userlang' => 'en_US',
                    'usertheme' => '',
                    'resultsperpage' => 12,
                    'account_link' => 1,
                    'sort_views' => 1,
                    'top_navbar' => 1,
                    'optional_actions' => 1,
                    'resultsascards' => 1,
                    'check_notifications' => 1,
                    'show_account_search_filters' => 1,
                ]
            ),
            [UserService::class => $userService]
        );

        IntegrationTestCase::runApp($container);

        self::assertInstanceOf(UserPreferences::class, $persistedPreferences);
        self::assertNull($persistedPreferences->toArray()['theme']);
    }

    #[Test]
    public function saveAcceptsCheckedBrowserCheckbox(): void
    {
        $saved = null;
        $service = $this->createMock(UserService::class);
        $service->expects(self::once())->method('patchPreferencesById')
            ->willReturnCallback(static function (int $id, array $changes) use (&$saved): UserPreferences {
                return $saved = new UserPreferences($changes);
            });
        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('post', 'index.php', ['r' => 'userSettingsGeneral/save'], [
                'userlang' => 'en_US', 'usertheme' => 'material-blue', 'resultsperpage' => 12,
                'account_link' => 'on',
            ]),
            [UserService::class => $service]
        );
        IntegrationTestCase::runApp($container);
        self::assertInstanceOf(UserPreferences::class, $saved);
        self::assertTrue($saved->isAccountLink());
    }

    #[Test]
    #[BodyChecker('outputCheckerSave')]
    public function savesOnlyAppearanceAndUpdatesTheSession(): void
    {
        $preferences = new UserPreferences([
            'lang' => 'en_US',
            'theme' => 'material-blue',
            'themeMode' => 'light',
            'resultsPerPage' => 24,
            'accountLink' => true,
        ]);
        $user = $this->getUserDataDto()->mutate(['preferences' => $preferences]);
        $expectedPreferences = $preferences->mutate(['themeMode' => 'dark']);
        $context = $this->createMock(SessionContext::class);
        $context->method('getUserData')->willReturn($user);
        $context->method('isLoggedIn')->willReturn(true);
        $context->method('getAuthCompleted')->willReturn(true);
        $context->method('getUserProfile')->willReturn($this->getUserProfile());
        $context->expects(self::once())->method('setUserData')->with(
            self::callback(static fn(UserDto $updated): bool => $updated->preferences == $expectedPreferences)
        );

        $service = $this->createMock(UserService::class);
        $service->expects(self::once())->method('patchPreferencesById')
            ->with($user->id, ['themeMode' => 'dark'])->willReturn($expectedPreferences);
        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('post', 'index.php', ['r' => 'userSettingsGeneral/save'], [
                'appearanceOnly' => '1', 'themeMode' => 'dark', 'resultsperpage' => '12',
            ]),
            [Context::class => $context, UserService::class => $service]
        );

        IntegrationTestCase::runApp($container);
    }

    #[Test]
    #[BodyChecker('outputCheckerSave')]
    public function preservesSavedModeWhenTheGeneralFormOmitsIt(): void
    {
        $user = $this->getUserDataDto()->mutate(['preferences' => new UserPreferences(['themeMode' => 'auto'])]);
        $context = $this->createConfiguredStub(SessionContext::class, [
            'getUserData' => $user,
            'isLoggedIn' => true,
            'getAuthCompleted' => true,
            'getUserProfile' => $this->getUserProfile(),
        ]);
        $service = $this->createMock(UserService::class);
        $service->expects(self::once())->method('patchPreferencesById')->with(
            $user->id,
            self::callback(
                static fn(array $changes): bool => !array_key_exists('themeMode', $changes)
                    && $changes['resultsPerPage'] === 24
            )
        )->willReturn(new UserPreferences(['themeMode' => 'auto', 'resultsPerPage' => 24]));
        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('post', 'index.php', ['r' => 'userSettingsGeneral/save'], [
                'resultsperpage' => '24',
            ]),
            [Context::class => $context, UserService::class => $service]
        );

        IntegrationTestCase::runApp($container);
    }

    public static function invalidAppearanceModes(): iterable
    {
        yield 'unsupported' => [['themeMode' => 'blue']];
        yield 'surrounding spaces' => [['themeMode' => ' dark ']];
        yield 'array' => [['themeMode' => ['dark']]];
        yield 'null' => [['themeMode' => null]];
        yield 'missing from appearance-only request' => [['appearanceOnly' => '1']];
    }

    #[Test]
    #[BodyChecker('outputCheckerInheritedAppearance')]
    public function clearingTheUserModeReturnsTheEffectiveSiteMode(): void
    {
        $this->siteThemeMode = 'dark';
        $service = $this->createMock(UserService::class);
        $service->expects(self::once())->method('patchPreferencesById')
            ->with(
                self::isType('int'),
                self::callback(static fn(array $changes): bool => array_key_exists('themeMode', $changes)
                    && $changes['themeMode'] === null)
            )->willReturn(new UserPreferences());
        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('post', 'index.php', ['r' => 'userSettingsGeneral/save'], [
                'themeMode' => '',
            ]),
            [UserService::class => $service]
        );

        IntegrationTestCase::runApp($container);
    }

    private function outputCheckerInheritedAppearance(string $output): void
    {
        $this->outputCheckerSave($output);
        self::assertSame('dark', json_decode($output, true, 512, JSON_THROW_ON_ERROR)['data']['themeMode']);
    }

    #[Test]
    #[DataProvider('invalidAppearanceModes')]
    #[BodyChecker('outputCheckerInvalidAppearance')]
    public function rejectsInvalidModeBeforeWriting(array $params): void
    {
        $service = $this->createMock(UserService::class);
        $service->expects(self::never())->method('patchPreferencesById');
        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('post', 'index.php', ['r' => 'userSettingsGeneral/save'], $params),
            [UserService::class => $service]
        );

        IntegrationTestCase::runApp($container);
    }

    #[Test]
    #[BodyChecker('outputCheckerFailedSave')]
    public function failedAppearanceWriteDoesNotUpdateTheSession(): void
    {
        $context = $this->createMock(SessionContext::class);
        $context->method('getUserData')->willReturn($this->getUserDataDto());
        $context->method('isLoggedIn')->willReturn(true);
        $context->method('getAuthCompleted')->willReturn(true);
        $context->method('getUserProfile')->willReturn($this->getUserProfile());
        $context->expects(self::never())->method('setUserData');

        $service = $this->createStub(UserService::class);
        $service->method('patchPreferencesById')->willThrowException(QueryException::error('Preferences unavailable'));
        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('post', 'index.php', ['r' => 'userSettingsGeneral/save'], [
                'appearanceOnly' => '1', 'themeMode' => 'dark',
            ]),
            [Context::class => $context, UserService::class => $service]
        );

        IntegrationTestCase::runApp($container);
    }

    private function outputCheckerFailedSave(string $output): void
    {
        $json = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('ERROR', $json['status']);
        self::assertSame('Preferences unavailable', $json['description']);
    }

    private function outputCheckerInvalidAppearance(string $output): void
    {
        $json = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('ERROR', $json['status']);
        self::assertSame('Invalid appearance mode', $json['description']);
    }

    private function outputCheckerSave(string $output): void
    {
        $json = json_decode($output, true);

        self::assertIsArray($json, $output);
        self::assertSame('OK', $json['status']);
        self::assertSame('Preferences updated', $json['description']);
    }
}
