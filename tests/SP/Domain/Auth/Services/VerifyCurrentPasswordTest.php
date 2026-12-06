<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Tests\Domain\Auth\Services;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use SP\Domain\Auth\Dtos\UserLoginDto;
use SP\Domain\Auth\Ports\LdapAuthService;
use SP\Domain\Auth\Providers\Ldap\LdapAuthData;
use SP\Domain\Auth\Services\Login;
use SP\Domain\Auth\Services\VerifyCurrentPassword;
use SP\Domain\Crypt\Ports\HashService;
use SP\Domain\Security\Dtos\TrackRequest;
use SP\Domain\Security\Ports\TrackService;
use SP\Domain\User\Models\User;
use SP\Domain\User\Ports\UserService;

#[Group('unitary')]
final class VerifyCurrentPasswordTest extends TestCase
{
    private const ACTOR_ID = 42;
    private const LOGIN = 'synthetic-user';
    private const PASSWORD = 'synthetic-password';
    private const VERIFIER = 'synthetic-stored-verifier';

    #[Test]
    public function alreadyThrottledRequestsSkipCredentialChecks(): void
    {
        $users = $this->createMock(UserService::class);
        $users->expects(self::never())->method('getById');
        $hash = $this->createMock(HashService::class);
        $hash->expects(self::never())->method('checkHashKey');
        $ldap = $this->createMock(LdapAuthService::class);
        $ldap->expects(self::never())->method('authenticate');

        $verification = new VerifyCurrentPassword($users, $hash, $this->tracking(true, false), $ldap);

        self::assertNull($verification->verify(self::ACTOR_ID, self::PASSWORD));
    }

    #[Test]
    #[TestWith([['isDisabled' => true], self::PASSWORD], 'disabled user')]
    #[TestWith([['isChangePass' => true], self::PASSWORD], 'password change required')]
    #[TestWith([['login' => null], self::PASSWORD], 'missing login')]
    #[TestWith([['pass' => null], self::PASSWORD], 'missing verifier')]
    #[TestWith([[], ''], 'blank password')]
    public function ineligibleLocalCredentialsCountAsAFailedAttempt(array $attributes, string $password): void
    {
        $hash = $this->createMock(HashService::class);
        $hash->expects(self::never())->method('checkHashKey');
        $ldap = $this->createMock(LdapAuthService::class);
        $ldap->expects(self::never())->method('authenticate');
        $verification = new VerifyCurrentPassword($this->user($attributes), $hash, $this->tracking(false, true), $ldap);

        self::assertNull($verification->verify(self::ACTOR_ID, $password));
    }

    #[Test]
    public function anIncorrectLocalPasswordCountsAsAFailedAttempt(): void
    {
        $ldap = $this->createMock(LdapAuthService::class);
        $ldap->expects(self::never())->method('authenticate');
        $verification = new VerifyCurrentPassword(
            $this->user(),
            $this->hash(false),
            $this->tracking(false, true),
            $ldap
        );

        self::assertNull($verification->verify(self::ACTOR_ID, self::PASSWORD));
    }

    #[Test]
    public function validLocalCredentialsReturnTheCurrentVerifier(): void
    {
        $verification = new VerifyCurrentPassword(
            $this->user(),
            $this->hash(true),
            $this->tracking(false, false),
            null
        );

        self::assertSame(self::VERIFIER, $verification->verify(self::ACTOR_ID, self::PASSWORD));
    }

    #[Test]
    #[TestWith([true, true, self::VERIFIER], 'authoritative directory accepts')]
    #[TestWith([true, false, null], 'authoritative directory rejects')]
    #[TestWith([false, false, self::VERIFIER], 'optional directory rejects')]
    public function directoryDecisionRespectsTheAuthenticationPolicy(
        bool $authoritative,
        bool $directoryAccepts,
        ?string $expectedVerifier
    ): void {
        $result = new LdapAuthData($authoritative);
        if ($directoryAccepts) {
            $result->success();
        } else {
            $result->fail();
        }

        $ldap = $this->createMock(LdapAuthService::class);
        $ldap->expects(self::once())
            ->method('authenticate')
            ->with(self::callback(static fn(UserLoginDto $credentials): bool =>
                $credentials->getLoginUser() === self::LOGIN && $credentials->getLoginPass() === self::PASSWORD))
            ->willReturn($result);
        $verification = new VerifyCurrentPassword(
            $this->user(),
            $this->hash(true),
            $this->tracking(false, $expectedVerifier === null),
            $ldap
        );

        self::assertSame($expectedVerifier, $verification->verify(self::ACTOR_ID, self::PASSWORD));
    }

    private function user(array $overrides = []): UserService
    {
        $users = $this->createMock(UserService::class);
        $users->expects(self::once())->method('getById')->with(self::ACTOR_ID)->willReturn(new User($overrides + [
            'id' => self::ACTOR_ID,
            'login' => self::LOGIN,
            'pass' => self::VERIFIER,
        ]));

        return $users;
    }

    private function hash(bool $matches): HashService
    {
        $hash = $this->createMock(HashService::class);
        $hash->expects(self::once())
            ->method('checkHashKey')
            ->with(self::PASSWORD, self::VERIFIER)
            ->willReturn($matches);

        return $hash;
    }

    private function tracking(bool $throttled, bool $recordFailure): TrackService
    {
        $request = new TrackRequest(100, Login::class, '127.0.0.1');
        $tracking = $this->createMock(TrackService::class);
        $tracking->method('buildTrackRequest')->with(Login::class)->willReturn($request);
        $tracking->expects(self::once())->method('checkTracking')->with($request, false)->willReturn($throttled);
        $tracking->expects($recordFailure ? self::once() : self::never())->method('add')->with($request);

        return $tracking;
    }
}
