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

namespace SP\Infrastructure\Totp;

use PDO;
use PDOException;
use PDOStatement;
use SP\Domain\Crypt\Ports\HashService;
use SP\Domain\Crypt\Ports\MasterPasswordRequestLock;
use SP\Domain\Database\Ports\DbStorageHandler;
use SP\Domain\Totp\Dtos\TotpEnrollment;
use SP\Domain\Totp\Dtos\TotpMutationProof;
use SP\Domain\Totp\Dtos\TotpMutationPurpose;
use SP\Domain\Totp\Dtos\TotpRecoveryVersion;
use SP\Domain\Totp\Exceptions\TotpEnrollmentStorageException;
use SP\Domain\Totp\Models\OfflineTotpResetCase;
use SP\Domain\Totp\Models\TotpResetUser;
use SP\Domain\Totp\Ports\OfflineTotpAdministratorReset;
use SP\Domain\Totp\Ports\RestoredRecoveryCodeRepository;
use SP\Domain\Totp\Ports\TotpAdministratorReset;
use SP\Domain\Totp\Ports\TotpRecoveryRepository;
use SP\Domain\Totp\Ports\WebTotpRecoveryRepository;
use SP\Domain\Totp\Services\TotpRecoveryCode;

final readonly class TotpRecoveryStorage implements
    TotpRecoveryRepository,
    RestoredRecoveryCodeRepository,
    WebTotpRecoveryRepository,
    TotpAdministratorReset,
    OfflineTotpAdministratorReset
{
    private const ATTEMPTS_PER_WINDOW = 5;
    private const ATTEMPT_WINDOW_SECONDS = 60;

    public function __construct(
        private DbStorageHandler $storage,
        private MasterPasswordRequestLock $requestLock,
        private HashService $hash,
        private TotpEnrollmentStorage $enrollments
    ) {
    }

    public function resetByAdministrator(int $actorId, int $targetId, string $verifiedLogin, string $ipAddress): bool
    {
        return $this->transaction(function (PDO $connection) use ($actorId, $targetId, $verifiedLogin, $ipAddress): bool {
            $first = $this->lockResetUser($connection, min($actorId, $targetId));
            $second = $this->lockResetUser($connection, max($actorId, $targetId));
            [$actor, $target] = $actorId < $targetId ? [$first, $second] : [$second, $first];
            if ($actor === null || $target === null || !$actor->mayReset($target, $verifiedLogin)
                || !$this->lockEnrollmentRow($connection, $targetId)
            ) {
                return false;
            }

            $this->writeReset($connection, $targetId, $actorId, mb_substr($actor->login, 0, 25), $ipAddress, [
                'authorization' => 'web_administrator',
                'reason' => 'verified_user_recovery',
            ]);

            return true;
        }, webState: true, audit: true);
    }

    public function inspectOfflineReset(int $targetId): ?OfflineTotpResetCase
    {
        return $this->transaction(function (PDO $connection) use ($targetId): ?OfflineTotpResetCase {
            $source = $this->lockOfflineResetSource($connection, $targetId, $this->lockOfflineResetUser($connection, $targetId));

            return $source === null ? null : new OfflineTotpResetCase($targetId, $source['login'], $source, $this->hash);
        }, webState: true);
    }

    public function resetLastAdministrator(OfflineTotpResetCase $case, ?int $uid, ?string $userNamespace): bool
    {
        return $this->transaction(function (PDO $connection) use ($case, $uid, $userNamespace): bool {
            $user = $this->lockOfflineResetUser($connection, $case->userId);
            if ($this->hasOfflineResetReceipt($connection, $case->userId, $case->operationId)) {
                return true;
            }
            $source = $this->lockOfflineResetSource($connection, $case->userId, $user);
            if ($source === null || !$case->matches($source)) {
                return false;
            }

            $this->writeReset($connection, $case->userId, null, null, '', [
                'operationId' => $case->operationId,
                'caseRevision' => $case->revision,
                'authorization' => 'master_password',
                'reason' => 'offline_last_administrator_recovery',
                'executionUid' => $uid,
                'userNamespace' => $userNamespace,
                'platform' => PHP_OS_FAMILY,
                'individual' => 'unknown',
            ]);

            return true;
        }, webState: true, audit: true);
    }

    public function offlineResetWasCommitted(int $targetId, string $operationId): bool
    {
        return $this->transaction(function (PDO $connection) use ($targetId, $operationId): bool {
            // Wait for an earlier reset of this User to settle before reading its receipt.
            $this->execute($connection, 'SELECT id FROM `User` WHERE id = ? FOR UPDATE', [$targetId])->closeCursor();

            return $this->hasOfflineResetReceipt($connection, $targetId, $operationId);
        }, audit: true);
    }

    private function hasOfflineResetReceipt(PDO $connection, int $targetId, string $operationId): bool
    {
        $rows = $this->execute(
            $connection,
            "SELECT description FROM EventLog WHERE action = 'totp.reset' AND userId IS NULL AND login IS NULL
             AND description LIKE ? LIMIT 2",
            ['%"operationId":"' . $operationId . '"%']
        )->fetchAll(PDO::FETCH_COLUMN);
        if (count($rows) !== 1) {
            return false;
        }
        $receipt = json_decode($rows[0], true);

        return is_array($receipt) && ($receipt['operationId'] ?? null) === $operationId
            && ($receipt['targetUserId'] ?? null) === $targetId
            && is_string($receipt['caseRevision'] ?? null) && preg_match('/\A[a-f0-9]{32}\z/', $receipt['caseRevision']) === 1
            && ($receipt['authorization'] ?? null) === 'master_password'
            && ($receipt['reason'] ?? null) === 'offline_last_administrator_recovery'
            && ($receipt['result'] ?? null) === 'reset_pending';
    }

    /** @return array{login: string, isDisabled: int|string|null, isAdminApp: int|string|null, ...<string, mixed>}|false */
    private function lockOfflineResetUser(PDO $connection, int $targetId): array|false
    {
        return $this->execute(
            $connection,
            'SELECT login, name, ssoLogin, isLdap, isDisabled, isAdminApp, lastUpdate, userProfileId, userGroupId,
                    pass, hashSalt, mPass, mKey, lastUpdateMPass
             FROM `User` WHERE id = ? FOR UPDATE',
            [$targetId]
        )->fetch(PDO::FETCH_ASSOC);
    }

    /**
     * @param array{login: string, isDisabled: int|string|null, isAdminApp: int|string|null, ...<string, mixed>}|false $user
     * @return array{login: string, ...<string, mixed>}|null
     */
    private function lockOfflineResetSource(PDO $connection, int $targetId, #[\SensitiveParameter] array|false $user): ?array
    {
        if ($user === false) {
            return null;
        }
        $target = $this->resetUserFromRow($targetId, $user);
        if (!$target->isEnabledAdministrator()) {
            return null;
        }
        $enrollment = $this->execute(
            $connection,
            'SELECT payload, protectedKey FROM TotpEnrollment WHERE userId = ? FOR UPDATE',
            [$targetId]
        )->fetch(PDO::FETCH_ASSOC);
        // Use current reads here. A receipt lookup can already have opened a snapshot.
        if ($enrollment === false) {
            return null;
        }
        $codesRevoked = $this->execute($connection, 'SELECT userId FROM TotpRecoverySet LIMIT 1 FOR UPDATE', [])->fetchColumn() === false
            && $this->execute($connection, 'SELECT userId FROM TotpRecoveryVerifier LIMIT 1 FOR UPDATE', [])->fetchColumn() === false;
        $active = $codesRevoked && $this->enrollments->decode($targetId, $enrollment['payload'], $enrollment['protectedKey'])->active;
        $webState = $this->execute(
            $connection,
            'SELECT resetMarker, attemptWindow, attempts, lastTotpStep FROM TotpWebState WHERE userId = ? FOR UPDATE',
            [$targetId]
        )->fetch(PDO::FETCH_ASSOC);

        return $target->mayResetOffline($active, $codesRevoked, isset($webState['resetMarker']))
            ? $user + $enrollment + ['webState' => $webState]
            : null;
    }

    private function lockResetUser(PDO $connection, int $userId): ?TotpResetUser
    {
        $row = $this->execute(
            $connection,
            'SELECT login, isDisabled, isAdminApp FROM `User` WHERE id = ? FOR UPDATE',
            [$userId]
        )->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $this->resetUserFromRow($userId, $row);
    }

    /** @param array{login: string, isDisabled: int|string|null, isAdminApp: int|string|null} $user */
    private function resetUserFromRow(int $userId, #[\SensitiveParameter] array $user): TotpResetUser
    {
        return new TotpResetUser($userId, $user['login'], (int)$user['isAdminApp'] === 1, (int)$user['isDisabled'] !== 0);
    }

    /** @param array<string, int|string|null> $attribution */
    private function writeReset(
        PDO $connection,
        int $targetId,
        ?int $actorId,
        ?string $actorLogin,
        string $ipAddress,
        array $attribution
    ): void {
        $this->lockAndReadVersion($connection, $targetId);
        $this->execute($connection, 'DELETE FROM TotpRecoveryVerifier WHERE userId = ?', [$targetId]);
        $this->execute($connection, 'DELETE FROM TotpRecoverySet WHERE userId = ?', [$targetId]);
        if ($this->execute($connection, 'DELETE FROM TotpEnrollment WHERE userId = ?', [$targetId])->rowCount() !== 1) {
            throw $this->writeFailed();
        }

        $marker = random_bytes(16);
        $this->execute(
            $connection,
            'INSERT INTO TotpWebSessionGeneration (userId, generation) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE generation = VALUES(generation)',
            [$targetId, bin2hex($marker)]
        );
        $this->execute(
            $connection,
            'INSERT INTO TotpWebState (userId, resetMarker) VALUES (?, ?) ON DUPLICATE KEY UPDATE resetMarker = VALUES(resetMarker)',
            [$targetId, $marker]
        );
        $details = json_encode([
            'operationId' => $attribution['operationId'] ?? bin2hex(random_bytes(16)),
            'targetUserId' => $targetId,
            'result' => 'reset_pending',
        ] + $attribution, JSON_THROW_ON_ERROR);
        if ($this->execute(
            $connection,
            "INSERT INTO EventLog (date, login, userId, ipAddress, action, description, level)
             VALUES (?, ?, ?, ?, 'totp.reset', ?, 'INFO')",
            [time(), $actorLogin, $actorId, $ipAddress, $details]
        )->rowCount() !== 1) {
            throw $this->writeFailed();
        }
    }

    public function revokeRestoredCodes(): void
    {
        $this->transaction(function (PDO $connection): void {
            $this->execute($connection, 'DELETE FROM TotpRecoveryVerifier', []);
            $this->execute($connection, 'DELETE FROM TotpRecoverySet', []);
            if (!$this->recoveryTablesAreEmpty($connection)) {
                throw $this->writeFailed();
            }
        });
    }

    public function restoredCodesAreRevoked(): bool
    {
        return $this->transaction($this->recoveryTablesAreEmpty(...));
    }

    private function recoveryTablesAreEmpty(PDO $connection): bool
    {
        $empty = $this->execute(
            $connection,
            'SELECT NOT EXISTS (SELECT 1 FROM TotpRecoveryVerifier) AND NOT EXISTS (SELECT 1 FROM TotpRecoverySet)',
            []
        )->fetchColumn();
        if ($empty === false) {
            throw $this->writeFailed();
        }

        return (int)$empty === 1;
    }

    public function currentVersion(int $userId): ?TotpRecoveryVersion
    {
        return $this->transaction(function (PDO $connection) use ($userId): ?TotpRecoveryVersion {
            if (!$this->lockEnrollment($connection, $userId)) {
                return null;
            }

            $current = $this->lockAndReadVersion($connection, $userId);
            if ($current !== null) {
                return $current;
            }

            // Existing enrollments acquire a version without rewriting their encrypted seed.
            $initial = TotpRecoveryVersion::initial($userId);
            $this->execute(
                $connection,
                'INSERT INTO TotpRecoverySet (userId, enrollmentGeneration, setGeneration) VALUES (?, ?, ?)',
                [$userId, $initial->enrollmentGeneration, $initial->setGeneration]
            );

            return $initial;
        });
    }

    public function sessionGeneration(int $userId): ?string
    {
        $generation = $this->execute(
            $this->storage->getConnection(),
            'SELECT generation FROM TotpWebSessionGeneration WHERE userId = ?',
            [$userId]
        )->fetchColumn();

        return $generation === false ? null : $generation;
    }

    public function resetMarker(int $userId): ?string
    {
        $marker = $this->execute(
            $this->storage->getConnection(),
            'SELECT resetMarker FROM TotpWebState WHERE userId = ?',
            [$userId]
        )->fetchColumn();

        return is_string($marker) ? $marker : null;
    }

    public function hasEnrollment(int $userId): bool
    {
        return $this->execute(
            $this->storage->getConnection(),
            'SELECT userId FROM TotpEnrollment WHERE userId = ?',
            [$userId]
        )->fetchColumn() !== false;
    }

    public function reserveAttempt(int $userId): bool
    {
        return $this->transaction(function (PDO $connection) use ($userId): bool {
            if (!$this->lockEnabledUser($connection, $userId)) {
                return false;
            }
            $this->execute(
                $connection,
                'INSERT INTO TotpWebState (userId) VALUES (?) ON DUPLICATE KEY UPDATE userId = VALUES(userId)',
                [$userId]
            );
            $state = $this->execute(
                $connection,
                'SELECT attemptWindow, attempts, UNIX_TIMESTAMP() AS currentTime
                 FROM TotpWebState WHERE userId = ? FOR UPDATE',
                [$userId]
            )->fetch(PDO::FETCH_ASSOC);
            if ($state === false) {
                throw $this->writeFailed();
            }
            $window = (int)$state['attemptWindow'];
            $attempts = (int)$state['attempts'];
            $now = (int)$state['currentTime'];
            if ($now >= $window + self::ATTEMPT_WINDOW_SECONDS) {
                $window = $now;
                $attempts = 0;
            }
            if ($attempts >= self::ATTEMPTS_PER_WINDOW) {
                return false;
            }
            if ($this->execute(
                $connection,
                'UPDATE TotpWebState SET attemptWindow = ?, attempts = ? WHERE userId = ?',
                [$window, $attempts + 1, $userId]
            )->rowCount() !== 1) {
                throw $this->writeFailed();
            }

            return true;
        }, webState: true);
    }

    public function consumeTotpStep(TotpRecoveryVersion $version, int $step): bool
    {
        return $this->transaction(function (PDO $connection) use ($version, $step): bool {
            if (!$this->matches($connection, $version)) {
                return false;
            }
            $userId = $version->userId;
            $state = $this->execute(
                $connection,
                'SELECT lastTotpStep, resetMarker FROM TotpWebState WHERE userId = ? FOR UPDATE',
                [$userId]
            )->fetch(PDO::FETCH_ASSOC);
            if ($state === false || $state['resetMarker'] !== null
                || !$this->isCurrentStep($step, time())
                || ($state['lastTotpStep'] !== null && $step <= (int)$state['lastTotpStep'])
            ) {
                return false;
            }

            return $this->execute(
                $connection,
                'UPDATE TotpWebState SET lastTotpStep = ? WHERE userId = ?',
                [$step, $userId]
            )->rowCount() === 1;
        }, webState: true);
    }

    public function confirmReset(
        #[\SensitiveParameter] TotpEnrollment $enrollment,
        string $marker,
        int $primaryVerifiedAt,
        int $seedCreatedAt,
        int $confirmedStep,
    ): ?array {
        if (!$enrollment->active || strlen($marker) !== 16) {
            return null;
        }
        $userId = $enrollment->userId;
        [$payload, $key] = $this->enrollments->encode($enrollment);
        $version = TotpRecoveryVersion::initial($userId);
        [$codes, $verifiers] = $this->prepareCodes($version);

        return $this->transaction(function (PDO $connection) use (
            $userId,
            $marker,
            $primaryVerifiedAt,
            $seedCreatedAt,
            $confirmedStep,
            $payload,
            $key,
            $version,
            $codes,
            $verifiers
        ): ?array {
            if (!$this->lockEnabledUser($connection, $userId) || $this->lockEnrollmentRow($connection, $userId)) {
                return null;
            }
            $current = $this->execute(
                $connection,
                'SELECT resetMarker FROM TotpWebState WHERE userId = ? FOR UPDATE',
                [$userId]
            )->fetchColumn();
            $now = time();
            if (!is_string($current) || !hash_equals($current, $marker)
                || min($primaryVerifiedAt, $seedCreatedAt) <= $now - 300
                || max($primaryVerifiedAt, $seedCreatedAt) > $now
                || !$this->isCurrentStep($confirmedStep, $now)
            ) {
                return null;
            }
            $this->execute(
                $connection,
                'INSERT INTO TotpEnrollment (userId, payload, protectedKey) VALUES (?, ?, ?)',
                [$userId, $payload, $key]
            );
            $this->execute(
                $connection,
                'INSERT INTO TotpRecoverySet (userId, enrollmentGeneration, setGeneration) VALUES (?, ?, ?)',
                [$userId, $version->enrollmentGeneration, $version->setGeneration]
            );
            $this->insertVerifiers($connection, $userId, $verifiers);
            if ($this->execute(
                $connection,
                'UPDATE TotpWebState SET resetMarker = NULL,
                 lastTotpStep = GREATEST(COALESCE(lastTotpStep, 0), ?) WHERE userId = ?',
                [$confirmedStep, $userId]
            )->rowCount() !== 1) {
                throw $this->writeFailed();
            }

            return array_values($codes);
        }, webState: true);
    }

    public function consume(TotpRecoveryVersion $expected, #[\SensitiveParameter] string $code): bool
    {
        $slot = TotpRecoveryCode::slot($code);
        if ($slot === null) {
            return false;
        }

        $connection = $this->storage->getConnection();
        $this->assertCanStart($connection);
        try {
            $verifier = $this->execute(
                $connection,
                'SELECT v.verifier FROM TotpRecoveryVerifier v INNER JOIN TotpRecoverySet s USING (userId)
                 WHERE v.userId = ? AND v.slot = ? AND s.enrollmentGeneration = ? AND s.setGeneration = ?',
                [$expected->userId, $slot, $expected->enrollmentGeneration, $expected->setGeneration]
            )->fetchColumn();
        } catch (PDOException) {
            throw $this->writeFailed();
        }
        if (!is_string($verifier) || !$this->hash->checkHashKey(TotpRecoveryCode::hashInput($expected, $code), $verifier)) {
            return false;
        }

        return $this->transaction(function (PDO $connection) use ($expected, $slot, $verifier): bool {
            if (!$this->matches($connection, $expected)) {
                return false;
            }

            $deleted = $this->execute(
                $connection,
                'DELETE FROM TotpRecoveryVerifier WHERE userId = ? AND slot = ? AND verifier = ?',
                [$expected->userId, $slot, $verifier]
            )->rowCount();
            if ($deleted > 1) {
                throw $this->writeFailed();
            }

            return $deleted === 1;
        }, $connection);
    }

    public function regenerate(int $userId, string $sessionBinding, TotpMutationProof $proof): ?array
    {
        $connection = $this->storage->getConnection();
        $this->assertCanStart($connection);
        $next = $proof->version->nextSet();
        [$codes, $verifiers] = $this->prepareCodes($next);

        return $this->transaction(function (PDO $connection) use ($userId, $sessionBinding, $proof, $next, $codes, $verifiers): ?array {
            if (!$this->allowsMutation($connection, $userId, $sessionBinding, $proof, TotpMutationPurpose::Regenerate)) {
                return null;
            }
            $this->execute($connection, 'DELETE FROM TotpRecoveryVerifier WHERE userId = ?', [$userId]);
            $this->insertVerifiers($connection, $userId, $verifiers);
            if ($this->execute(
                $connection,
                'UPDATE TotpRecoverySet SET setGeneration = ? WHERE userId = ?',
                [$next->setGeneration, $userId]
            )->rowCount() !== 1) {
                throw $this->writeFailed();
            }

            return array_values($codes);
        }, $connection);
    }

    public function replace(
        int $userId,
        string $sessionBinding,
        TotpMutationProof $proof,
        #[\SensitiveParameter] TotpEnrollment $replacement
    ): bool {
        return $this->replaceEnrollment($userId, $sessionBinding, $proof, $replacement, null) !== null;
    }

    public function replaceAndIssue(
        int $userId,
        string $sessionBinding,
        TotpMutationProof $proof,
        #[\SensitiveParameter] TotpEnrollment $replacement,
        int $confirmedStep,
    ): ?array {
        return $this->replaceEnrollment($userId, $sessionBinding, $proof, $replacement, $confirmedStep);
    }

    /** @return list<string>|null */
    private function replaceEnrollment(
        int $userId,
        string $sessionBinding,
        TotpMutationProof $proof,
        #[\SensitiveParameter] TotpEnrollment $replacement,
        ?int $confirmedStep
    ): ?array {
        if ($replacement->userId !== $userId || !$replacement->active) {
            return null;
        }

        $connection = $this->storage->getConnection();
        $this->assertCanStart($connection);
        [$payload, $key] = $this->enrollments->encode($replacement);
        $next = TotpRecoveryVersion::initial($userId);
        [$codes, $verifiers] = $confirmedStep !== null ? $this->prepareCodes($next) : [[], []];

        return $this->transaction(function (PDO $connection) use (
            $userId,
            $sessionBinding,
            $proof,
            $next,
            $payload,
            $key,
            $codes,
            $verifiers,
            $confirmedStep
        ): ?array {
            if (!$this->allowsMutation($connection, $userId, $sessionBinding, $proof, TotpMutationPurpose::Replace)) {
                return null;
            }
            if ($confirmedStep !== null) {
                $state = $this->execute(
                    $connection,
                    'SELECT resetMarker FROM TotpWebState WHERE userId = ? FOR UPDATE',
                    [$userId]
                )->fetchColumn();
                $now = time();
                if ($state !== null || !$this->isCurrentStep($confirmedStep, $now)
                    || !$proof->permits($userId, $sessionBinding, TotpMutationPurpose::Replace, $now)
                ) {
                    return null;
                }
                $this->execute(
                    $connection,
                    'UPDATE TotpWebState SET lastTotpStep = GREATEST(COALESCE(lastTotpStep, 0), ?) WHERE userId = ?',
                    [$confirmedStep, $userId]
                );
            }
            if ($this->execute(
                $connection,
                'UPDATE TotpEnrollment SET payload = ?, protectedKey = ? WHERE userId = ?',
                [$payload, $key, $userId]
            )->rowCount() !== 1) {
                throw $this->writeFailed();
            }
            $this->execute($connection, 'DELETE FROM TotpRecoveryVerifier WHERE userId = ?', [$userId]);
            if ($this->execute(
                $connection,
                'UPDATE TotpRecoverySet SET enrollmentGeneration = ?, setGeneration = ? WHERE userId = ?',
                [$next->enrollmentGeneration, $next->setGeneration, $userId]
            )->rowCount() !== 1) {
                throw $this->writeFailed();
            }

            $this->insertVerifiers($connection, $userId, $verifiers);

            return array_values($codes);
        }, $connection, webState: $confirmedStep !== null);
    }

    private function isCurrentStep(int $step, int $now): bool
    {
        $currentStep = intdiv($now, 30);

        return $step >= max(0, $currentStep - 1) && $step <= $currentStep + 1;
    }

    /** @return array{array<int,string>, array<int,string>} */
    private function prepareCodes(TotpRecoveryVersion $version): array
    {
        $codes = TotpRecoveryCode::generateSet();
        $verifiers = [];
        foreach ($codes as $slot => $code) {
            $verifiers[$slot] = $this->hash->hashKey(TotpRecoveryCode::hashInput($version, $code));
        }

        return [$codes, $verifiers];
    }

    /** @param array<int,string> $verifiers */
    private function insertVerifiers(PDO $connection, int $userId, #[\SensitiveParameter] array $verifiers): void
    {
        foreach ($verifiers as $slot => $verifier) {
            $this->execute(
                $connection,
                'INSERT INTO TotpRecoveryVerifier (userId, slot, verifier) VALUES (?, ?, ?)',
                [$userId, $slot, $verifier]
            );
        }
    }

    private function allowsMutation(
        PDO $connection,
        int $userId,
        string $sessionBinding,
        TotpMutationProof $proof,
        TotpMutationPurpose $purpose
    ): bool {
        if ($proof->version->userId !== $userId || !$this->matches($connection, $proof->version)) {
            return false;
        }
        $this->execute(
            $connection,
            'SELECT slot FROM TotpRecoveryVerifier WHERE userId = ? ORDER BY slot FOR UPDATE',
            [$userId]
        )->closeCursor();

        return $proof->permits($userId, $sessionBinding, $purpose, time());
    }

    private function matches(PDO $connection, TotpRecoveryVersion $expected): bool
    {
        if (!$this->lockEnrollment($connection, $expected->userId)) {
            return false;
        }
        $current = $this->lockAndReadVersion($connection, $expected->userId);

        return $current !== null
            && $current->enrollmentGeneration === $expected->enrollmentGeneration
            && $current->setGeneration === $expected->setGeneration;
    }

    private function lockEnrollment(PDO $connection, int $userId): bool
    {
        return $this->lockEnabledUser($connection, $userId) && $this->lockEnrollmentRow($connection, $userId);
    }

    private function lockEnabledUser(PDO $connection, int $userId): bool
    {
        $user = $this->execute($connection, 'SELECT isDisabled FROM `User` WHERE id = ? FOR UPDATE', [$userId]);
        $disabled = $user->fetchColumn();

        return $disabled !== false && (int)$disabled === 0;
    }

    private function lockEnrollmentRow(PDO $connection, int $userId): bool
    {
        return $this->execute(
            $connection,
            'SELECT userId FROM TotpEnrollment WHERE userId = ? FOR UPDATE',
            [$userId]
        )->fetchColumn() !== false;
    }

    private function lockAndReadVersion(PDO $connection, int $userId): ?TotpRecoveryVersion
    {
        $row = $this->execute(
            $connection,
            'SELECT enrollmentGeneration, setGeneration FROM TotpRecoverySet WHERE userId = ? FOR UPDATE',
            [$userId]
        )->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : new TotpRecoveryVersion($userId, $row['enrollmentGeneration'], $row['setGeneration']);
    }

    private function assertCanStart(PDO $connection): void
    {
        if ($connection->inTransaction() || !$this->requestLock->isActive()) {
            throw TotpEnrollmentStorageException::writeFailed('TOTP recovery requires a request lock and its own transaction');
        }
    }

    /**
     * @template T
     * @param callable(PDO): T $operation
     * @return T
     */
    private function transaction(callable $operation, ?PDO $connection = null, bool $webState = false, bool $audit = false): mixed
    {
        $connection ??= $this->storage->getConnection();
        $this->assertCanStart($connection);
        try {
            if (!$connection->beginTransaction()) {
                throw $this->writeFailed();
            }
            $this->requestLock->protectWrite($connection);
            $this->assertTransactionalTables($connection, $webState, $audit);
            $result = $operation($connection);
            if (!$connection->commit()) {
                throw $this->writeFailed();
            }

            return $result;
        } catch (PDOException) {
            throw $this->writeFailed();
        } finally {
            if ($connection->inTransaction()) {
                $connection->rollBack();
            }
        }
    }

    private function assertTransactionalTables(PDO $connection, bool $webState, bool $audit): void
    {
        // Open the tables first so DDL cannot change their engines before commit.
        $tables = ['User', 'TotpEnrollment', 'TotpRecoverySet', 'TotpRecoveryVerifier'];
        if ($webState) {
            $tables[] = 'TotpWebState';
        }
        if ($audit) {
            $tables[] = 'EventLog';
            if ($webState) {
                $tables[] = 'TotpWebSessionGeneration';
            }
        }
        foreach ($tables as $table) {
            $this->execute($connection, "SELECT 1 FROM `$table` LIMIT 0 FOR UPDATE", [])->closeCursor();
        }
        $placeholders = implode(', ', array_fill(0, count($tables), '?'));
        $engines = $this->execute(
            $connection,
            'SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()
             AND TABLE_NAME IN (' . $placeholders . ')',
            $tables
        )->fetchAll(PDO::FETCH_KEY_PAIR);
        foreach ($tables as $table) {
            if (strcasecmp((string)($engines[$table] ?? ''), 'InnoDB') !== 0) {
                throw TotpEnrollmentStorageException::writeFailed('TOTP recovery requires InnoDB storage');
            }
        }
    }

    /** @param list<int|string|null> $parameters */
    private function execute(PDO $connection, string $sql, #[\SensitiveParameter] array $parameters): PDOStatement
    {
        $statement = $connection->prepare($sql);
        if ($statement === false || !$statement->execute($parameters)) {
            throw $this->writeFailed();
        }

        return $statement;
    }

    private function writeFailed(): TotpEnrollmentStorageException
    {
        // SQL errors can contain verifier bytes.
        return TotpEnrollmentStorageException::writeFailed('Unable to update TOTP recovery storage');
    }
}
