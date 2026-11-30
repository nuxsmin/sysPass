<?php
declare(strict_types=1);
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

namespace SP\Tests\Domain\Crypt\Services;

use SP\Core\Context\StatelessMasterKeyStore;
use PHPMailer\PHPMailer\Exception;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Constraint\Callback;
use PHPUnit\Framework\MockObject\MockObject;
use RuntimeException;
use SP\Domain\Core\Context\ContextException;
use SP\Domain\Common\Services\ServiceException;
use SP\Domain\Config\Dtos\ConfigRequest;
use SP\Domain\Config\Ports\ConfigService;
use SP\Domain\Core\Context\Context;
use SP\Domain\Core\Crypt\CryptInterface;
use SP\Domain\Core\Messages\FormatterInterface;
use SP\Domain\Core\Exceptions\ConstraintException;
use SP\Domain\Core\Exceptions\CryptException;
use SP\Domain\Core\Exceptions\QueryException;
use SP\Domain\Crypt\Services\TemporaryMasterPass;
use SP\Domain\Crypt\Ports\TemporaryKeyCleanup;
use SP\Domain\Crypt\Services\Hash;
use SP\Domain\Notification\Ports\MailService;
use SP\Domain\Notification\Dtos\MailMessage;
use SP\Domain\User\Ports\UserService;
use SP\Domain\Core\Exceptions\NoSuchItemException;
use SP\Tests\UnitaryTestCase;

/**
 * Class TemporaryMasterPassTest
 *
 */
#[Group('unitary')]
class TemporaryMasterPassTest extends UnitaryTestCase
{

    private ConfigService|MockObject $configService;
    private UserService|MockObject $userService;
    private MailService|MockObject $mailService;
    private CryptInterface|MockObject $crypt;
    private TemporaryKeyCleanup|MockObject $cleanup;
    private TemporaryMasterPass $temporaryMasterPass;

    #[Test]
    public function staleExpiryObservationCannotClearReplacementKey(): void
    {
        $this->configService->method('getByParam')->willReturnCallback(
            static fn(string $param) => match ($param) {
                'tempmaster_maxtime' => (string)(time() - 1),
                'tempmaster_passtime' => (string)(time() - 60),
                'tempmaster_attempts' => '0',
                default => null,
            }
        );
        $cleanup = $this->createMock(TemporaryKeyCleanup::class);
        $cleanup->expects(self::once())->method('cleanup')->willReturn(false);
        $this->configService->expects(self::never())->method('saveBatch');
        $service = new TemporaryMasterPass(
            $this->config, $this->eventDispatcherStub, $this->context, $this->configService,
            $this->userService, $this->mailService, $this->crypt,
            new StatelessMasterKeyStore($this->context), $cleanup
        );
        self::assertFalse($service->checkKey('synthetic expired key'));
    }

    public static function currentKeyCases(): array
    {
        return [
            'current' => ['current', 3600, 0, true],
            'replaced' => ['old', 3600, 0, false],
            'expired' => ['current', -1, 0, false],
            'disabled' => ['current', null, 0, false],
            'attempts exhausted' => ['current', 3600, 50, false],
        ];
    }

    #[Test]
    #[DataProvider('currentKeyCases')]
    public function currentKeyCheckDoesNotChangeAttempts(string $key, ?int $offset, int $attempts, bool $expected): void
    {
        $hash = Hash::hashKey('current');
        $this->configService->method('getByParam')->willReturnCallback(
            static fn(string $param) => match ($param) {
                'tempmaster_maxtime' => (string)($offset === null ? 0 : time() + $offset),
                'tempmaster_passtime' => (string)(time() - 10),
                'tempmaster_attempts' => (string)$attempts,
                'tempmaster_passhash' => $hash,
                default => null,
            }
        );
        $this->configService->expects(self::never())->method('save');
        $this->configService->expects(self::never())->method('saveBatch');
        self::assertSame($expected, $this->temporaryMasterPass->isCurrentKey($key));
    }

    /**
     * @throws Exception
     * @throws ServiceException
     * @throws ConstraintException
     * @throws QueryException
     */
    #[Test]
    public function testSendByEmailForAllUsers()
    {
        $key = self::$faker->sha1();
        $emails = array_map(static fn() => self::$faker->email(), range(0, 4));

        $this->userService
            ->expects(self::once())
            ->method('getUserEmailForAll')
            ->willReturn(array_map(static fn($email) => (object)['email' => $email], $emails));

        $formatter = $this->createStub(FormatterInterface::class);
        $formatter->method('formatDescription')->willReturnCallback(static fn(array $items) => implode(' ', $items));
        $this->mailService
            ->expects(self::once())
            ->method('send')
            ->with(self::anything(), $emails, self::callback(
                static fn(MailMessage $message) => str_contains(
                    $message->getDescription($formatter, false),
                    'select Temporary Master Password'
                )
            ));

        $this->temporaryMasterPass->sendByEmailForAllUsers($key);
    }

    /**
     * @throws CryptException
     * @throws NoSuchItemException
     * @throws ServiceException
     */
    #[Test]
    public function testGetUsingKey()
    {
        $masterPass = self::$faker->password();
        $masterKey = self::$faker->sha1();
        $key = self::$faker->sha1();

        $this->configService
            ->expects(self::exactly(2))
            ->method('getByParam')
            ->with(...self::withConsecutive(['tempmaster_pass'], ['tempmaster_passkey']))
            ->willReturn($masterPass, $masterKey);

        $this->crypt
            ->expects(self::once())
            ->method('decrypt')
            ->with($masterPass, $masterKey, $key)
            ->willReturn('test');

        self::assertEquals('test', $this->temporaryMasterPass->getUsingKey($key));
    }

    /**
     * @throws Exception
     * @throws ServiceException
     * @throws ConstraintException
     * @throws QueryException
     */
    #[Test]
    public function testSendByEmailForGroup()
    {
        $groupId = self::$faker->randomNumber();
        $key = self::$faker->sha1();
        $emails = array_map(static fn() => self::$faker->email(), range(0, 4));

        $this->userService
            ->expects(self::once())
            ->method('getUserEmailForGroup')
            ->with($groupId)
            ->willReturn(array_map(static fn($email) => (object)['email' => $email], $emails));

        $this->mailService
            ->expects(self::once())
            ->method('send')
            ->with(self::anything(), $emails, self::anything());

        $this->temporaryMasterPass->sendByEmailForGroup($groupId, $key);
    }

    /**
     * @throws ServiceException
     */
    #[Test]
    public function testCheckTempMasterPass()
    {
        $now = time();
        $pass = self::$faker->password();
        $hash = password_hash($pass, PASSWORD_BCRYPT);

        $this->configService
            ->expects(self::exactly(4))
            ->method('getByParam')
            ->with(
                ...
                self::withConsecutive(
                    ['tempmaster_maxtime'],
                    ['tempmaster_passtime'],
                    ['tempmaster_attempts'],
                    ['tempmaster_passhash']
                )
            )
            ->willReturn(
                (string)($now + 3600),
                (string)$now,
                (string)self::$faker->numberBetween(0, 49),
                $hash
            );

        $this->configService
            ->expects(self::never())
            ->method('save');

        self::assertTrue($this->temporaryMasterPass->checkKey($pass));
    }

    /**
     * @throws ServiceException
     */
    #[Test]
    public function testCheckTempMasterPassWithZeroMaxTime()
    {
        $pass = self::$faker->password();

        $this->configService
            ->expects(self::once())
            ->method('getByParam')
            ->with('tempmaster_maxtime')
            ->willReturn('0');

        $this->configService
            ->expects(self::never())
            ->method('save');

        self::assertFalse($this->temporaryMasterPass->checkKey($pass));
    }

    /**
     * @throws ServiceException
     */
    #[Test]
    public function testCheckTempMasterPassWithWrongKey()
    {
        $now = time();
        $pass = self::$faker->password();
        $hash = password_hash(self::$faker->sha1(), PASSWORD_BCRYPT);
        $attempts = self::$faker->numberBetween(0, 49);

        $this->configService
            ->expects(self::exactly(4))
            ->method('getByParam')
            ->with(
                ...
                self::withConsecutive(
                    ['tempmaster_maxtime'],
                    ['tempmaster_passtime'],
                    ['tempmaster_attempts'],
                    ['tempmaster_passhash']
                )
            )
            ->willReturn(
                (string)($now + 3600),
                (string)$now,
                (string)$attempts,
                $hash
            );

        $this->configService
            ->expects(self::once())
            ->method('save')
            ->with('tempmaster_attempts', $attempts + 1);

        self::assertFalse($this->temporaryMasterPass->checkKey($pass));
    }

    /**
     * @throws ServiceException
     */
    #[Test]
    public function testCheckTempMasterPassWithMaxAttempts()
    {
        $now = time();
        $pass = self::$faker->password();
        $hash = password_hash(self::$faker->sha1(), PASSWORD_BCRYPT);
        $attempts = self::$faker->numberBetween(0, 49);

        $this->configService
            ->expects(self::exactly(3))
            ->method('getByParam')
            ->with(
                ...
                self::withConsecutive(
                    ['tempmaster_maxtime'],
                    ['tempmaster_passtime'],
                    ['tempmaster_attempts']
                )
            )
            ->willReturn(
                (string)$now,
                (string)($now + 3600),
                '50'
            );

        $this->cleanup->expects(self::once())->method('cleanup')->willReturn(true);

        self::assertFalse($this->temporaryMasterPass->checkKey($pass));
    }

    #[Test]
    public function expiredTemporaryKeyValidationRequestsGuardedCleanup(): void
    {
        $this->configService->method('getByParam')->willReturnCallback(
            static fn(string $param) => match ($param) {
                'tempmaster_maxtime' => (string)(time() - 1),
                'tempmaster_passtime' => (string)(time() - 60),
                'tempmaster_attempts' => '0',
                default => null,
            }
        );
        $this->cleanup->expects(self::once())->method('cleanup')->willReturn(true);
        self::assertFalse($this->temporaryMasterPass->checkKey('synthetic expired key'));
    }

    /**
     * @throws ServiceException
     */
    #[Test]
    public function testCheckTempMasterPassWithNoConfigItem()
    {
        $pass = self::$faker->password();

        $this->configService
            ->expects(self::once())
            ->method('getByParam')
            ->willThrowException(NoSuchItemException::error('test'));

        $this->configService
            ->expects(self::never())
            ->method('save');

        self::assertFalse($this->temporaryMasterPass->checkKey($pass));
    }

    /**
     * @throws ServiceException
     */
    #[Test]
    public function testCheckTempMasterPassWithError()
    {
        $pass = self::$faker->password();

        $this->configService
            ->expects(self::once())
            ->method('getByParam')
            ->willThrowException(new RuntimeException('test'));

        $this->configService
            ->expects(self::never())
            ->method('save');

        $this->expectException(ServiceException::class);
        $this->expectExceptionMessage('Error while checking the temporary password');

        $this->temporaryMasterPass->checkKey($pass);
    }

    /**
     * @throws ServiceException
     * @throws ContextException
     */
    #[Test]
    public function testCreate()
    {
        $this->context->setTrasientKey(Context::MASTER_PASSWORD_KEY, 'test_master_pass');

        $this->crypt
            ->expects(self::once())
            ->method('makeSecuredKey')
            ->willReturn('super_secure_key');

        $this->crypt
            ->expects(self::once())
            ->method('encrypt')
            ->with('test_master_pass', self::anything(), self::anything())
            ->willReturn('super_secret');

        $this->configService
            ->expects(self::once())
            ->method('saveBatch')
            ->with(
                new Callback(static function (ConfigRequest $configRequest) {
                    return $configRequest->get('tempmaster_pass') === 'super_secret'
                           && $configRequest->get('tempmaster_passkey') === 'super_secure_key'
                           && !empty($configRequest->get('tempmaster_passhash'))
                           && !empty($configRequest->get('tempmaster_passtime'))
                           && $configRequest->get('tempmaster_maxtime') <= time() + 3600
                           && $configRequest->get('tempmaster_maxtime') > $configRequest->get('tempmaster_passtime')
                           && $configRequest->get('tempmaster_attempts') === '0';
                })
            );

        self::assertNotEmpty($this->temporaryMasterPass->create(3600));
        self::assertTrue($this->context->getTrasientKey('_tempmasterpass') === null, 'Generated keys must not persist in session state');
    }

    /**
     * @throws ServiceException
     * @throws ContextException
     */
    #[Test]
    public function testCreateWithError()
    {
        $this->context->setTrasientKey(Context::MASTER_PASSWORD_KEY, 'test_master_pass');

        $this->crypt
            ->expects(self::once())
            ->method('makeSecuredKey')
            ->willReturn('super_secure_key');

        $this->crypt
            ->expects(self::once())
            ->method('encrypt')
            ->with('test_master_pass', self::anything(), self::anything())
            ->willReturn('super_secret');

        $this->configService
            ->expects(self::once())
            ->method('saveBatch')
            ->with(
                new Callback(static function (ConfigRequest $configRequest) {
                    return $configRequest->get('tempmaster_pass') === 'super_secret'
                           && $configRequest->get('tempmaster_passkey') === 'super_secure_key'
                           && !empty($configRequest->get('tempmaster_passhash'))
                           && !empty($configRequest->get('tempmaster_passtime'))
                           && $configRequest->get('tempmaster_maxtime') <= time() + 3600
                           && $configRequest->get('tempmaster_maxtime') > $configRequest->get('tempmaster_passtime')
                           && $configRequest->get('tempmaster_attempts') === '0';
                })
            )
            ->willThrowException(new RuntimeException('test'));

        $this->expectException(ServiceException::class);
        $this->expectExceptionMessage('Error while generating the temporary password');

        $this->temporaryMasterPass->create(3600);
    }


    protected function setUp(): void
    {
        parent::setUp();

        $this->configService = $this->createMock(ConfigService::class);
        $this->userService = $this->createMock(UserService::class);
        $this->mailService = $this->createMock(MailService::class);
        $this->crypt = $this->createMock(CryptInterface::class);
        $this->cleanup = $this->createMock(TemporaryKeyCleanup::class);

        $this->temporaryMasterPass = new TemporaryMasterPass(
            $this->config,
            $this->eventDispatcherStub,
            $this->context,
            $this->configService,
            $this->userService,
            $this->mailService,
            $this->crypt,
            new StatelessMasterKeyStore($this->context),
            $this->cleanup
        );
    }


}
