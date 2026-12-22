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

namespace SP\Modules\Web\Controllers\UserPassReset;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use SP\Domain\Common\Services\ServiceException;
use SP\Domain\Core\Context\Context;
use SP\Domain\Core\Context\SessionContext;
use SP\Domain\User\Dtos\UserDto;
use SP\Domain\Notification\Dtos\MailMessage;
use SP\Domain\Notification\Ports\MailerInterface;
use SP\Domain\Notification\Ports\MailService;
use SP\Domain\Notification\Services\Mail;
use SP\Domain\Core\Bootstrap\UriContextInterface;
use SP\Domain\Core\Events\Event;
use SP\Domain\Security\Dtos\TrackRequest;
use SP\Domain\Security\Ports\TrackService;
use SP\Domain\User\Models\User;
use SP\Domain\User\Ports\UserPassRecoverService;
use SP\Domain\User\Ports\UserService;
use SP\Tests\BodyChecker;
use SP\Tests\Generators\UserDataGenerator;
use SP\Tests\IntegrationTestCase;
use Symfony\Component\DomCrawler\Crawler;

use function DI\autowire;

/**
 * Integration tests for the password reset area.
 */
#[Group('integration')]
final class UserPassResetTest extends IntegrationTestCase
{
    private const CONFIRMATION = 'If the provided details match an eligible account, password reset instructions will be sent to the associated email address.';

    private bool $applicationUrlConfigured = true;
    private bool $mailEnabled = true;

    #[Test]
    #[BodyChecker('checkIndex')]
    public function index(): void
    {
        $this->runRoute('get', 'userPassReset/index', [Context::class => $this->anonymousContext()]);
    }

    #[Test]
    #[BodyChecker('checkReset')]
    public function reset(): void
    {
        $this->runRoute('get', 'userPassReset/reset/abc123', [Context::class => $this->anonymousContext()]);
    }

    #[Test]
    #[DataProvider('unavailableResetCases')]
    public function unavailableResetEmitsOneWarningAndBackButton(string $route, bool $mailEnabled): void
    {
        $this->mailEnabled = $mailEnabled;
        $container = $this->buildContainer(self::buildRequest('get', 'index.php', ['r' => $route]));

        ob_start();
        try {
            self::runApp($container);
        } finally {
            $output = (string) ob_get_clean();
        }

        self::assertSame(200, (int) $container->get(\Klein\Response::class)->code());
        self::assertSame(1, substr_count($output, 'Option unavailable'));
        self::assertSame(1, substr_count($output, 'id="btnBack"'));
        self::assertStringNotContainsString('id="frmUserPassReset"', $output);

        $document = new \DOMDocument();
        $document->loadHTML('<?xml encoding="UTF-8">' . $output, LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($document);
        $back = '//button[@id="btnBack"]';
        self::assertContains('sp-btn-secondary', explode(' ', $xpath->evaluate("string($back/@class)")));
        self::assertSame('true', $xpath->evaluate("string($back/i/@aria-hidden)"));
    }

    public static function unavailableResetCases(): iterable
    {
        yield 'missing parameter' => ['userPassReset/reset', true];
        yield 'mail disabled' => ['userPassReset/reset/abc123', false];
    }

    #[Test]
    #[BodyChecker('checkRequested')]
    public function saveRequest(): void
    {
        $user = $this->buildUser();

        $this->runRoute(
            'post',
            'userPassReset/saveRequest',
            $this->definitions($user),
            [],
            ['login' => $user->getLogin(), 'email' => $user->getEmail()]
        );
    }

    #[Test]
    #[BodyChecker('checkRequested')]
    public function saveRequestIgnoresSpoofedHostHeaders(): void
    {
        $user = $this->buildUser();

        $recover = $this->createMock(UserPassRecoverService::class);
        $recover->method('requestForUserId')->willReturn('hash');
        $recover->expects($this->once())
                ->method('getMailMessage')
                ->with('hash', 'https://syspass.example.com')
                ->willReturn(new MailMessage());

        $definitions = $this->definitions($user, $recover);

        $uriContext = $this->createStub(UriContextInterface::class);
        $uriContext->method('getWebUri')->willReturn('https://evil.example');
        $definitions[UriContextInterface::class] = $uriContext;

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest(
                'post',
                'index.php',
                ['r' => 'userPassReset/saveRequest'],
                ['login' => $user->getLogin(), 'email' => $user->getEmail()],
                [],
                [
                    'HTTP_FORWARDED' => 'proto=https;host=evil.example',
                    'HTTP_X_FORWARDED_HOST' => 'evil.example',
                    'HTTP_X_FORWARDED_PROTO' => 'https',
                ]
            ),
            $definitions
        );

        IntegrationTestCase::runApp($container);
    }

    #[Test]
    #[BodyChecker('checkRequested')]
    public function saveRequestRefusesWhenApplicationUrlIsMissing(): void
    {
        $this->applicationUrlConfigured = false;
        $user = $this->buildUser();

        $mailService = $this->createMock(MailService::class);
        $mailService->expects($this->never())->method('send');

        $definitions = $this->definitions($user);
        $definitions[MailService::class] = $mailService;

        $this->runRoute(
            'post',
            'userPassReset/saveRequest',
            $definitions,
            [],
            ['login' => $user->getLogin(), 'email' => $user->getEmail()]
        );
    }

    #[Test]
    #[BodyChecker('checkPasswordUpdated')]
    public function saveReset(): void
    {
        $user = $this->buildUser();

        $this->runRoute(
            'post',
            'userPassReset/saveReset',
            $this->definitions($user),
            [],
            [
                'hash' => 'abc123',
                'password' => 'new-password',
                'password_repeat' => 'new-password',
            ]
        );
    }

    #[Test]
    #[BodyChecker('checkPasswordMismatch')]
    public function saveResetWithDifferentPasswords(): void
    {
        $this->runRoute(
            'post',
            'userPassReset/saveReset',
            $this->definitions($this->buildUser()),
            [],
            [
                'hash' => 'abc123',
                'password' => 'new-password',
                'password_repeat' => 'other-password',
            ]
        );
    }

    #[Test]
    public function disabledMailShowsUnavailableOnGetPagesButSaveRequestStillAttemptsSend(): void
    {
        $this->mailEnabled = false;
        $user = $this->buildUser();

        $indexResult = $this->dispatchRoute('get', 'userPassReset/index');
        self::assertSame(200, $indexResult['code']);
        self::assertStringContainsString('Option unavailable', $indexResult['body']);

        $resetResult = $this->dispatchRoute('get', 'userPassReset/reset/abc123');
        self::assertSame(200, $resetResult['code']);
        self::assertStringContainsString('Option unavailable', $resetResult['body']);

        // Characterization: SaveRequestController and RequestPasswordResetUseCase do not check isMailEnabled().
        $mailService = $this->createMock(MailService::class);
        $mailService->expects(self::once())->method('send');

        $definitions = $this->definitions($user);
        $definitions[MailService::class] = $mailService;

        $postResult = $this->dispatchRoute(
            'post',
            'userPassReset/saveRequest',
            $definitions,
            [],
            ['login' => $user->getLogin(), 'email' => $user->getEmail()]
        );

        self::assertSame(200, $postResult['code']);
        $json = $this->decode($postResult['body']);
        self::assertSame('OK', $json['status']);
        self::assertSame(self::CONFIRMATION, $json['description']);
    }

    #[Test]
    public function saveRequestNormalizesIdentityOutcomesAndRecordsTrack(): void
    {
        $mailService = $this->createMock(MailService::class);
        $mailService->expects(self::never())->method('send');

        $user = $this->buildUser();
        $eligibleDefinitions = $this->definitions($user);
        $eligibleMail = $this->createMock(MailService::class);
        $eligibleMail->expects(self::once())->method('send');
        $eligibleDefinitions[MailService::class] = $eligibleMail;
        $track = $this->createMock(TrackService::class);
        $track->method('buildTrackRequest')->willReturn(new TrackRequest(time(), 'saveRequest', '127.0.0.1'));
        $track->method('checkTracking')->willReturn(false);
        $track->expects(self::exactly(5))->method('add')->willReturn(1);
        $eligibleDefinitions[TrackService::class] = $track;

        $eligible = $this->dispatchRoute(
            'post',
            'userPassReset/saveRequest',
            $eligibleDefinitions,
            [],
            ['login' => $user->getLogin(), 'email' => $user->getEmail()]
        );
        self::assertSame(200, $eligible['code']);
        $this->checkRequested($eligible['body']);

        $userUnknown = $this->createStub(UserService::class);
        $userUnknown->method('getByLogin')
                    ->willThrowException(new \SP\Domain\Core\Exceptions\NoSuchItemException('User not found'));

        $resUnknown = $this->dispatchRoute(
            'post',
            'userPassReset/saveRequest',
            [
                TrackService::class => $track,
                UserService::class => $userUnknown,
                MailService::class => $mailService,
            ],
            [],
            ['login' => 'missing_user', 'email' => 'missing@example.com']
        );
        self::assertSame($eligible, $resUnknown);

        // 2. Email mismatch
        $defsMismatch = $this->definitions($user);
        $defsMismatch[TrackService::class] = $track;
        $defsMismatch[MailService::class] = $mailService;

        $resMismatch = $this->dispatchRoute(
            'post',
            'userPassReset/saveRequest',
            $defsMismatch,
            [],
            ['login' => $user->getLogin(), 'email' => 'wrong-email@example.com']
        );
        self::assertSame($eligible, $resMismatch);

        // 3. Disabled and LDAP users
        foreach ([['isDisabled' => true, 'isLdap' => false], ['isDisabled' => false, 'isLdap' => true]] as $flags) {
            $restrictedUser = $this->buildUser()->mutate($flags);
            $defsRestricted = $this->definitions($restrictedUser);
            $defsRestricted[TrackService::class] = $track;
            $defsRestricted[MailService::class] = $mailService;

            $resRestricted = $this->dispatchRoute(
                'post',
                'userPassReset/saveRequest',
                $defsRestricted,
                [],
                ['login' => $restrictedUser->getLogin(), 'email' => $restrictedUser->getEmail()]
            );
            self::assertSame($eligible, $resRestricted);
        }
    }

    #[Test]
    public function malformedRequestsAreRejectedBeforeUserLookup(): void
    {
        $user = $this->buildUser();
        $users = $this->createMock(UserService::class);
        $users->expects(self::never())->method('getByLogin');
        $mail = $this->createMock(MailService::class);
        $mail->expects(self::never())->method('send');
        $definitions = $this->definitions($user);
        $definitions[UserService::class] = $users;
        $definitions[MailService::class] = $mail;

        foreach ([
            ['email' => $user->getEmail()],
            ['login' => '  ', 'email' => $user->getEmail()],
            ['login' => $user->getLogin()],
            ['login' => $user->getLogin(), 'email' => ''],
            ['login' => $user->getLogin(), 'email' => 'in valid@example.test'],
            ['login' => $user->getLogin(), 'email' => ['user@example.test']],
            ['login' => ['user'], 'email' => $user->getEmail()],
        ] as $post) {
            $result = $this->dispatchRoute('post', 'userPassReset/saveRequest', $definitions, [], $post);
            self::assertSame(200, $result['code']);
            self::assertSame(
                ['status' => 'ERROR', 'description' => 'Wrong data', 'data' => null],
                $this->decode($result['body'])
            );
        }
    }

    #[Test]
    public function clientAddressThrottleRespondsBeforeUserLookup(): void
    {
        $user = $this->buildUser();
        $track = $this->createMock(TrackService::class);
        $track->method('buildTrackRequest')->willReturn(new TrackRequest(time(), 'saveRequest', '127.0.0.1'));
        $track->expects(self::exactly(2))->method('checkTracking')->willReturn(true);
        $track->expects(self::exactly(2))->method('add')->willReturn(1);
        $users = $this->createMock(UserService::class);
        $users->expects(self::never())->method('getByLogin');
        $mail = $this->createMock(MailService::class);
        $mail->expects(self::never())->method('send');
        $definitions = [
            TrackService::class => $track,
            UserService::class => $users,
            MailService::class => $mail,
        ];

        foreach ([$user->getLogin(), 'missing_user'] as $login) {
            $result = $this->dispatchRoute(
                'post',
                'userPassReset/saveRequest',
                $definitions,
                [],
                ['login' => $login, 'email' => $user->getEmail()]
            );
            self::assertSame(200, $result['code']);
            self::assertSame(
                ['status' => 'ERROR', 'description' => 'Attempts exceeded', 'data' => null],
                $this->decode($result['body'])
            );
        }
    }

    #[Test]
    public function perUserTokenLimitReturnsConfirmationWithoutMail(): void
    {
        $user = $this->buildUser();
        $recover = $this->createMock(UserPassRecoverService::class);
        $recover->expects(self::once())->method('requestForUserId')->with($user->getId())
            ->willThrowException(ServiceException::warning('Attempts exceeded'));
        $mail = $this->createMock(MailService::class);
        $mail->expects(self::never())->method('send');
        $definitions = $this->definitions($user, $recover);
        $definitions[MailService::class] = $mail;

        $result = $this->dispatchRoute(
            'post',
            'userPassReset/saveRequest',
            $definitions,
            [],
            ['login' => $user->getLogin(), 'email' => $user->getEmail()]
        );
        self::assertSame(200, $result['code']);
        $this->checkRequested($result['body']);
    }

    #[Test]
    public function failedTrackingWritePreventsUserLookupAndMail(): void
    {
        $track = $this->createMock(TrackService::class);
        $track->method('buildTrackRequest')->willReturn(new TrackRequest(time(), 'saveRequest', '127.0.0.1'));
        $track->method('checkTracking')->willReturn(false);
        $track->expects(self::once())->method('add')->willThrowException(new \RuntimeException('Synthetic write failure'));
        $users = $this->createMock(UserService::class);
        $users->expects(self::never())->method('getByLogin');
        $mail = $this->createMock(MailService::class);
        $mail->expects(self::never())->method('send');

        $result = $this->dispatchRoute(
            'post',
            'userPassReset/saveRequest',
            [TrackService::class => $track, UserService::class => $users, MailService::class => $mail],
            [],
            ['login' => 'recovery-check', 'email' => 'eligible@example.test']
        );
        self::assertSame(200, $result['code']);
        self::assertSame(
            ['status' => 'ERROR', 'description' => 'The request could not be completed. Please try again.', 'data' => null],
            $this->decode($result['body'])
        );
    }

    #[Test]
    public function throwingDiagnosticReceiverDoesNotChangeThePublicConfirmation(): void
    {
        $users = $this->createStub(UserService::class);
        $users->method('getByLogin')->willThrowException(new \SP\Domain\Core\Exceptions\NoSuchItemException('User not found'));
        $dispatcher = $this->createStub(\SP\Domain\Core\Events\EventDispatcherInterface::class);
        $attempts = 0;
        $dispatcher->method('notify')->willReturnCallback(static function (string $name) use (&$attempts): void {
            if ($name === 'exception') {
                ++$attempts;
                throw new \RuntimeException('Synthetic diagnostic failure');
            }
        });
        $definitions = $this->definitions($this->buildUser());
        $definitions[UserService::class] = $users;
        $definitions[\SP\Domain\Core\Events\EventDispatcherInterface::class] = $dispatcher;

        $result = $this->dispatchRoute(
            'post',
            'userPassReset/saveRequest',
            $definitions,
            [],
            ['login' => 'missing_user', 'email' => 'missing@example.test']
        );
        self::assertSame(200, $result['code']);
        $this->checkRequested($result['body']);
        self::assertSame(1, $attempts);
    }

    public static function mailFailures(): iterable
    {
        yield 'exception' => [true];
        yield 'false transport result' => [false];
        yield 'successful delivery with audit failure' => [false, true];
    }

    #[Test]
    #[DataProvider('mailFailures')]
    public function saveRequestConfirmsMailOutcomeAndRecordsOnlySanitizedDiagnostics(
        bool $throws,
        bool $auditFails = false
    ): void
    {
        $user = $this->buildUser();

        $recover = $this->createMock(UserPassRecoverService::class);
        $recover->expects(self::once())->method('requestForUserId')->with($user->getId())->willReturn('hash123');
        $recover->expects(self::once())->method('getMailMessage')->willReturn(new MailMessage(sensitive: true));

        $events = [];
        $diagnostics = [];
        $mailError = 'Synthetic transport error for recipient@example.test';
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->method('newMessage')->willReturnSelf();
        $mailer->expects(self::once())->method('addAddress')->willReturnSelf();
        $mailer->method('isHtml')->willReturnSelf();
        $mailer->method('subject')->willReturnSelf();
        $mailer->method('body')->willReturnSelf();
        $mailer->expects(self::once())->method('send')
            ->willReturnCallback(static function () use (&$events, $mailError, $throws, $auditFails): bool {
                $events[] = 'transport';
                if ($throws) {
                    throw new \RuntimeException($mailError, 550);
                }

                return $auditFails;
            });

        $dispatcher = $this->createStub(\SP\Domain\Core\Events\EventDispatcherInterface::class);
        $dispatcher->method('notify')
                   ->willReturnCallback(static function (string $name, Event $event) use (&$events, &$diagnostics, $auditFails, $mailError): void {
                       $events[] = $name;

                       if ($auditFails && $name === 'send.mail') {
                           throw new \RuntimeException($mailError, 551);
                       }

                       if ($name === 'exception') {
                           $diagnostics[] = (string)$event->getSource();
                       }
                   });

        $definitions = $this->definitions($user, $recover);
        $definitions[MailService::class] = autowire(Mail::class);
        $definitions[MailerInterface::class] = $mailer;
        $definitions[\SP\Domain\Core\Events\EventDispatcherInterface::class] = $dispatcher;

        $result = $this->dispatchRoute(
            'post',
            'userPassReset/saveRequest',
            $definitions,
            [],
            ['login' => $user->getLogin(), 'email' => $user->getEmail()]
        );

        self::assertSame(200, $result['code']);
        $this->checkRequested($result['body']);
        $expectedEvents = $auditFails
            ? ['request.user.passReset', 'transport', 'send.mail', 'exception']
            : ['request.user.passReset', 'transport', 'exception'];
        self::assertSame($expectedEvents, $events);
        self::assertCount(1, $diagnostics);
        self::assertStringNotContainsString($mailError, $diagnostics[0]);
        if ($auditFails) {
            self::assertStringContainsString('code 71602', $diagnostics[0]);
            self::assertStringContainsString('audit receiver', $diagnostics[0]);
            self::assertStringNotContainsString('transport code', $diagnostics[0]);
        } else {
            self::assertStringContainsString('code 71601', $diagnostics[0]);
            self::assertStringContainsString($throws ? 'transport code 550' : 'Transport returned failure', $diagnostics[0]);
        }
    }

    #[Test]
    public function saveResetMarksTokenUsedBeforeUpdatePassFailsAndSkipsPasswordEvent(): void
    {
        $user = $this->buildUser();

        $recover = $this->createMock(UserPassRecoverService::class);
        $recover->expects(self::once())->method('getUserIdForHash')->with('validhash')->willReturn($user->getId());
        $recover->expects(self::once())->method('toggleUsedByHash')->with('validhash');

        $userService = $this->createMock(UserService::class);
        $userService->expects(self::once())
                    ->method('updatePass')
                    ->willThrowException(new \SP\Domain\Common\Services\ServiceException('Error while updating the password'));

        $events = [];
        $dispatcher = $this->createStub(\SP\Domain\Core\Events\EventDispatcherInterface::class);
        $dispatcher->method('notify')
                   ->willReturnCallback(static function (string $name) use (&$events): void {
                       $events[] = $name;
                   });

        $definitions = $this->definitions($user, $recover);
        $definitions[UserService::class] = $userService;
        $definitions[\SP\Domain\Core\Events\EventDispatcherInterface::class] = $dispatcher;

        $result = $this->dispatchRoute(
            'post',
            'userPassReset/saveReset',
            $definitions,
            [],
            [
                'hash' => 'validhash',
                'password' => 'new-password',
                'password_repeat' => 'new-password',
            ]
        );

        self::assertSame(200, $result['code']);
        $json = $this->decode($result['body']);
        self::assertSame('ERROR', $json['status']);
        self::assertSame('Error while updating the password', $json['description']);
        self::assertNotContains('edit.user.password', $events);
        self::assertContains('exception', $events);
    }

    private function anonymousContext(): SessionContext
    {
        return self::createConfiguredStub(SessionContext::class, [
            'getUserData' => new UserDto(),
            'isLoggedIn' => false,
            'getAuthCompleted' => false,
        ]);
    }

    public function checkIndex(string $output): void
    {
        self::assertMatchesRegularExpression('~r=resource%2Fjs(?:&|&amp;)g=1(?:&|&amp;)v=[a-f0-9]{40}~', $output);
        self::assertCount(1, (new Crawler($output))->filterXPath(
            '//main[@id="box-login"]/form[@id="frmPassReset" and @method="post" and @action="index.php?r=userPassReset/saveRequest"'
            . ' and @data-onsubmit="user/requestPasswordReset" and @data-action-route="userPassReset/saveRequest" and @data-pending and @data-failure]'
        ));
        self::assertStringContainsString(self::CONFIRMATION, $output);
        self::assertMatchesRegularExpression('/<body class="sp-app password-reset-request"/', $output);
        self::assertMatchesRegularExpression('/<h1[^>]*>Reset password<\/h1>/', $output);
        self::assertStringContainsString('aria-describedby="reset-email-error"', $output);
        self::assertStringContainsString('href="index.php">Back to sign in</a>', $output);
        self::assertStringContainsString('sp-auth-brand', $output);
        self::assertStringContainsString('syspass-stacked-primary.svg', $output);
        self::assertStringContainsString('sp-panel', $output);
        self::assertStringContainsString('sp-btn-primary', $output);
        self::assertStringNotContainsString('box-spacer', $output);
    }

    public function checkReset(string $output): void
    {
        self::assertStringContainsString('<body class="sp-app password-reset-completion"', $output);
        self::assertStringContainsString('<main id="box-login"', $output);
        self::assertMatchesRegularExpression('/<h1[^>]*>Reset password<\/h1>/', $output);
        self::assertStringContainsString('for="password">Password</label>', $output);
        self::assertStringContainsString('for="password_repeat">Password (repeat)</label>', $output);
        self::assertStringContainsString('data-action-route="userPassReset/saveReset"', $output);
        self::assertStringContainsString('sp-auth-primary', $output);
        self::assertStringContainsString('href="index.php">Back to sign in</a>', $output);
        $form = (new Crawler($output))->filterXPath(
            '//main[@id="box-login"]/form[@id="frmUserPassReset" and @method="post"'
            . ' and @data-onsubmit="user/passreset" and @data-action-route="userPassReset/saveReset"]'
        );
        self::assertCount(1, $form);
        self::assertCount(1, $form->filterXPath('//input[@type="hidden" and @name="hash" and @value="abc123"]'));
        self::assertCount(0, $form->filterXPath('//input[@type="password" and @value]'));
        self::assertStringContainsString('sp-auth-brand', $output);
        self::assertStringContainsString('syspass-stacked-primary.svg', $output);
        self::assertStringContainsString('sp-panel', $output);
        self::assertStringContainsString('sp-btn-primary', $output);
        self::assertStringNotContainsString('box-spacer', $output);
    }

    public function checkRequested(string $output): void
    {
        self::assertSame(
            ['status' => 'OK', 'description' => self::CONFIRMATION, 'data' => null],
            $this->decode($output)
        );
    }

    public function checkPasswordUpdated(string $output): void
    {
        self::assertSame('Password updated', $this->decode($output)['description']);
    }

    public function checkPasswordMismatch(string $output): void
    {
        self::assertSame('Passwords do not match', $this->decode($output)['description']);
    }

    private function buildUser(): User
    {
        return UserDataGenerator::factory()
                                ->buildUserData()
                                ->mutate(
                                    [
                                        'email' => 'user@example.com',
                                        'isDisabled' => false,
                                        'isLdap' => false,
                                    ]
                                );
    }

    protected function getConfigData(): array
    {
        $configData = parent::getConfigData();
        $configData['isMailEnabled'] = $this->mailEnabled;

        if ($this->applicationUrlConfigured) {
            $configData['getApplicationUrl'] = 'https://syspass.example.com';
        }

        return $configData;
    }

    private function definitions(User $user, ?UserPassRecoverService $recover = null): array
    {
        $track = $this->createStub(TrackService::class);
        $track->method('buildTrackRequest')->willReturn(new TrackRequest(time(), 'test', '127.0.0.1'));
        $track->method('checkTracking')->willReturn(false);

        $userService = $this->createStub(UserService::class);
        $userService->method('getByLogin')->willReturn($user);
        $userService->method('getById')->willReturn($user);

        if ($recover === null) {
            $recover = $this->createStub(UserPassRecoverService::class);
            $recover->method('requestForUserId')->willReturn('hash');
            $recover->method('getUserIdForHash')->willReturn($user->getId());
            $recover->method('getMailMessage')->willReturn(new MailMessage());
        }

        return [
            TrackService::class => $track,
            UserService::class => $userService,
            UserPassRecoverService::class => $recover,
            MailService::class => $this->createStub(MailService::class),
        ];
    }

    private function decode(string $output): array
    {
        $decoded = json_decode($output, true);
        if (!is_array($decoded)) {
            self::fail('Expected a JSON response');
        }

        return $decoded;
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    private function runRoute(
        string $method,
        string $route,
        array $definitions = [],
        array $paramsGet = [],
        array $paramsPost = []
    ): void {
        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest(
                $method,
                'index.php',
                array_merge(['r' => $route], $paramsGet),
                $paramsPost
            ),
            $definitions
        );

        IntegrationTestCase::runApp($container);
    }

    /**
     * @return array{body: string, code: int}
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    private function dispatchRoute(
        string $method,
        string $route,
        array $definitions = [],
        array $paramsGet = [],
        array $paramsPost = []
    ): array {
        if ($route === 'userPassReset/saveRequest') {
            $context = self::createStub(SessionContext::class);
            $context->method('getUserData')->willReturn(new UserDto());
            $definitions[Context::class] = $context;
        }

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest(
                $method,
                'index.php',
                array_merge(['r' => $route], $paramsGet),
                $paramsPost,
                [],
                ['REMOTE_ADDR' => '127.0.0.1']
            ),
            $definitions
        );

        ob_start();
        try {
            IntegrationTestCase::runApp($container);
        } finally {
            $echoed = (string)ob_get_clean();
        }

        /** @var \Klein\Response $response */
        $response = $container->get(\Klein\Response::class);
        $body = (string)$response->body();

        return [
            'body' => $body !== '' ? $body : $echoed,
            'code' => (int)$response->code(),
        ];
    }
}
