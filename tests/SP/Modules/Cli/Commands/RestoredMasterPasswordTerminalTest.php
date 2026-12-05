<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Tests\Modules\Cli\Commands;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

#[Group('integration')]
final class RestoredMasterPasswordTerminalTest extends TestCase
{
    #[TestWith(['reset', 'eof'])]
    #[TestWith(['revoke', 'eof'])]
    #[TestWith(['reset', 'correct'])]
    #[TestWith(['revoke', 'correct'])]
    #[TestWith(['reset', 'unavailable'])]
    #[TestWith(['revoke', 'unavailable'])]
    public function testHiddenPromptRestoresTerminalSettings(string $command, string $scenario): void
    {
        if (PHP_OS_FAMILY !== 'Linux' || !function_exists('posix_ttyname') || !function_exists('proc_open')
            || !function_exists('shell_exec') || trim((string)shell_exec('command -v script')) === ''
            || trim((string)shell_exec('command -v stty')) === ''
        ) {
            self::markTestSkipped('Requires Linux PTYs, script and stty');
        }

        $arguments = [PHP_BINARY, __DIR__ . '/RestoredMasterPasswordTerminalProbe.inc', $command, $scenario];
        $process = proc_open(
            ['script', '-qefc', 'exec ' . implode(' ', array_map('escapeshellarg', $arguments)), '/dev/null'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        self::assertIsResource($process);
        [$input, $output] = $pipes;
        stream_set_blocking($output, false);
        $transcript = '';
        $sent = false;
        $exit = null;
        try {
            $deadline = hrtime(true) + 10_000_000_000;
            do {
                $transcript .= stream_get_contents($output);
                $state = proc_get_status($process);
                if (!$state['running']) {
                    $exit = $state['exitcode'];
                    $transcript .= stream_get_contents($output);
                    break;
                }
                if (!$sent && $scenario !== 'unavailable'
                    && preg_match('#Terminal: (/dev/pts/[0-9]+)#', $transcript, $match) === 1
                    && str_contains($transcript, 'Current master password of the restored installation')
                    && $this->isEchoDisabled($match[1])
                ) {
                    fwrite($input, $scenario === 'eof' ? "\x04" : "  synthetic-terminal\tpassword  \n");
                    $sent = true;
                }
                usleep(15_000);
            } while (hrtime(true) < $deadline);
        } finally {
            if ($exit === null) {
                proc_terminate($process);
            }
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            proc_close($process);
        }
        $accepted = $scenario === 'correct';
        self::assertSame($scenario !== 'unavailable', $sent, 'Waited for hidden input on the terminal');
        self::assertSame($accepted ? 0 : 1, $exit);
        self::assertFalse(str_contains($transcript, 'synthetic-terminal'), 'The credential was echoed');
        $calls = (int)$accepted;
        self::assertStringContainsString("Summary: sets=$calls checks=$calls clears=1 cleared=1 restored=1", $transcript);
    }

    private function isEchoDisabled(string $tty): bool
    {
        $settings = shell_exec('stty -a -F ' . escapeshellarg($tty) . ' 2>/dev/null');

        return is_string($settings) && preg_match('/(?:^|[;\s])-echo(?=[;\s])/', $settings) === 1;
    }
}
