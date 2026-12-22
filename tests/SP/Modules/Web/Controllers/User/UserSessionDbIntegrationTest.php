<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Tests\Modules\Web\Controllers\User;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use SessionHandlerInterface;
use SP\Core\Acl\Acl;
use SP\Core\Context\Session;
use SP\Domain\Core\Acl\AclInterface;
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

    private function startSession(bool $application, bool $accounts): UserDto
    {
        $this->editFlags($application, $accounts);
        $user = new UserDto(
            id: 3,
            userGroupId: 2,
            userProfileId: 1,
            login: 'user_a',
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
