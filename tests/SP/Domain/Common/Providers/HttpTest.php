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

namespace SP\Tests\Domain\Common\Providers;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\MockObject\Exception;
use PHPUnit\Framework\TestCase;
use SP\Domain\Common\Providers\Http;
use SP\Domain\Config\Ports\ConfigDataInterface;
use SP\Domain\Http\Ports\RequestService;

/**
 * Class HttpUtilTest
 */
#[Group('unitary')]
class HttpTest extends TestCase
{

    /**
     * @throws Exception
     */
    #[Test]
    public function testCheckHttps()
    {
        $configData = $this->createMock(ConfigDataInterface::class);
        $request = $this->createMock(RequestService::class);

        $configData->expects($this->once())
                   ->method('isHttpsEnabled')
                   ->willReturn(true);

        $request->expects($this->once())
                ->method('isHttps')
                ->willReturn(false);

        $request->expects($this->once())
                ->method('getServerPort')
                ->willReturn(8080);

        $request->expects($this->once())
                ->method('getHttpHost')
                ->willReturn('localhost');

        $request->expects($this->once())
                ->method('getServer')
                ->with('REQUEST_URI')
                ->willReturn('/index.php');

        Http::checkHttps($configData, $request);
    }

    /**
     * @throws Exception
     */
    #[Test]
    public function testCheckHttpsWithNoHttpsEnabled()
    {
        $configData = $this->createMock(ConfigDataInterface::class);
        $request = $this->createMock(RequestService::class);

        $configData->expects($this->once())
                   ->method('isHttpsEnabled')
                   ->willReturn(false);

        $request->expects($this->never())
                ->method('isHttps');

        $request->expects($this->never())
                ->method('getServerPort');

        $request->expects($this->never())
                ->method('getHttpHost');

        $request->expects($this->never())
                ->method('getServer');

        Http::checkHttps($configData, $request);
    }

    /**
     * @throws Exception
     */
    #[Test]
    public function testCheckHttpsWithHttpsEnabledAndHttpsRequest()
    {
        $configData = $this->createMock(ConfigDataInterface::class);
        $request = $this->createMock(RequestService::class);

        $configData->expects($this->once())
                   ->method('isHttpsEnabled')
                   ->willReturn(true);

        $request->expects($this->once())
                ->method('isHttps')
                ->willReturn(true);

        $request->expects($this->never())
                ->method('getServerPort');

        $request->expects($this->never())
                ->method('getHttpHost');

        $request->expects($this->never())
                ->method('getServer');

        Http::checkHttps($configData, $request);
    }

    #[Test]
    #[TestWith(['http-vault.example:80', null, 'https://http-vault.example'])]
    #[TestWith(['vault.example:8443', null, 'https://vault.example:8443'])]
    #[TestWith(['[2001:db8::1]:8443', '', 'https://[2001:db8::1]:8443'])]
    #[TestWith(['internal.example:8080', 'https://vault.example:9443/vault', 'https://vault.example:9443'])]
    #[TestWith(['internal.example', 'https://vault.example:443/vault', 'https://vault.example'])]
    #[TestWith(['internal.example', 'https://vault.example:9443/vault', 'https://vault.example:9443/vault', '/index.php?r=account/viewLink/synthetic'])]
    #[TestWith(['vault.example/other', null, null])]
    #[TestWith(['vault.example', 'https://user@vault.example', null])]
    public function buildsAnHttpsRedirectFromAValidAuthority(
        string $authority,
        ?string $applicationUrl,
        ?string $expectedOrigin,
        string $target = '/vault/index.php?r=account/viewLink/synthetic&value=encoded%2Bfixture'
    ): void {
        $request = self::createStub(RequestService::class);
        $request->method('getServer')->willReturnMap([
            ['HTTP_HOST', $authority],
            ['REQUEST_URI', $target],
        ]);

        self::assertSame(
            $expectedOrigin === null ? null : $expectedOrigin . $target,
            Http::getHttpsRedirectUrl($request, $applicationUrl)
        );
    }
}
