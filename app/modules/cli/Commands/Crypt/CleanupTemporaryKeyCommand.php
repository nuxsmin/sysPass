<?php
declare(strict_types=1);
/**
 * sysPass
 * @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
 * This file is part of sysPass, distributed under the GNU General Public License v3 or later.
 */

namespace SP\Modules\Cli\Commands\Crypt;

use Psr\Log\LoggerInterface;
use SP\Domain\Config\Ports\ConfigFileService;
use SP\Domain\Crypt\Ports\TemporaryMasterPassService;
use SP\Modules\Cli\Commands\CommandBase;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;
use function SP\__;

#[AsCommand(name: 'sp:crypt:cleanup-temporary-key')]
final class CleanupTemporaryKeyCommand extends CommandBase
{
    public function __construct(
        private readonly TemporaryMasterPassService $temporaryMasterPassService,
        LoggerInterface $logger,
        ConfigFileService $config
    ) {
        parent::__construct($logger, $config);
    }

    protected function configure(): void
    {
        $this->setDescription(__('Temporary Password') . ' — ' . __('Delete'));
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!$this->configData->isInstalled()) {
            $output->writeln('<error>' . __('Not installed') . '</error>');
            return self::FAILURE;
        }
        try {
            $this->temporaryMasterPassService->cleanupExpired();
            return self::SUCCESS;
        } catch (Throwable) {
            $this->logger->error('Temporary password cleanup failed');
            $output->writeln('<error>' . __('Internal error') . '</error>');
            return self::FAILURE;
        }
    }
}
