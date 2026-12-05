<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Cli\Commands\Totp;

use SP\Domain\Crypt\Ports\MasterKeyStore;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Question\Question;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Console\Terminal;
use function SP\__;

final class RestoredMasterPassword
{
    /** @param callable(): int $authorized */
    public static function withUnlockedKey(SymfonyStyle $style, MasterKeyStore $keys, callable $authorized): int
    {
        try {
            $question = new Question(__('Current master password of the restored installation'));
            $question->setHidden(true)->setHiddenFallback(false)->setTrimmable(false)
                ->setNormalizer(static fn(?string $answer): string => rtrim($answer ?? '', "\r\n"));
            $terminalSettings = DIRECTORY_SEPARATOR !== '\\' && stream_isatty(STDIN) && Terminal::hasSttyAvailable()
                ? trim((string)shell_exec('stty -g 2>/dev/null'))
                : '';
            try {
                $password = $style->askQuestion($question);
            } finally {
                // The hidden reader can throw on EOF before restoring the terminal.
                if ($terminalSettings !== '') {
                    shell_exec('stty ' . escapeshellarg($terminalSettings) . ' 2>/dev/null');
                }
            }
            if (!is_string($password) || $password === '') {
                $style->error(__('The current master password is required. Keep general access closed.'));

                return Command::FAILURE;
            }
            $keys->set($password);
            unset($password);

            return $authorized();
        } finally {
            unset($password);
            $keys->clear();
        }
    }
}
