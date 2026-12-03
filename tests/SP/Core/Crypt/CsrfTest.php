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

namespace SP\Tests\Core\Crypt;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use SP\Core\Crypt\Csrf;
use SP\Domain\Crypt\Services\Hash;
use SP\Domain\Config\Ports\ConfigDataInterface;
use SP\Domain\Core\Context\SessionContext;
use SP\Domain\Http\Method;
use SP\Domain\Http\Ports\RequestService;
use SP\Tests\UnitaryTestCase;

/**
 * Class CsrfTest
 *
 */
#[Group('unitary')]
class CsrfTest extends UnitaryTestCase
{

    private SessionContext|MockObject      $sessionContext;
    private RequestService|MockObject      $requestInterface;
    private ConfigDataInterface|MockObject $configData;
    private Csrf                               $csrf;

    public static function httpMethodDataProvider(): array
    {
        return [
            [Method::POST, 'test'],
            [Method::GET, 'XMLHttpRequest']
        ];
    }

    #[Test]
    public function testInitialize()
    {
        $this->sessionContext
            ->expects(self::once())
            ->method('isLoggedIn')
            ->willReturn(true);

        $this->sessionContext
            ->expects(self::once())
            ->method('getCSRF')
            ->willReturn(null);

        $this->sessionContext
            ->expects(self::once())
            ->method('setCSRF')
            ->willReturnCallback(static function (string $token): void {
                self::assertTrue(preg_match('/^v2\.[a-f0-9]{64}$/D', $token) === 1);
            });

        $this->csrf->initialize();
    }

    #[Test]
    public function environmentBootstrapReplacesLegacyTokens(): void
    {
        $this->sessionContext->method('isLoggedIn')->willReturn(true);
        $this->sessionContext->method('getCSRF')->willReturn('legacy-token');
        $this->sessionContext->expects(self::once())->method('setCSRF')
            ->willReturnCallback(static function (string $token): void {
                self::assertTrue(preg_match('/^v2\.[a-f0-9]{64}$/D', $token) === 1);
            });

        $this->csrf->initialize(renewLegacy: true);
    }

    /**
     * @return void
     */
    #[DataProvider('httpMethodDataProvider')]
    #[Test]
    public function testCheckWithValidToken(Method $method, string $header)
    {
        $salt = self::$faker->sha1;
        $userAgent = self::$faker->userAgent;
        $ipv4 = self::$faker->ipv4;
        $key = Hash::signMessage(sha1($userAgent . $ipv4), $salt);

        $this->requestInterface
            ->expects(self::once())
            ->method('getMethod')
            ->willReturn($method);

        $this->requestInterface
            ->expects(self::exactly(3))
            ->method('getHeader')
            ->with(...self::withConsecutive(['X-Requested-With'], ['X-CSRF'], ['User-Agent']))
            ->willReturn($header, $key, $userAgent);

        $this->requestInterface
            ->expects(self::once())
            ->method('getClientAddress')
            ->willReturn($ipv4);

        $this->configData
            ->expects(self::once())
            ->method('getPasswordSalt')
            ->willReturn($salt);

        $this->sessionContext
            ->expects(self::once())
            ->method('isLoggedIn')
            ->willReturn(true);

        $this->sessionContext
            ->expects(self::once())
            ->method('getCSRF')
            ->willReturn($key);

        self::assertTrue($this->csrf->check());
    }

    #[Test]
    public function legacyTokenMustMatchTheTokenIssuedToTheSession(): void
    {
        $salt = bin2hex(random_bytes(32));
        $address = '192.0.2.1';
        $userAgent = 'Synthetic test agent';
        $token = Hash::signMessage(sha1($userAgent . $address), $salt);

        $this->sessionContext->method('isLoggedIn')->willReturn(true);
        $this->sessionContext->method('getCSRF')
            ->willReturn(Hash::signMessage(sha1('Different agent' . $address), $salt));
        $this->requestInterface->method('getMethod')->willReturn(Method::POST);
        $this->requestInterface->method('getClientAddress')->willReturn($address);
        $this->requestInterface->method('getHeader')->willReturnMap([
            ['X-Requested-With', 'XMLHttpRequest'],
            ['X-CSRF', $token],
            ['User-Agent', $userAgent],
        ]);
        $this->configData->method('getPasswordSalt')->willReturn($salt);

        self::assertFalse($this->csrf->check());
    }


    /**
     * @return void
     */
    #[DataProvider('httpMethodDataProvider')]
    #[Test]
    public function testCheckWithInvalidToken(Method $method, string $header)
    {
        $this->requestInterface
            ->expects(self::once())
            ->method('getMethod')
            ->willReturn($method);

        $this->requestInterface
            ->expects(self::exactly(3))
            ->method('getHeader')
            ->with(...self::withConsecutive(['X-Requested-With'], ['X-CSRF'], ['User-Agent']))
            ->willReturn($header, self::$faker->sha1, self::$faker->userAgent);

        $this->requestInterface
            ->expects(self::once())
            ->method('getClientAddress')
            ->willReturn(self::$faker->ipv4);

        $this->configData
            ->expects(self::once())
            ->method('getPasswordSalt')
            ->willReturn(self::$faker->sha1);

        $this->sessionContext
            ->expects(self::once())
            ->method('isLoggedIn')
            ->willReturn(true);

        $this->sessionContext
            ->expects(self::once())
            ->method('getCSRF')
            ->willReturn(self::$faker->sha1);

        self::assertFalse($this->csrf->check());
    }

    /**
     * @return void
     */
    #[DataProvider('httpMethodDataProvider')]
    #[Test]
    public function testCheckWithNoToken(Method $method, string $header)
    {
        $this->requestInterface
            ->expects(self::once())
            ->method('getMethod')
            ->willReturn($method);

        $this->requestInterface
            ->expects(self::exactly(2))
            ->method('getHeader')
            ->with(...self::withConsecutive(['X-Requested-With'], ['X-CSRF']))
            ->willReturn($header, '');

        $this->sessionContext
            ->expects(self::once())
            ->method('isLoggedIn')
            ->willReturn(true);

        $this->sessionContext
            ->expects(self::once())
            ->method('getCSRF')
            ->willReturn(self::$faker->sha1);

        self::assertFalse($this->csrf->check());
    }

    /**
     * @return void
     */
    #[Test]
    public function testCheckWithNoLogin()
    {
        $this->requestInterface
            ->expects(self::once())
            ->method('getMethod')
            ->willReturn(Method::GET);

        $this->requestInterface
            ->expects(self::once())
            ->method('getHeader')
            ->with('X-Requested-With')
            ->willReturn('test');

        $this->sessionContext
            ->expects(self::once())
            ->method('isLoggedIn')
            ->willReturn(false);

        self::assertTrue($this->csrf->check());
    }

    /**
     * @return void
     */
    #[Test]
    public function testCheckWithNoCsrf()
    {
        $this->requestInterface
            ->expects(self::once())
            ->method('getMethod')
            ->willReturn(Method::GET);

        $this->requestInterface
            ->expects(self::once())
            ->method('getHeader')
            ->with('X-Requested-With')
            ->willReturn('test');

        $this->sessionContext
            ->expects(self::once())
            ->method('isLoggedIn')
            ->willReturn(true);

        $this->sessionContext
            ->expects(self::once())
            ->method('getCSRF')
            ->willReturn(null);

        self::assertTrue($this->csrf->check());
    }

    #[Test]
    public function protectedGetRejectsLegacyTokenEvenWhenTheHeaderMatches(): void
    {
        $this->sessionContext->method('isLoggedIn')->willReturn(true);
        $this->sessionContext->method('getAuthCompleted')->willReturn(true);
        $this->sessionContext->method('getCSRF')->willReturn('legacy-token');
        $this->requestInterface->expects(self::once())->method('getHeader')->with('X-CSRF')->willReturn('legacy-token');

        self::assertFalse($this->csrf->checkProtectedGet());
    }

    #[Test]
    public function protectedGetRejectsATokenWithoutAnIssuedSessionToken(): void
    {
        $this->sessionContext->method('isLoggedIn')->willReturn(true);
        $this->sessionContext->method('getAuthCompleted')->willReturn(true);
        $this->sessionContext->method('getCSRF')->willReturn(null);
        $this->requestInterface->method('getHeader')->willReturn('v2.' . bin2hex(random_bytes(32)));

        self::assertFalse($this->csrf->checkProtectedGet());
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->sessionContext = $this->createMock(SessionContext::class);
        $this->requestInterface = $this->createMock(RequestService::class);
        $this->configData = $this->createMock(ConfigDataInterface::class);

        $this->csrf = new Csrf($this->sessionContext, $this->requestInterface, $this->configData);
    }
}
