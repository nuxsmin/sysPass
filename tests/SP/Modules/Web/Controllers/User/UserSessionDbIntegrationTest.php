<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Tests\Modules\Web\Controllers\User;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Psr7\Response as GuzzleResponse;
use Klein\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use SessionHandlerInterface;
use SP\Core\Acl\Acl;
use SP\Core\Context\Session;
use SP\Core\Crypt\Session as CryptSession;
use SP\Domain\Config\Ports\ConfigDataInterface;
use SP\Domain\Config\Ports\ConfigFileService;
use SP\Domain\Core\Acl\AclInterface;
use SP\Domain\Core\AppInfoInterface;
use SP\Domain\Core\Context\Context;
use SP\Domain\Database\Ports\DbStorageHandler;
use SP\Domain\Totp\Ports\WebTotpRecoveryRepository;
use SP\Domain\User\Dtos\UserDto;
use SP\Domain\User\Models\ProfileData;
use SP\Domain\User\Models\UserPreferences;
use SP\Infrastructure\Totp\TotpRecoveryStorage;
use SP\Tests\DatabaseIntegrationTestCase;
use function DI\autowire;
use function SP\Tests\getDbHandler;

#[Group('integration')]
#[RunTestsInSeparateProcesses]
final class UserSessionDbIntegrationTest extends DatabaseIntegrationTestCase
{
    private const PARTIAL_ROUTE_CSRF = 'synthetic-csrf';

    #[Test]
    public function nextRequestEnforcesViewPasswordRevocationOnTheAssignedProfile(): void
    {
        $profile = ['profile_name' => 'Admin', 'profile_accview' => 'on'];
        $this->assertJsonOk($this->dispatch('post', 'userProfile/saveEdit/1', [], $profile + [
            'profile_accviewpass' => 'on',
        ]));
        $this->startSession(false, false);
        $id = session_id();
        $session = new Session();
        $session->initialize();
        CryptSession::saveSessionKey('12345678900', $session);
        $session->setUserProfile($this->getUserProfile());
        self::assertTrue($session->getUserProfile()->isAccViewPass());
        Session::close();

        $counter = 'SELECT countDecrypt FROM Account WHERE id = 3';
        $before = (int) $this->fetchValue($counter);
        session_id($id);
        $allowed = $this->dispatch('get', 'account/viewPass/3', [], [], $this->sessionDefinitions());
        Session::close();
        self::assertSame(200, $allowed['code']);
        self::assertSame('OK', json_decode($allowed['body'], true, flags: JSON_THROW_ON_ERROR)['status']);
        self::assertSame($before + 1, (int) $this->fetchValue($counter));
        $this->assertJsonOk($this->dispatch('post', 'userProfile/saveEdit/1', [], $profile));
        self::assertFalse($this->getUserProfile()->isAccViewPass());
        self::assertSame(1, (int) $this->fetchValue('SELECT userProfileId FROM User WHERE id = 3'));

        session_id($id);
        $response = $this->dispatch('get', 'account/viewPass/3', [], [], $this->sessionDefinitions());
        Session::close();
        self::assertSame(403, $response['code']);
        $body = json_decode($response['body'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($before + 1, (int) $this->fetchValue($counter));
        self::assertCount(3, $body);
        self::assertSame('ERROR', $body['status']);
        self::assertSame("You don't have permission to access this account", $body['description']);
        self::assertTrue($body['data'] === 'Please contact to the administrator');

        $reopened = new Session();
        $reopened->initialize();
        self::assertTrue(session_id() === $id);
        self::assertTrue($reopened->getAuthCompleted());
        self::assertTrue($reopened->getUserProfile()->isAccView());
        self::assertFalse($reopened->getUserProfile()->isAccViewPass());
        Session::close();
    }

    #[Test]
    public function nextRequestUsesTheNewlyAssignedProfile(): void
    {
        $this->startSession(false, false);
        $id = session_id();
        $connection = getDbHandler()->getConnection();
        $connection->prepare('UPDATE UserProfile SET profile = ? WHERE id = 2')
            ->execute([(new ProfileData())->setAccView(true)->toJson()]);
        $connection->exec('UPDATE User SET userProfileId = 2 WHERE id = 3');

        session_id($id);
        $response = $this->dispatch('get', 'account/viewPass/3', [], [], $this->sessionDefinitions());
        Session::close();
        self::assertSame(403, $response['code']);

        $reopened = new Session();
        $reopened->initialize();
        self::assertTrue(session_id() === $id);
        self::assertTrue($reopened->getAuthCompleted());
        self::assertSame(2, $reopened->getUserData()->userProfileId);
        self::assertTrue($reopened->getUserProfile()->isAccView());
        self::assertFalse($reopened->getUserProfile()->isAccViewPass());
        Session::close();
    }

    #[Test]
    #[TestWith([true, true], 'grant Application Admin')]
    #[TestWith([true, false], 'remove Application Admin')]
    #[TestWith([false, true], 'grant Accounts Admin')]
    #[TestWith([false, false], 'remove Accounts Admin')]
    public function nextRequestUsesTheStoredAdministratorFlags(bool $application, bool $grant): void
    {
        $user = $this->startSession($application && !$grant, !$application && !$grant);
        $id = session_id();

        $this->editFlags($application && $grant, !$application && $grant);
        session_id($id);
        $definitions = $this->sessionDefinitions();
        $response = $application
            ? $this->dispatch('get', 'user/view/2', [], [], $definitions)
            : $this->dispatch('post', 'accountManager/bulkEdit', [], ['items' => [1]], $definitions);
        Session::close();
        self::assertSame(200, $response['code']);
        $body = json_decode($response['body'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($grant ? 'OK' : 'ERROR', $body['status']);
        if (!$grant) {
            self::assertSame("You don't have permission to do this operation", $body['description']);
        }

        $reopened = new Session();
        $reopened->initialize();
        self::assertTrue(session_id() === $id);
        self::assertTrue($reopened->getAuthCompleted());
        self::assertTrue($reopened->getUserData() == $user->mutate([
            'isAdminApp' => $application && $grant,
            'isAdminAcc' => !$application && $grant,
        ]));
        Session::close();
    }

    #[Test]
    #[TestWith([false], 'disabled')]
    #[TestWith([true], 're-enabled with a new generation')]
    public function administratorGrantCannotRestoreARevokedSession(bool $reenable): void
    {
        $this->startSession(false, false);
        $id = session_id();
        $this->editFlags(true, true, disabled: true);
        if ($reenable) {
            $this->editFlags(true, true);
        }

        session_id($id);
        $response = $this->dispatch('get', 'user/view/2', [], [], $this->sessionDefinitions());
        Session::close();
        self::assertSame(403, $response['code']);
        session_id($id);
        $reopened = new Session();
        $reopened->initialize();
        self::assertFalse($reopened->getAuthCompleted());
        self::assertFalse($reopened->isLoggedIn());
        Session::close();
    }

    /** @return iterable<string, array{bool, bool, bool}> */
    public static function statusRoleChanges(): iterable
    {
        yield 'grant Application Admin' => [false, true, false];
        yield 'remove Application Admin' => [true, false, false];
        yield 'grant Accounts Admin only' => [false, false, true];
        yield 'unchanged Application Admin' => [true, true, false];
    }

    #[Test]
    #[DataProvider('statusRoleChanges')]
    public function checkReleaseUsesStoredPrivilegesOnTheNextRequest(
        bool $wasApplicationAdmin,
        bool $applicationAdmin,
        bool $accountsAdmin
    ): void {
        $payload = [
            'tag_name' => 'v5.2.10.23010101',
            'html_url' => 'https://github.com/nuxsmin/sysPass/releases/tag/v5.2.10.23010101',
        ];
        $client = $this->statusClient($applicationAdmin, AppInfoInterface::APP_UPDATES_URL, $payload);
        $body = $this->assertStatusPrivileges(
            'status/checkRelease', $client, $wasApplicationAdmin, $applicationAdmin, $accountsAdmin
        );
        if ($applicationAdmin) {
            self::assertSame($payload['tag_name'], $body['data']['version']);
        }
    }

    #[Test]
    #[DataProvider('statusRoleChanges')]
    public function checkNoticesUsesStoredPrivilegesOnTheNextRequest(
        bool $wasApplicationAdmin,
        bool $applicationAdmin,
        bool $accountsAdmin
    ): void {
        $client = $this->statusClient($applicationAdmin, AppInfoInterface::APP_NOTICES_URL, [[
            'title' => 'Synthetic notice',
            'created_at' => '2026-01-01',
            'body' => 'Test message',
        ]]);
        $body = $this->assertStatusPrivileges(
            'status/checkNotices', $client, $wasApplicationAdmin, $applicationAdmin, $accountsAdmin
        );
        if ($applicationAdmin) {
            self::assertSame([[
                'title' => 'Synthetic notice',
                'date' => '2026-01-01',
                'text' => 'Test message',
            ]], $body['data']);
        }
    }

    #[Test]
    #[DataProvider('statusRoleChanges')]
    public function getEnvironmentUsesStoredPrivilegesOnTheNextRequest(
        bool $wasApplicationAdmin,
        bool $applicationAdmin,
        bool $accountsAdmin
    ): void {
        $client = $this->createMock(ClientInterface::class);
        $client->expects(self::never())->method('request');
        $body = $this->dispatchWithStoredPrivileges(
            'bootstrap/getEnvironment', $client, $wasApplicationAdmin, $applicationAdmin, $accountsAdmin
        );

        self::assertSame('OK', $body['status']);
        self::assertTrue($body['data']['loggedin']);
        self::assertSame(self::PARTIAL_ROUTE_CSRF, $body['data']['csrf']);
        self::assertSame($applicationAdmin, $body['data']['check_updates']);
        self::assertSame($applicationAdmin, $body['data']['check_notices']);
    }

    /** @param array<array-key, mixed> $payload */
    private function statusClient(bool $allowed, string $url, array $payload): ClientInterface
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects($allowed ? self::once() : self::never())
            ->method('request')
            ->with('GET', $url)
            ->willReturn(new GuzzleResponse(200, ['Content-Type' => 'application/json'], json_encode($payload, JSON_THROW_ON_ERROR)));

        return $client;
    }

    /** @return array<string, mixed> */
    private function assertStatusPrivileges(
        string $route,
        ClientInterface $client,
        bool $wasApplicationAdmin,
        bool $applicationAdmin,
        bool $accountsAdmin
    ): array {
        $body = $this->dispatchWithStoredPrivileges(
            $route, $client, $wasApplicationAdmin, $applicationAdmin, $accountsAdmin
        );
        if ($applicationAdmin) {
            self::assertSame('OK', $body['status']);
        } else {
            self::assertSame('ERROR', $body['status']);
            self::assertSame("You don't have permission to do this operation", $body['description']);
            self::assertNull($body['data']);
        }

        return $body;
    }

    /** @return array<string, mixed> */
    private function dispatchWithStoredPrivileges(
        string $route,
        ClientInterface $client,
        bool $wasApplicationAdmin,
        bool $applicationAdmin,
        bool $accountsAdmin
    ): array {
        $user = $this->startSession($wasApplicationAdmin, false, self::PARTIAL_ROUTE_CSRF);
        $id = session_id();
        if ($wasApplicationAdmin !== $applicationAdmin || $accountsAdmin) {
            $this->editFlags($applicationAdmin, $accountsAdmin);
        }

        [$code, $output] = $this->dispatchPartialRoute($route, $id, $user, $client);
        self::assertSame(200, $code);
        $body = $this->decodeJson($output);

        session_id($id);
        $reopened = new Session();
        $reopened->initialize();
        try {
            self::assertTrue(session_id() === $id);
            self::assertTrue($reopened->isLoggedIn());
            self::assertTrue($reopened->getAuthCompleted());
            self::assertSame($user->id, $reopened->getUserData()->id);
            self::assertSame(self::PARTIAL_ROUTE_CSRF, $reopened->getCSRF());
            self::assertSame($applicationAdmin, $reopened->getUserData()->isAdminApp);
            self::assertSame($accountsAdmin, $reopened->getUserData()->isAdminAcc);
        } finally {
            $reopened->invalidate();
        }

        return $body;
    }

    #[Test]
    #[TestWith([false], 'disabled Application Admin')]
    #[TestWith([true], 'Application Admin re-enabled before the next request')]
    public function checkReleaseRejectsRevokedSession(bool $reenable): void
    {
        $this->assertPartialRouteRejectsRevokedSession('status/checkRelease', $reenable);
    }

    #[Test]
    #[TestWith([false], 'disabled Application Admin')]
    #[TestWith([true], 'Application Admin re-enabled before the next request')]
    public function checkNoticesRejectsRevokedSession(bool $reenable): void
    {
        $this->assertPartialRouteRejectsRevokedSession('status/checkNotices', $reenable);
    }

    #[Test]
    #[TestWith([false], 'disabled Application Admin')]
    #[TestWith([true], 'Application Admin re-enabled before the next request')]
    public function getEnvironmentRejectsRevokedSession(bool $reenable): void
    {
        $this->assertPartialRouteRejectsRevokedSession('bootstrap/getEnvironment', $reenable);
    }

    private function assertPartialRouteRejectsRevokedSession(string $route, bool $reenable): void
    {
        $user = $this->startSession(true, false, self::PARTIAL_ROUTE_CSRF);
        $id = session_id();
        $generationSql = 'SELECT generation FROM TotpWebSessionGeneration WHERE userId = 3';
        $original = self::fetchValue($generationSql);

        $before = new Session();
        $before->initialize();
        try {
            self::assertTrue(session_id() === $id);
            self::assertTrue($before->isLoggedIn());
            self::assertTrue($before->getAuthCompleted());
            self::assertTrue($before->getUserData()->isAdminApp);
            self::assertSame($user->id, $before->getUserData()->id);
            self::assertSame($original === false ? null : $original, $before->getTotpSessionGeneration());
            self::assertSame(self::PARTIAL_ROUTE_CSRF, $before->getCSRF());
        } finally {
            Session::close();
        }

        $this->editFlags(true, false, disabled: true);
        $disabled = self::fetchValue($generationSql);
        self::assertIsString($disabled);
        self::assertNotSame($original, $disabled);
        if ($reenable) {
            $this->editFlags(true, false);
            $restored = self::fetchValue($generationSql);
            self::assertIsString($restored);
            self::assertNotSame($disabled, $restored);
            self::assertNotSame($original, $restored);
        }

        $client = $this->createMock(ClientInterface::class);
        $client->expects(self::never())->method('request');
        [$code, $output] = $this->dispatchPartialRoute($route, $id, $user, $client);
        self::assertSame(403, $code);
        self::assertStringNotContainsString(self::PARTIAL_ROUTE_CSRF, $output);
        self::assertStringNotContainsString('"check_updates"', $output);
        self::assertStringNotContainsString('"check_notices"', $output);

        session_id($id);
        $reopened = new Session();
        $reopened->initialize();
        try {
            self::assertFalse($reopened->isLoggedIn());
            self::assertFalse($reopened->getAuthCompleted());
            self::assertNull($reopened->getCSRF());
        } finally {
            $reopened->invalidate();
        }
    }

    /** @return array{int, string} */
    private function dispatchPartialRoute(string $route, string $id, UserDto $user, ClientInterface $client): array
    {
        $config = self::createConfiguredStub(ConfigDataInterface::class, array_merge($this->getConfigData(), [
            'isAuthBasicEnabled' => true,
            'isCheckUpdates' => true,
            'isCheckNotices' => true,
            'isDemoEnabled' => false,
        ]));
        $service = self::createConfiguredStub(ConfigFileService::class, ['getConfigData' => $config]);
        session_id($id);
        $container = $this->buildContainer(
            self::buildRequest('get', 'index.php', ['r' => $route], [], [], [
                'HTTP_ACCEPT' => 'application/json',
                'HTTPS' => 'on',
                'REMOTE_USER' => $user->login,
                'PHP_AUTH_USER' => '',
                'PHP_AUTH_PW' => '',
            ]),
            $this->sessionDefinitions() + [
                ClientInterface::class => $client,
                ConfigDataInterface::class => $config,
                ConfigFileService::class => $service,
            ],
        );

        ob_start();
        try {
            self::runApp($container);
        } finally {
            $output = (string)ob_get_clean();
            Session::close();
        }

        return [$container->get(Response::class)->code(), $output];
    }

    private function sessionDefinitions(): array
    {
        return [
            Context::class => new Session(),
            SessionHandlerInterface::class => null,
            AclInterface::class => autowire(Acl::class),
            DbStorageHandler::class => getDbHandler(),
            WebTotpRecoveryRepository::class => autowire(TotpRecoveryStorage::class),
        ];
    }

    private function startSession(bool $application, bool $accounts, ?string $csrf = null): UserDto
    {
        $this->editFlags($application, $accounts);
        $user = new UserDto(
            id: 3,
            userGroupId: 2,
            userProfileId: 1,
            login: 'user_a',
            lastUpdateMPass: time(),
            isAdminApp: $application,
            isAdminAcc: $accounts,
            preferences: new UserPreferences(),
        );
        $session = new Session();
        $session->initialize();
        $session->setUserData($user);
        $session->setUserProfile(new ProfileData());
        $session->setAuthCompleted(true);
        $session->setTotpRecoveryEnabledAtLogin(true);
        if ($csrf !== null) {
            $session->setCSRF($csrf);
        }
        $session->setSessionTimeout(600);
        $session->setSidStartTime(time());
        $session->setLastActivity(time());
        Session::close();

        return $user;
    }

    private function editFlags(bool $application, bool $accounts, bool $disabled = false): void
    {
        $edit = [
            'name' => 'User A',
            'login' => 'user_a',
            'email' => $this->fetchValue('SELECT email FROM User WHERE id = 3'),
            'userprofile_id' => 1,
            'usergroup_id' => 2,
        ];
        if ($application) {
            $edit['adminapp_enabled'] = '1';
        }
        if ($accounts) {
            $edit['adminacc_enabled'] = '1';
        }
        if ($disabled) {
            $edit['disabled'] = '1';
        }
        $this->assertJsonOk($this->dispatch('post', 'user/saveEdit/3', [], $edit));
        self::assertSame($application, (bool) $this->fetchValue('SELECT isAdminApp FROM User WHERE id = 3'));
        self::assertSame($accounts, (bool) $this->fetchValue('SELECT isAdminAcc FROM User WHERE id = 3'));
        self::assertSame($disabled, (bool) $this->fetchValue('SELECT isDisabled FROM User WHERE id = 3'));
    }
}
