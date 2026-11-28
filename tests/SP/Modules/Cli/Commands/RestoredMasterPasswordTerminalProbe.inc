<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

use Psr\Log\NullLogger;
use SP\Domain\Config\Adapters\ConfigData;
use SP\Domain\Config\Ports\ConfigDataInterface;
use SP\Domain\Config\Ports\ConfigFileService;
use SP\Domain\Crypt\Ports\MasterKeyStore;
use SP\Domain\Totp\Models\OfflineTotpResetCase;
use SP\Domain\Totp\Ports\OfflineTotpAdministratorReset;
use SP\Domain\Totp\Ports\RestoredRecoveryCodeRepository;
use SP\Domain\Totp\UseCases\ResetTotpOfflineUseCase;
use SP\Modules\Cli\Commands\Totp\ResetLastAdministratorCommand;
use SP\Modules\Cli\Commands\Totp\RevokeRestoredCodesCommand;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\ConsoleOutput;

$root = dirname(__DIR__, 5);
define('APP_PATH', $root . '/app');
require $root . '/vendor/autoload.php';
require $root . '/lib/BaseFunctions.php';

const SYNTHETIC_PASSWORD = "  synthetic-terminal\tpassword  ";

if (!stream_isatty(STDIN) || !stream_isatty(STDOUT)) {
    throw new RuntimeException('Expected a real terminal');
}
// Use a non-default setting to verify exact restoration.
shell_exec('stty -echoctl');
$originalSettings = shell_exec('stty -g');
echo 'Terminal: ' . posix_ttyname(STDIN) . PHP_EOL;
if ($argv[2] === 'unavailable') {
    QuestionHelper::disableStty();
}

$keys = new class implements MasterKeyStore {
    private ?string $key = null;
    public int $sets = 0;
    public int $clears = 0;

    public function get(): string
    {
        return $this->key ?? '';
    }

    public function set(#[SensitiveParameter] string $masterKey): void
    {
        ++$this->sets;
        if (!hash_equals(SYNTHETIC_PASSWORD, $masterKey)) {
            throw new RuntimeException('Synthetic authorization denied');
        }
        $this->key = $masterKey;
    }

    public function clear(): void
    {
        ++$this->clears;
        $this->key = null;
    }
};
$config = new class implements ConfigFileService {
    public function getConfigData(): ConfigDataInterface
    {
        return (new ConfigData())->setInstalled(true);
    }

    public function reload(): ConfigDataInterface
    {
        return $this->getConfigData();
    }

    public function save(ConfigDataInterface $configData, ?bool $commit = true): ConfigFileService
    {
        throw new LogicException('Unexpected configuration write');
    }

    public function getPersistedBackupHash(): ?string
    {
        return null;
    }

    public function generateUpgradeKey(): ConfigFileService
    {
        throw new LogicException('Unexpected upgrade');
    }
};
$operations = new class($keys) implements OfflineTotpAdministratorReset, RestoredRecoveryCodeRepository {
    public int $checks = 0;

    public function __construct(private readonly MasterKeyStore $keys)
    {
    }

    public function inspectOfflineReset(int $targetId): ?OfflineTotpResetCase
    {
        throw new LogicException('Unexpected reset inspection');
    }

    public function resetLastAdministrator(OfflineTotpResetCase $case, ?int $uid, ?string $userNamespace): bool
    {
        throw new LogicException('Unexpected reset write');
    }

    public function offlineResetWasCommitted(int $targetId, string $operationId): bool
    {
        return $this->restoredCodesAreRevoked();
    }

    public function revokeRestoredCodes(): void
    {
        throw new LogicException('Unexpected revocation');
    }

    public function restoredCodesAreRevoked(): bool
    {
        ++$this->checks;

        return hash_equals(SYNTHETIC_PASSWORD, $this->keys->get());
    }
};
if ($argv[1] === 'reset') {
    $command = new ResetLastAdministratorCommand($keys, $operations, new ResetTotpOfflineUseCase($operations), new NullLogger(), $config);
    $input = new ArrayInput(['userId' => '7', '--offline' => true, '--operation' => str_repeat('a', 32)]);
} else {
    $command = new RevokeRestoredCodesCommand($keys, $operations, new NullLogger(), $config);
    $input = new ArrayInput(['--offline' => true, '--verify-only' => true]);
}
$status = $command->run($input, new ConsoleOutput());
printf(
    "Summary: sets=%d checks=%d clears=%d cleared=%d restored=%d\n",
    $keys->sets,
    $operations->checks,
    $keys->clears,
    (int)($keys->get() === ''),
    (int)($originalSettings === shell_exec('stty -g'))
);
exit($status);
