<?php
declare(strict_types=1);
/**
 * sysPass
 * @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
 * This file is part of sysPass, distributed under the GNU General Public License v3 or later.
 * Exercises cleanup only against the disposable UI-runner database.
 */

use SP\Domain\Database\Enums\DbStorageDriver;
use SP\Domain\Database\Ports\DbStorageHandler;
use SP\Infrastructure\Crypt\TemporaryKeyCleanup;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

$runRoot = getenv('SP_UI_RUN_ROOT') ?: '';
$runId = getenv('SP_UI_RUN_ID') ?: '';
$dbName = getenv('DATABASE_NAME') ?: '';
if ($runRoot === '' || $runId === '' || !is_file($runRoot . '/owner')
    || trim((string)file_get_contents($runRoot . '/owner')) !== $runId
    || !preg_match('/^sp_ui_[a-f0-9]+$/', $dbName) || getenv('DATABASE_HOST') !== 'db') {
    throw new RuntimeException('Temporary key cleanup fixture requires the runner-owned database');
}

$pdo = new PDO('mysql:host=db;dbname=' . $dbName . ';charset=utf8mb4', getenv('DATABASE_USER'), getenv('DATABASE_PASSWORD'), [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_EMULATE_PREPARES => false,
]);
$storage = new class($pdo) implements DbStorageHandler {
    public function __construct(private PDO $pdo) {}
    public function getConnection(): PDO { return $this->pdo; }
    public function getConnectionSimple(): PDO { return $this->pdo; }
    public function getDriver(): DbStorageDriver { return DbStorageDriver::mysql; }
};
$cleanup = new TemporaryKeyCleanup($storage);
$readyFile = $runRoot . '/temp/temporary-cleanup-child-ready';

if (($argv[1] ?? '') === '--race-child') {
    file_put_contents($readyFile, 'ready');
    exit($cleanup->cleanup() ? 1 : 0);
}

$params = ['tempmaster_pass', 'tempmaster_passkey', 'tempmaster_passhash', 'tempmaster_passtime', 'tempmaster_maxtime', 'tempmaster_attempts'];
$save = $pdo->prepare('INSERT INTO Config (parameter, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)');
$seed = static function (int $expiry, int $attempts) use ($save): void {
    foreach ([
        'tempmaster_pass' => 'synthetic-ciphertext', 'tempmaster_passkey' => 'synthetic-key',
        'tempmaster_passhash' => 'synthetic-hash', 'tempmaster_passtime' => (string)(time() - 60),
        'tempmaster_maxtime' => (string)$expiry, 'tempmaster_attempts' => (string)$attempts,
    ] as $param => $value) {
        $save->execute([$param, $value]);
    }
};
$fetch = $pdo->prepare('SELECT value FROM Config WHERE parameter = ?');
$value = static function (string $param) use ($fetch): string {
    $fetch->execute([$param]);
    return (string)$fetch->fetchColumn();
};
$require = static function (bool $condition, string $message): void {
    if (!$condition) { throw new RuntimeException($message); }
};

if (($argv[1] ?? '') === '--prepare-command') {
    $seed(time() - 1, 0);
    exit(0);
}
if (($argv[1] ?? '') === '--verify-command') {
    try {
        foreach ($params as $param) {
            $require($value($param) === (str_ends_with($param, 'time') || $param === 'tempmaster_attempts' ? '0' : ''), 'Scheduled cleanup left expired material');
        }
        echo "Scheduled temporary-key cleanup passed\n";
    } finally {
        $delete = $pdo->prepare('DELETE FROM Config WHERE parameter = ?');
        foreach ($params as $param) { $delete->execute([$param]); }
    }
    exit(0);
}

$process = null;
try {
    $seed(time() + 3600, 0);
    $require(!$cleanup->cleanup(), 'Active temporary material was removed');
    $require($value('tempmaster_pass') === 'synthetic-ciphertext', 'Active temporary material changed');
    $seed(time() - 1, 0);
    $require($cleanup->cleanup(), 'Expired temporary material was not removed');
    foreach ($params as $param) {
        $require($value($param) === (str_ends_with($param, 'time') || $param === 'tempmaster_attempts' ? '0' : ''), 'Expired temporary material remains');
    }
    $require(!$cleanup->cleanup(), 'Cleanup was not idempotent');
    $seed(time() + 3600, 50);
    $require($cleanup->cleanup(), 'Exhausted temporary material was not removed');
    $seed(time() + 3600, 0);
    $save->execute(['tempmaster_passtime', '0']);
    $require($cleanup->cleanup(), 'Temporary material with invalid metadata was not removed');

    // Hold the generation lock while a second process begins cleanup, then commit a replacement.
    $seed(time() - 1, 0);
    $pdo->beginTransaction();
    $lock = $pdo->prepare('SELECT value FROM Config WHERE parameter = ? FOR UPDATE');
    $lock->execute(['tempmaster_pass']);
    $lock->fetchColumn();
    if (is_file($readyFile)) { unlink($readyFile); }
    $process = proc_open([PHP_BINARY, __FILE__, '--race-child'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $require(is_resource($process), 'Unable to start cleanup concurrency check');
    fclose($pipes[0]);
    for ($i = 0; $i < 100 && !is_file($readyFile); $i++) { usleep(50000); }
    $require(is_file($readyFile), 'Cleanup concurrency check did not start');
    usleep(200000);
    $require(proc_get_status($process)['running'], 'Cleanup did not wait for the generation lock');
    $seed(time() + 3600, 0);
    $pdo->commit();
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);
    $process = null;
    $require($exitCode === 0 && $stdout === '' && $stderr === '', 'Cleanup did not preserve the concurrent replacement');
    $require($value('tempmaster_pass') === 'synthetic-ciphertext', 'Concurrent replacement was removed');
    echo "Temporary-key cleanup fixture passed\n";
} finally {
    if ($pdo->inTransaction()) { $pdo->rollBack(); }
    if (is_resource($process)) {
        proc_terminate($process);
        proc_close($process);
    }
    if (is_file($readyFile)) { unlink($readyFile); }
    $delete = $pdo->prepare('DELETE FROM Config WHERE parameter = ?');
    foreach ($params as $param) { $delete->execute([$param]); }
}
