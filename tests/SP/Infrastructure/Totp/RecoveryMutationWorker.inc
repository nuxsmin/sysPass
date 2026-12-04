<?php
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

declare(strict_types=1);

use SP\Core\Context\Stateless;
use SP\Core\Context\StatelessMasterKeyStore;
use SP\Core\Events\EventDispatcher;
use SP\Domain\Config\Adapters\ConfigData;
use SP\Domain\Core\Crypt\Crypt;
use SP\Domain\Crypt\Adapters\HashServiceAdapter;
use SP\Domain\Database\Dtos\DatabaseConnectionData;
use SP\Domain\Totp\Dtos\TotpEnrollment;
use SP\Domain\Totp\Dtos\TotpMutationProof;
use SP\Domain\Totp\Dtos\TotpMutationPurpose;
use SP\Domain\Totp\Dtos\TotpRecoveryVersion;
use SP\Domain\Totp\UseCases\Dtos\DisableTotpCommand;
use SP\Domain\Totp\UseCases\Dtos\UpdateTotpPolicyCommand;
use SP\Infrastructure\Crypt\MasterPasswordRequestLock;
use SP\Infrastructure\Database\MysqlHandler;
use SP\Infrastructure\Database\PDOWrapper;
use SP\Infrastructure\Database\PreparedSql;
use SP\Infrastructure\Totp\TotpEnrollmentStorage;
use SP\Infrastructure\Totp\TotpRecoveryStorage;

require dirname(__DIR__, 4) . '/vendor/autoload.php';

$database = trim((string) fgets(STDIN));
if (!preg_match('/\Asp_masterpass_[0-9a-f]{16}\z/', $database)
    || getenv('DB_NAME') !== 'syspass_masterpass_test'
    || !in_array(getenv('DB_SERVER'), ['127.0.0.1', 'sp-masterpass-verify-db'], true)) {
    throw new RuntimeException('Expected an isolated MariaDB test schema');
}

$config = (new ConfigData())
    ->setDbHost(getenv('DB_SERVER'))
    ->setDbName($database)
    ->setDbPort(3306)
    ->setDbUser('root')
    ->setDbPass(getenv('DB_PASS') ?: '');
$wrapper = new PDOWrapper();
$storage = new MysqlHandler(DatabaseConnectionData::getFromConfig($config), $wrapper);
$pdo = $storage->getConnection();
$pdo->exec('SET innodb_lock_wait_timeout = 20');
$lock = new MasterPasswordRequestLock($config, $wrapper);
$keys = new StatelessMasterKeyStore(new Stateless());
$keys->set('synthetic old master password');
$enrollments = new TotpEnrollmentStorage($storage, $keys, $lock, new Crypt());
$recovery = new TotpRecoveryStorage(
    $storage,
    $lock,
    new HashServiceAdapter(),
    $enrollments,
    new PreparedSql(new EventDispatcher())
);

$lock->acquire();
try {
    fwrite(STDOUT, $pdo->query('SELECT CONNECTION_ID()')->fetchColumn() . "\n");
    if (($argv[1] ?? '') === 'revoke') {
        fgets(STDIN);
        $recovery->revokeRestoredCodes();
        fwrite(STDOUT, "committed\n");

        return;
    }
    if (in_array($argv[1] ?? '', ['web-reset', 'offline-reset'], true)) {
        fgets(STDIN);
        if ($argv[1] === 'offline-reset') {
            $case = $recovery->inspectOfflineReset(2);
            $committed = $case !== null && $recovery->resetLastAdministrator($case, null, null);
        } else {
            $committed = $recovery->resetByAdministrator(1, 2, 'target', '127.0.0.1', null);
        }
        fwrite(STDOUT, $committed ? "committed\n" : "denied\n");

        return;
    }
    if (($argv[1] ?? '') === 'web-reset-request') {
        [$actorId, $targetId, $login, $actorGeneration] = json_decode(
            (string) fgets(STDIN), true, flags: JSON_THROW_ON_ERROR
        );
        $committed = $recovery->resetByAdministrator($actorId, $targetId, $login, '127.0.0.1', $actorGeneration);
        fwrite(STDOUT, $committed ? "committed\n" : "denied\n");

        return;
    }
    if (($argv[1] ?? '') === 'enable-policy') {
        fgets(STDIN);
        $result = $recovery->updatePolicy(new UpdateTotpPolicyCommand(
            2, true, '127.0.0.1', null, null, actorIsAdminApp: true,
        ));
        fwrite(STDOUT, $result->changed ? "committed\n" : "denied\n");

        return;
    }
    if (($argv[1] ?? '') === 'disable-for-policy-race') {
        [$enrollmentGeneration, $setGeneration, $credentialRevision] = json_decode(
            (string) fgets(STDIN), true, flags: JSON_THROW_ON_ERROR,
        );
        $now = time();
        $proof = new TotpMutationProof(
            new TotpRecoveryVersion(1, $enrollmentGeneration, $setGeneration),
            'session-a',
            TotpMutationPurpose::PasswordAndAuthenticator,
            $now,
            $now,
            $credentialRevision,
        );
        $committed = $recovery->disable(new DisableTotpCommand(1, 1, null, '127.0.0.1', null, 'session-a', $proof));
        fwrite(STDOUT, $committed ? "committed\n" : "denied\n");

        return;
    }
    [$enrollmentGeneration, $setGeneration, $primary, $factor, $confirmedStep] = json_decode(
        (string) fgets(STDIN),
        true,
        512,
        JSON_THROW_ON_ERROR
    );
    $version = new TotpRecoveryVersion(1, $enrollmentGeneration, $setGeneration);
    $proof = new TotpMutationProof($version, 'session-a', TotpMutationPurpose::Recovery, $primary, $factor);
    $replacement = new TotpEnrollment(1, true, 'competing replacement seed');

    $committed = $confirmedStep === null
        ? $recovery->replace(1, 'session-a', $proof, $replacement)
        : $recovery->replaceAndIssue(1, 'session-a', $proof, $replacement, $confirmedStep) !== null;
    fwrite(STDOUT, $committed ? "committed\n" : "denied\n");
} finally {
    $lock->release();
}
