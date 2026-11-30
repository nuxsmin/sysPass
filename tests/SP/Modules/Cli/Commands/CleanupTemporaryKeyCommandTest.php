<?php
declare(strict_types=1);
/**
 * sysPass
 * @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
 * This file is part of sysPass, distributed under the GNU General Public License v3 or later.
 */

namespace SP\Tests\Modules\Cli\Commands;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use SP\Domain\Config\Ports\ConfigDataInterface;
use SP\Domain\Config\Ports\ConfigFileService;
use SP\Domain\Crypt\Ports\TemporaryMasterPassService;
use SP\Modules\Cli\Commands\Crypt\CleanupTemporaryKeyCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class CleanupTemporaryKeyCommandTest extends TestCase
{
    #[Test]
    public function scheduledCleanupInvokesCleanupWithoutCredentials(): void
    {
        $data = $this->createStub(ConfigDataInterface::class);
        $data->method('isInstalled')->willReturn(true);
        $config = $this->createStub(ConfigFileService::class);
        $config->method('getConfigData')->willReturn($data);
        $service = $this->createMock(TemporaryMasterPassService::class);
        $service->expects(self::once())->method('cleanupExpired')->willReturn(true);
        $command = new CleanupTemporaryKeyCommand($service, $this->createStub(LoggerInterface::class), $config);
        $tester = new CommandTester($command);
        self::assertSame(Command::SUCCESS, $tester->execute([], ['interactive' => false]));
    }

    #[Test]
    public function cleanupFailureReturnsFailureWithoutExposingDetails(): void
    {
        $data = $this->createStub(ConfigDataInterface::class);
        $data->method('isInstalled')->willReturn(true);
        $config = $this->createStub(ConfigFileService::class);
        $config->method('getConfigData')->willReturn($data);
        $service = $this->createStub(TemporaryMasterPassService::class);
        $service->method('cleanupExpired')->willThrowException(new \RuntimeException('synthetic internal detail'));
        $tester = new CommandTester(new CleanupTemporaryKeyCommand($service, $this->createStub(LoggerInterface::class), $config));
        self::assertSame(Command::FAILURE, $tester->execute([], ['interactive' => false]));
        self::assertStringNotContainsString('synthetic internal detail', $tester->getDisplay());
    }

    #[Test]
    public function uninstalledApplicationDoesNotRunCleanup(): void
    {
        $data = $this->createStub(ConfigDataInterface::class);
        $data->method('isInstalled')->willReturn(false);
        $config = $this->createStub(ConfigFileService::class);
        $config->method('getConfigData')->willReturn($data);
        $service = $this->createMock(TemporaryMasterPassService::class);
        $service->expects(self::never())->method('cleanupExpired');
        $tester = new CommandTester(new CleanupTemporaryKeyCommand($service, $this->createStub(LoggerInterface::class), $config));
        self::assertSame(Command::FAILURE, $tester->execute([], ['interactive' => false]));
    }

    #[Test]
    #[RunInSeparateProcess]
    public function uninstalledMessageUsesTheConfiguredLocale(): void
    {
        if (setlocale(LC_ALL, 'es_ES.UTF-8', 'es_ES.utf8') === false) {
            self::markTestSkipped('Spanish locale is not installed');
        }
        putenv('LANGUAGE=es_ES');
        bindtextdomain('messages', dirname(__DIR__, 5) . '/app/locales');
        bind_textdomain_codeset('messages', 'UTF-8');
        textdomain('messages');
        $data = $this->createStub(ConfigDataInterface::class);
        $data->method('isInstalled')->willReturn(false);
        $config = $this->createStub(ConfigFileService::class);
        $config->method('getConfigData')->willReturn($data);
        $command = new CleanupTemporaryKeyCommand(
            $this->createStub(TemporaryMasterPassService::class), $this->createStub(LoggerInterface::class), $config
        );
        self::assertStringContainsString('Clave Temporal', $command->getDescription());
        $tester = new CommandTester($command);
        $tester->execute([], ['interactive' => false]);
        self::assertStringContainsString('No instalado', $tester->getDisplay());

        $installed = $this->createStub(ConfigDataInterface::class);
        $installed->method('isInstalled')->willReturn(true);
        $installedConfig = $this->createStub(ConfigFileService::class);
        $installedConfig->method('getConfigData')->willReturn($installed);
        $service = $this->createStub(TemporaryMasterPassService::class);
        $service->method('cleanupExpired')->willThrowException(new \RuntimeException('synthetic internal detail'));
        $failure = new CommandTester(new CleanupTemporaryKeyCommand($service, $this->createStub(LoggerInterface::class), $installedConfig));
        self::assertSame(Command::FAILURE, $failure->execute([], ['interactive' => false]));
        self::assertStringContainsString('Error interno', $failure->getDisplay());
        self::assertStringNotContainsString('synthetic internal detail', $failure->getDisplay());
    }
}
