<?php
/*
 * @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
 */

declare(strict_types=1);

namespace SP\Modules\Cli\Commands\Totp;

use Psr\Log\LoggerInterface;
use SP\Domain\Config\Ports\ConfigFileService;
use SP\Domain\Crypt\Ports\MasterKeyStore;
use SP\Domain\Totp\Ports\RestoredRecoveryCodeRepository;
use SP\Modules\Cli\Commands\CommandBase;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\Question;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;
use function SP\__;

#[AsCommand(name: 'sp:totp:revoke-restored-codes')]
final class RevokeRestoredCodesCommand extends CommandBase
{
    public function __construct(
        private readonly MasterKeyStore $keys,
        private readonly RestoredRecoveryCodeRepository $recovery,
        LoggerInterface $logger,
        ConfigFileService $config
    ) {
        parent::__construct($logger, $config);
    }

    protected function configure(): void
    {
        $this->setDescription(__('Revoke all TOTP recovery codes during an offline restore'))
            ->addOption('offline', null, InputOption::VALUE_NONE, __('Acknowledge deployment-wide write exclusion and session invalidation'))
            ->addOption('verify-only', null, InputOption::VALUE_NONE, __('Check that recovery sets and verifiers are empty'));
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $style = new SymfonyStyle($input, $output);
        if (PHP_SAPI !== 'cli' || !$this->configData->isInstalled() || !$input->isInteractive() || !$input->getOption('offline')) {
            $style->error(__('Use an interactive server CLI on the restored installation. Confirm the offline restore prerequisites with --offline.'));

            return self::FAILURE;
        }

        try {
            $question = new Question(__('Current master password of the restored installation'));
            $question->setHidden(true)->setHiddenFallback(false)->setTrimmable(false)
                ->setNormalizer(static fn(?string $answer): string => rtrim($answer ?? '', "\r\n"));
            try {
                $password = $style->askQuestion($question);
                if (!is_string($password) || $password === '') {
                    $style->error(__('The current master password is required. Keep general access closed.'));

                    return self::FAILURE;
                }
                $this->keys->set($password);
                unset($password);

                if ($input->getOption('verify-only')) {
                    if (!$this->recovery->restoredCodesAreRevoked()) {
                        $style->error(__('Recovery sets or verifiers remain. Keep general access closed.'));

                        return self::FAILURE;
                    }
                } else {
                    $this->recovery->revokeRestoredCodes();
                }
            } finally {
                unset($password);
                $this->keys->clear();
            }
        } catch (Throwable) {
            $style->error(__('Unable to authorize or complete recovery-code revocation or verification. Keep general access closed.'));

            return self::FAILURE;
        }

        $style->success(__('No TOTP recovery sets or verifiers remain. Keep general access closed until restricted administrator sign-in is verified.'));

        return self::SUCCESS;
    }
}
