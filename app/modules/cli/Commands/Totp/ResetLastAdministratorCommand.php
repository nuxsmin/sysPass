<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Cli\Commands\Totp;

use Psr\Log\LoggerInterface;
use SP\Domain\Config\Ports\ConfigFileService;
use SP\Domain\Crypt\Ports\MasterKeyStore;
use SP\Domain\Totp\Exceptions\TotpResetException;
use SP\Domain\Totp\Ports\OfflineTotpAdministratorReset;
use SP\Domain\Totp\UseCases\Dtos\ResetTotpOfflineCommand;
use SP\Domain\Totp\UseCases\ResetTotpOfflineUseCase;
use SP\Modules\Cli\Commands\CommandBase;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\Question;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;
use function SP\__;

#[AsCommand(name: 'sp:totp:reset-last-administrator')]
final class ResetLastAdministratorCommand extends CommandBase
{
    public function __construct(
        private readonly MasterKeyStore $keys,
        private readonly OfflineTotpAdministratorReset $reset,
        private readonly ResetTotpOfflineUseCase $resetTotp,
        LoggerInterface $logger,
        ConfigFileService $config
    ) {
        parent::__construct($logger, $config);
    }

    protected function configure(): void
    {
        $this->setDescription(__('Reset an enabled administrator authenticator during an offline restore'))
            ->addArgument('userId', InputArgument::REQUIRED, __('Stable User ID of the administrator'))
            ->addOption('offline', null, InputOption::VALUE_NONE, __('Acknowledge restore exclusion and session invalidation'))
            ->addOption('operation', null, InputOption::VALUE_REQUIRED, __('Verify a prior reset operation without repeating it'));
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $style = new SymfonyStyle($input, $output);
        $target = filter_var($input->getArgument('userId'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 65535],
        ]);
        $operation = $input->getOption('operation');
        if (PHP_SAPI !== 'cli' || !$this->configData->isInstalled() || !$input->isInteractive()
            || !$input->getOption('offline') || $target === false
            || ($operation !== null && (!is_string($operation) || preg_match('/\A[a-f0-9]{32}\z/', $operation) !== 1))
        ) {
            $style->error(__('Use an interactive server CLI, a valid User ID, and --offline. Keep general access closed.'));

            return self::FAILURE;
        }

        try {
            return RestoredMasterPassword::withUnlockedKey(
                $style,
                $this->keys,
                fn(): int => $this->resetOrVerify($style, $target, $operation)
            );
        } catch (TotpResetException $e) {
            $style->error(__($e->getMessage()));

            return self::FAILURE;
        } catch (Throwable) {
            $style->error(__('Unable to authorize or complete the reset. Keep general access closed.'));

            return self::FAILURE;
        }
    }

    private function resetOrVerify(SymfonyStyle $style, int $target, ?string $operation): int
    {
        if ($operation !== null) {
            if ($this->reset->offlineResetWasCommitted($target, $operation)) {
                $style->success(__('This reset was already committed. Verify restricted administrator access before reopening.'));

                return self::SUCCESS;
            }
            $style->error(__('This reset could not be verified. Keep general access closed and inspect the target again.'));

            return self::FAILURE;
        }
        $case = $this->reset->inspectOfflineReset($target);
        if ($case === null || preg_match('/[\x00-\x1f\x7f]/', $case->login) !== 0) {
            $style->error(__('Unable to identify an eligible administrator. Keep general access closed.'));

            return self::FAILURE;
        }

        $confirmation = 'RESET ' . $target . ' ' . $case->login;
        $style->text(sprintf(__('Record operation %s for User ID %d, case revision %s.'), $case->operationId, $target, $case->revision));
        $style->text(__('This revokes the previous authenticator and codes. The administrator must sign in and enroll again.'));
        $style->text(__('Proceed only after revocation verification, independent identity verification and confirmation that no enabled administrator can sign in because of TOTP.'));
        $answer = $style->askQuestion(new Question(
            sprintf(__('Type "%s" to confirm this User'), OutputFormatter::escape($confirmation))
        ));
        if ($answer !== $confirmation) {
            $style->error(__('Reset confirmation did not match. Keep general access closed.'));

            return self::FAILURE;
        }

        $uid = function_exists('posix_geteuid') ? posix_geteuid() : null;
        $namespace = PHP_OS_FAMILY === 'Linux' ? @readlink('/proc/self/ns/user') : false;
        $this->resetTotp->execute(new ResetTotpOfflineCommand($case, $uid, $namespace === false ? null : $namespace));

        $style->success(__('Reset pending. Keep general access closed until restricted administrator sign-in and re-enrollment succeed.'));

        return self::SUCCESS;
    }
}
