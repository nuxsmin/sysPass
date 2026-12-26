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
use SP\Domain\Core\Exceptions\NoSuchItemException;
use SP\Domain\Core\Exceptions\SPException;
use SP\Domain\Crypt\Ports\HashService;
use SP\Domain\Crypt\Ports\MasterPasswordRequestLock;
use SP\Domain\Database\Ports\DbStorageHandler;
use SP\Domain\Totp\Dtos\TotpEnrollment;
use SP\Domain\Totp\Dtos\TotpMutationProof;
use SP\Domain\Totp\Dtos\TotpMutationPurpose;
use SP\Domain\Totp\Dtos\TotpPolicyState;
use SP\Domain\Totp\Dtos\TotpRecoveryVersion;
use SP\Domain\Totp\Dtos\WebSessionState;
use SP\Domain\Totp\Exceptions\TotpEnrollmentStorageException;
use SP\Domain\Totp\Exceptions\TotpDisableException;
use SP\Domain\Totp\Exceptions\TotpPolicyException;
use SP\Domain\Totp\Models\OfflineTotpResetCase;
use SP\Domain\Totp\Models\TotpResetUser;
use SP\Domain\Totp\Ports\OfflineTotpAdministratorReset;
use SP\Domain\Totp\Ports\RestoredRecoveryCodeRepository;
use SP\Domain\Totp\Ports\TotpAdministratorEnrollmentRequirement;
use SP\Domain\Totp\Ports\TotpAdministratorReset;
use SP\Domain\Totp\Ports\TotpAdministratorCodeRevocation;
use SP\Domain\Totp\Ports\TotpEnrollmentDisable;
use SP\Domain\Totp\Ports\TotpPolicyRepository;
use SP\Domain\Totp\Ports\TotpRecoveryRepository;
use SP\Domain\Totp\Ports\TotpSelfEnrollment;
use SP\Domain\Totp\Ports\TotpSignInState;
use SP\Domain\Totp\Ports\WebTotpRecoveryRepository;
use SP\Domain\Totp\Services\TotpRecoveryCode;
use SP\Domain\Totp\UseCases\Dtos\ActivateTotpCommand;
use SP\Domain\Totp\UseCases\Dtos\DisableTotpCommand;
use SP\Domain\Totp\UseCases\Dtos\EnrollTotpCommand;
use SP\Domain\Totp\UseCases\Dtos\UpdateTotpPolicyCommand;
use SP\Domain\Totp\UseCases\Dtos\UpdateTotpPolicyResult;
use SP\Domain\User\Models\ProfileData;
use SP\Domain\User\Models\UserProfile;
use SP\Infrastructure\Database\PreparedSql;

final readonly class TotpRecoveryStorage implements
    TotpRecoveryRepository,
    TotpSignInState,
    RestoredRecoveryCodeRepository,
    WebTotpRecoveryRepository,
    TotpAdministratorReset,
    TotpAdministratorCodeRevocation,
    TotpAdministratorEnrollmentRequirement,
    TotpEnrollmentDisable,
    TotpSelfEnrollment,
    TotpPolicyRepository,
    OfflineTotpAdministratorReset
{
    private const ATTEMPTS_PER_WINDOW = 5;
    private const ATTEMPT_WINDOW_SECONDS = 60;

    public function __construct(
        private DbStorageHandler $storage,
        private MasterPasswordRequestLock $requestLock,
        private HashService $hash,
        private TotpEnrollmentStorage $enrollments,
        private PreparedSql $preparedSql
    ) {
    }

    public function current(): TotpPolicyState
    {
        $row = $this->execute(
            $this->storage->getConnection(),
            'read_policy',
            'SELECT mandatory, sessionGeneration FROM TotpPolicy WHERE id = 1',
            []
        )->fetch(PDO::FETCH_ASSOC);

        return $this->hydratePolicyState($row);
    }

    public function isMandatory(): bool
    {
        return $this->current()->mandatory;
    }

    public function policySessionGeneration(): ?string
    {
        return $this->current()->sessionGeneration;
    }

    public function updatePolicy(UpdateTotpPolicyCommand $command): UpdateTotpPolicyResult
    {
        return $this->transaction('update_policy', function (PDO $connection) use ($command): UpdateTotpPolicyResult {
            $current = $this->lockPolicy($connection);
            $actor = $this->lockResetUser($connection, $command->actorId);
            if ($actor === null || !$actor->isEnabledAdministrator()) {
                throw TotpPolicyException::denied();
            }

            if ($this->lockActorSessionGeneration($connection, $command->actorId) !== $command->actorSessionGeneration
                || $current->sessionGeneration !== $command->policySessionGeneration
            ) {
                throw TotpPolicyException::denied();
            }

            $active = $this->lockActiveEnrollment($connection, $command->actorId);
            $reset = $this->execute(
                $connection,
                'lock_policy_actor_reset_state',
                'SELECT resetMarker FROM TotpWebState WHERE userId = ? FOR UPDATE',
                [$command->actorId],
            )->fetchColumn();
            if (!$active || ($reset !== false && $reset !== null)) {
                throw TotpPolicyException::actorNotEnrolled();
            }

            if ($current->mandatory === $command->mandatory) {
                return new UpdateTotpPolicyResult($current, false);
            }

            if ($command->mandatory && $command->maintenanceActive) {
                throw TotpPolicyException::maintenanceActive();
            }

            $nextGeneration = $command->mandatory
                ? bin2hex(random_bytes(16))
                : ($current->sessionGeneration ?? '');
            if ($this->execute(
                $connection,
                'update_totp_policy',
                'UPDATE TotpPolicy SET mandatory = ?, sessionGeneration = ? WHERE id = 1',
                [$command->mandatory ? 1 : 0, $nextGeneration]
            )->rowCount() !== 1) {
                throw $this->writeFailed();
            }

            $this->writeAdministratorAudit(
                $connection,
                $command->actorId,
                $command->actorId,
                mb_substr($actor->login, 0, 25),
                $command->ipAddress,
                [
                    'authorization' => 'web_administrator',
                    'mandatory' => $command->mandatory ? 1 : 0,
                ],
                'totp.policy',
                $command->mandatory ? 'mandatory_enabled' : 'mandatory_disabled',
            );

            return new UpdateTotpPolicyResult(
                new TotpPolicyState($command->mandatory, $nextGeneration === '' ? null : $nextGeneration),
                true,
            );
        }, webState: true, audit: true, policy: true);
    }

    public function enroll(EnrollTotpCommand $command, int $confirmedStep): ?array
    {
        $userId = $command->actorId;
        if ($userId <= 0 || strlen($command->seed) !== 20 || $command->credentialRevision === '') {
            return null;
        }
        $enrollment = new TotpEnrollment($userId, true, $command->seed);
        [$payload, $key] = $this->enrollments->encode($enrollment);
        $version = TotpRecoveryVersion::initial($userId);
        [$codes, $verifiers] = $this->prepareCodes($version);

        return $this->transaction('enroll', function (PDO $connection) use (
            $userId,
            $command,
            $confirmedStep,
            $payload,
            $key,
            $version,
            $codes,
            $verifiers,
        ): ?array {
            $login = $this->lockSelfServiceUser($connection, $userId, $command->credentialRevision);
            if ($login === null
                || $this->lockActorSessionGeneration($connection, $userId) !== $command->actorSessionGeneration
            ) {
                return null;
            }

            $existing = $this->execute(
                $connection,
                'lock_active_enrollment',
                'SELECT payload, protectedKey FROM TotpEnrollment WHERE userId = ? FOR UPDATE',
                [$userId],
            )->fetch(PDO::FETCH_ASSOC);
            if ($existing !== false) {
                return null;
            }

            $this->execute(
                $connection,
                'initialize_web_state',
                'INSERT INTO TotpWebState (userId) VALUES (?) ON DUPLICATE KEY UPDATE userId = VALUES(userId)',
                [$userId]
            );
            $reset = $this->execute(
                $connection,
                'lock_enroll_reset_state',
                'SELECT resetMarker FROM TotpWebState WHERE userId = ? FOR UPDATE',
                [$userId]
            )->fetchColumn();
            $now = time();
            if ($reset !== null
                || $command->seedCreatedAt <= $now - 300
                || $command->seedCreatedAt > $now
                || !$this->isCurrentStep($confirmedStep, $now)
            ) {
                return null;
            }

            $this->persistNewEnrollment($connection, $userId, $payload, $key, $version, $verifiers, $confirmedStep);
            $this->writeAdministratorAudit(
                $connection,
                $userId,
                $userId,
                mb_substr($login, 0, 25),
                $command->ipAddress,
                ['authorization' => 'web_self_service'],
                'totp.enroll',
                'authenticator_enrolled',
            );

            return array_values($codes);
        }, webState: true, audit: true);
    }

    public function activateInactive(ActivateTotpCommand $command, int $confirmedStep): ?array
    {
        $userId = $command->actorId;
        if ($userId <= 0 || $command->credentialRevision === '') {
            return null;
        }
        $version = TotpRecoveryVersion::initial($userId);
        [$codes, $verifiers] = $this->prepareCodes($version);

        return $this->transaction('activate_inactive', function (PDO $connection) use (
            $userId,
            $command,
            $confirmedStep,
            $version,
            $codes,
            $verifiers,
        ): ?array {
            $login = $this->lockSelfServiceUser($connection, $userId, $command->credentialRevision);
            if ($login === null
                || $this->lockActorSessionGeneration($connection, $userId) !== $command->actorSessionGeneration
            ) {
                return null;
            }

            $existing = $this->execute(
                $connection,
                'lock_active_enrollment',
                'SELECT payload, protectedKey FROM TotpEnrollment WHERE userId = ? FOR UPDATE',
                [$userId],
            )->fetch(PDO::FETCH_ASSOC);
            if ($existing === false) {
                return null;
            }
            $decoded = $this->enrollments->decode($userId, $existing['payload'], $existing['protectedKey']);
            if ($decoded->active) {
                return null;
            }

            $this->execute(
                $connection,
                'initialize_web_state',
                'INSERT INTO TotpWebState (userId) VALUES (?) ON DUPLICATE KEY UPDATE userId = VALUES(userId)',
                [$userId]
            );
            $state = $this->execute(
                $connection,
                'lock_activate_web_state',
                'SELECT resetMarker, lastTotpStep FROM TotpWebState WHERE userId = ? FOR UPDATE',
                [$userId]
            )->fetch(PDO::FETCH_ASSOC);
            $now = time();
            if ($state === false
                || $state['resetMarker'] !== null
                || !$this->isCurrentStep($confirmedStep, $now)
                || ($state['lastTotpStep'] !== null && $confirmedStep <= (int)$state['lastTotpStep'])
            ) {
                return null;
            }

            [$payload, $key] = $this->enrollments->encode(new TotpEnrollment($userId, true, $decoded->seed));
            $this->lockAndReadVersion($connection, $userId);
            $this->execute($connection, 'delete_user_verifiers', 'DELETE FROM TotpRecoveryVerifier WHERE userId = ?', [$userId]);
            $this->execute($connection, 'delete_user_recovery_set', 'DELETE FROM TotpRecoverySet WHERE userId = ?', [$userId]);
            if ($this->execute(
                $connection,
                'update_enrollment',
                'UPDATE TotpEnrollment SET payload = ?, protectedKey = ? WHERE userId = ?',
                [$payload, $key, $userId]
            )->rowCount() !== 1) {
                throw $this->writeFailed();
            }
            $this->execute(
                $connection,
                'insert_recovery_set',
                'INSERT INTO TotpRecoverySet (userId, enrollmentGeneration, setGeneration) VALUES (?, ?, ?)',
                [$userId, $version->enrollmentGeneration, $version->setGeneration]
            );
            $this->insertVerifiers($connection, $userId, $verifiers);
            if ($this->execute(
                $connection,
                'advance_totp_step',
                'UPDATE TotpWebState SET lastTotpStep = GREATEST(COALESCE(lastTotpStep, 0), ?) WHERE userId = ?',
                [$confirmedStep, $userId]
            )->rowCount() !== 1) {
                throw $this->writeFailed();
            }

            $this->writeAdministratorAudit(
                $connection,
                $userId,
                $userId,
                mb_substr($login, 0, 25),
                $command->ipAddress,
                ['authorization' => 'web_self_service'],
                'totp.enroll',
                'inactive_enrollment_activated',
            );

            return array_values($codes);
        }, webState: true, audit: true);
    }

    public function requireByAdministrator(
        int $actorId,
        int $targetId,
        string $verifiedLogin,
        string $ipAddress,
        ?string $actorSessionGeneration,
    ): bool {
        return $this->transaction('require_by_administrator', function (PDO $connection) use (
            $actorId,
            $targetId,
            $verifiedLogin,
            $ipAddress,
            $actorSessionGeneration,
        ): bool {
            if ($this->lockPolicy($connection)->mandatory) {
                return false;
            }

            $first = $this->lockResetUser($connection, min($actorId, $targetId));
            $second = $actorId === $targetId ? $first : $this->lockResetUser($connection, max($actorId, $targetId));
            [$actor, $target] = $actorId <= $targetId ? [$first, $second] : [$second, $first];
            if ($actor === null || $target === null || !$actor->mayRequireEnrollment($target, $verifiedLogin)) {
                return false;
            }

            if ($this->lockActorSessionGeneration($connection, $actorId) !== $actorSessionGeneration
                || $this->lockEnrollmentRow($connection, $targetId)
            ) {
                return false;
            }

            $reset = $this->execute(
                $connection,
                'lock_require_reset_state',
                'SELECT resetMarker FROM TotpWebState WHERE userId = ? FOR UPDATE',
                [$targetId],
            )->fetchColumn();
            if ($reset !== false && $reset !== null) {
                return false;
            }

            $marker = random_bytes(16);
            $this->advanceWebSessionGeneration($connection, $targetId, $marker);
            $this->execute(
                $connection,
                'write_reset_marker',
                'INSERT INTO TotpWebState (userId, resetMarker) VALUES (?, ?) ON DUPLICATE KEY UPDATE resetMarker = VALUES(resetMarker)',
                [$targetId, $marker]
            );
            $this->writeAdministratorAudit(
                $connection,
                $targetId,
                $actorId,
                mb_substr($actor->login, 0, 25),
                $ipAddress,
                ['authorization' => 'web_administrator'],
                'totp.require',
                'enrollment_required',
            );

            return true;
        }, webState: true, audit: true, policy: true);
    }

    public function disable(DisableTotpCommand $command): bool
    {
        return $this->transaction('disable', function (PDO $connection) use ($command): bool {
            if ($this->lockPolicy($connection)->mandatory) {
                return false;
            }

            $actorId = $command->actorId;
            $targetId = $command->targetId;
            $first = $this->lockResetUser($connection, min($actorId, $targetId));
            $second = $actorId === $targetId ? $first : $this->lockResetUser($connection, max($actorId, $targetId));
            [$actor, $target] = $actorId <= $targetId ? [$first, $second] : [$second, $first];
            if ($actor === null || $target === null || !$actor->mayDisable($target, $command->verifiedLogin)) {
                return false;
            }

            if ($this->lockActorSessionGeneration($connection, $actorId) !== $command->actorSessionGeneration
                || !$this->lockActiveEnrollment($connection, $targetId)
                || ($actorId !== $targetId && !$this->lockActiveEnrollment($connection, $actorId))
            ) {
                return false;
            }

            $reset = $this->execute(
                $connection,
                'lock_disable_reset_state',
                'SELECT resetMarker FROM TotpWebState WHERE userId = ? FOR UPDATE',
                [$targetId],
            )->fetchColumn();
            if ($reset !== false && $reset !== null) {
                return false;
            }

            $credential = $this->lockActorCredential($connection, $actorId);
            if ($credential === null) {
                return false;
            }
            $this->lockAndReadVersion($connection, $targetId);
            if (!$command->proof->matchesCredential($credential)
                || !$this->allowsMutation($connection, $actorId, $command->sessionBinding, $command->proof, TotpMutationPurpose::Disable)
            ) {
                throw TotpDisableException::actorProofInvalid();
            }

            $this->deleteEnrollmentAndCodes($connection, $targetId);
            $this->advanceWebSessionGeneration($connection, $targetId, random_bytes(16));
            $this->writeAdministratorAudit(
                $connection,
                $targetId,
                $actorId,
                mb_substr($actor->login, 0, 25),
                $command->ipAddress,
                ['authorization' => $actorId === $targetId ? 'web_self_service' : 'web_administrator'],
                'totp.disable',
                'authenticator_disabled',
            );

            return true;
        }, webState: true, audit: true, policy: true);
    }

    public function resetByAdministrator(
        int $actorId,
        int $targetId,
        string $verifiedLogin,
        string $ipAddress,
        ?string $actorSessionGeneration,
    ): bool {
        return $this->administratorRecovery($actorId, $targetId, $verifiedLogin, $ipAddress, $actorSessionGeneration, true);
    }

    public function revokeByAdministrator(
        int $actorId,
        int $targetId,
        string $verifiedLogin,
        string $ipAddress,
        ?string $actorSessionGeneration,
    ): bool {
        return $this->administratorRecovery($actorId, $targetId, $verifiedLogin, $ipAddress, $actorSessionGeneration, false);
    }

    private function administratorRecovery(
        int $actorId,
        int $targetId,
        string $verifiedLogin,
        string $ipAddress,
        ?string $actorSessionGeneration,
        bool $resetAuthenticator,
    ): bool {
        return $this->transaction('administrator_recovery', function (PDO $connection) use (
            $actorId,
            $targetId,
            $verifiedLogin,
            $ipAddress,
            $actorSessionGeneration,
            $resetAuthenticator
        ): bool {
            $first = $this->lockResetUser($connection, min($actorId, $targetId));
            $second = $this->lockResetUser($connection, max($actorId, $targetId));
            [$actor, $target] = $actorId < $targetId ? [$first, $second] : [$second, $first];
            if ($actor === null || $target === null || !$actor->mayReset($target, $verifiedLogin)) {
                return false;
            }
            // Every reset that can advance this generation also locks the actor's User row.
            $generation = $this->execute(
                $connection,
                'lock_actor_session_generation',
                'SELECT generation FROM TotpWebSessionGeneration WHERE userId = ? FOR UPDATE',
                [$actorId]
            )->fetchColumn();
            if (($generation === false ? null : $generation) !== $actorSessionGeneration
                || !$this->lockEnrollmentRow($connection, $targetId)) {
                return false;
            }

            $attribution = [
                'authorization' => 'web_administrator',
                'reason' => 'verified_user_recovery',
            ];
            $actorLogin = mb_substr($actor->login, 0, 25);
            if ($resetAuthenticator) {
                $this->writeReset($connection, $targetId, $actorId, $actorLogin, $ipAddress, $attribution);
            } else {
                if (!$this->lockActiveEnrollment($connection, $targetId)) {
                    return false;
                }
                $version = $this->lockAndReadVersion($connection, $targetId);
                $this->execute($connection, 'delete_user_verifiers', 'DELETE FROM TotpRecoveryVerifier WHERE userId = ?', [$targetId]);
                if ($version !== null) {
                    $this->execute(
                        $connection,
                        'revoke_set_generation',
                        'UPDATE TotpRecoverySet SET setGeneration = ? WHERE userId = ?',
                        [$version->nextSet()->setGeneration, $targetId]
                    );
                }
                $this->writeAdministratorAudit(
                    $connection,
                    $targetId,
                    $actorId,
                    $actorLogin,
                    $ipAddress,
                    $attribution,
                    'totp.revoke_codes',
                    'codes_revoked'
                );
            }

            return true;
        }, webState: true, audit: true);
    }

    public function inspectOfflineReset(int $targetId): ?OfflineTotpResetCase
    {
        return $this->transaction('inspect_offline_reset', function (PDO $connection) use ($targetId): ?OfflineTotpResetCase {
            $source = $this->lockOfflineResetSource($connection, $targetId, $this->lockOfflineResetUser($connection, $targetId));

            return $source === null ? null : new OfflineTotpResetCase($targetId, $source['login'], $source, $this->hash);
        }, webState: true);
    }

    public function resetLastAdministrator(OfflineTotpResetCase $case, ?int $uid, ?string $userNamespace): bool
    {
        return $this->transaction('reset_last_administrator', function (PDO $connection) use ($case, $uid, $userNamespace): bool {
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
        return $this->transaction('check_offline_reset_committed', function (PDO $connection) use ($targetId, $operationId): bool {
            // Wait for an earlier reset of this User to settle before reading its receipt.
            $this->execute($connection, 'lock_receipt_user', 'SELECT id FROM `User` WHERE id = ? FOR UPDATE', [$targetId])->closeCursor();

            return $this->hasOfflineResetReceipt($connection, $targetId, $operationId);
        }, audit: true);
    }

    private function hasOfflineResetReceipt(PDO $connection, int $targetId, string $operationId): bool
    {
        $rows = $this->execute(
            $connection,
            'read_reset_receipt',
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
            'lock_offline_reset_user',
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
            'lock_offline_enrollment',
            'SELECT payload, protectedKey FROM TotpEnrollment WHERE userId = ? FOR UPDATE',
            [$targetId]
        )->fetch(PDO::FETCH_ASSOC);
        // Use current reads here. A receipt lookup can already have opened a snapshot.
        if ($enrollment === false) {
            return null;
        }
        // A failed restricted challenge may recreate set metadata without issuing codes.
        $version = $this->lockAndReadVersion($connection, $targetId);
        $codesRevoked = $this->execute(
            $connection,
            'check_verifiers_revoked',
            'SELECT userId FROM TotpRecoveryVerifier LIMIT 1 FOR UPDATE',
            []
        )->fetchColumn() === false;
        $active = $codesRevoked && $this->enrollments->decode($targetId, $enrollment['payload'], $enrollment['protectedKey'])->active;
        $webState = $this->execute(
            $connection,
            'lock_offline_web_state',
            'SELECT resetMarker, attemptWindow, attempts, lastTotpStep FROM TotpWebState WHERE userId = ? FOR UPDATE',
            [$targetId]
        )->fetch(PDO::FETCH_ASSOC);

        return $target->mayResetOffline($active, $codesRevoked, isset($webState['resetMarker']))
            ? $user + $enrollment + ['webState' => $webState, 'recoveryVersion' => $version]
            : null;
    }

    private function lockResetUser(PDO $connection, int $userId): ?TotpResetUser
    {
        $row = $this->execute(
            $connection,
            'lock_reset_user',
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
        $this->deleteEnrollmentAndCodes($connection, $targetId);
        $marker = random_bytes(16);
        $this->advanceWebSessionGeneration($connection, $targetId, $marker);
        $this->execute(
            $connection,
            'write_reset_marker',
            'INSERT INTO TotpWebState (userId, resetMarker) VALUES (?, ?) ON DUPLICATE KEY UPDATE resetMarker = VALUES(resetMarker)',
            [$targetId, $marker]
        );
        $this->writeAdministratorAudit(
            $connection,
            $targetId,
            $actorId,
            $actorLogin,
            $ipAddress,
            $attribution,
            'totp.reset',
            'reset_pending'
        );
    }

    private function deleteEnrollmentAndCodes(PDO $connection, int $targetId): void
    {
        $this->execute($connection, 'delete_user_verifiers', 'DELETE FROM TotpRecoveryVerifier WHERE userId = ?', [$targetId]);
        $this->execute($connection, 'delete_user_recovery_set', 'DELETE FROM TotpRecoverySet WHERE userId = ?', [$targetId]);
        if ($this->execute($connection, 'delete_enrollment', 'DELETE FROM TotpEnrollment WHERE userId = ?', [$targetId])->rowCount() !== 1) {
            throw $this->writeFailed();
        }
    }

    private function advanceWebSessionGeneration(PDO $connection, int $targetId, string $generation): void
    {
        $this->execute(
            $connection,
            'update_session_generation',
            'INSERT INTO TotpWebSessionGeneration (userId, generation) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE generation = VALUES(generation)',
            [$targetId, bin2hex($generation)]
        );
    }

    /** @param array<string, int|string|null> $attribution */
    private function writeAdministratorAudit(
        PDO $connection,
        int $targetId,
        ?int $actorId,
        ?string $actorLogin,
        string $ipAddress,
        array $attribution,
        string $action,
        string $result,
    ): void {
        $details = json_encode([
            'operationId' => $attribution['operationId'] ?? bin2hex(random_bytes(16)),
            'targetUserId' => $targetId,
            'result' => $result,
        ] + $attribution, JSON_THROW_ON_ERROR);
        if ($this->execute(
            $connection,
            'write_reset_audit',
            "INSERT INTO EventLog (date, login, userId, ipAddress, action, description, level)
             VALUES (?, ?, ?, ?, ?, ?, 'INFO')",
            [time(), $actorLogin, $actorId, $ipAddress, $action, $details]
        )->rowCount() !== 1) {
            throw $this->writeFailed();
        }
    }

    public function revokeRestoredCodes(): void
    {
        $this->transaction('revoke_restored_codes', function (PDO $connection): void {
            $this->execute($connection, 'delete_all_verifiers', 'DELETE FROM TotpRecoveryVerifier', []);
            $this->execute($connection, 'delete_all_recovery_sets', 'DELETE FROM TotpRecoverySet', []);
            if (!$this->recoveryTablesAreEmpty($connection)) {
                throw $this->writeFailed();
            }
        });
    }

    public function restoredCodesAreRevoked(): bool
    {
        return $this->transaction('check_restored_codes_revoked', $this->recoveryTablesAreEmpty(...));
    }

    private function recoveryTablesAreEmpty(PDO $connection): bool
    {
        $empty = $this->execute(
            $connection,
            'check_recovery_tables_empty',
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
        return $this->transaction('current_version', function (PDO $connection) use ($userId): ?TotpRecoveryVersion {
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
                'insert_recovery_set',
                'INSERT INTO TotpRecoverySet (userId, enrollmentGeneration, setGeneration) VALUES (?, ?, ?)',
                [$userId, $initial->enrollmentGeneration, $initial->setGeneration]
            );

            return $initial;
        });
    }

    public function sessionGeneration(int $userId, bool $requireEnabledUser = false): ?string
    {
        if ($requireEnabledUser) {
            return $this->enabledSessionState($userId)->generation;
        }

        $generation = $this->execute(
            $this->storage->getConnection(),
            'read_session_generation',
            'SELECT generation FROM TotpWebSessionGeneration WHERE userId = ?',
            [$userId]
        )->fetchColumn();

        return $generation === false ? null : $generation;
    }

    public function enabledSessionState(int $userId): WebSessionState
    {
        $row = $this->execute(
            $this->storage->getConnection(),
            'read_session_generation',
            'SELECT g.generation, u.isAdminApp, u.isAdminAcc, u.userProfileId, p.profile
             FROM User u
             JOIN UserProfile p ON p.id = u.userProfileId
             LEFT JOIN TotpWebSessionGeneration g ON g.userId = u.id
             WHERE u.id = ? AND COALESCE(u.isDisabled, 0) = 0',
            [$userId]
        )->fetch(PDO::FETCH_ASSOC);

        if ($row === false) {
            throw new NoSuchItemException('Enabled User required for Web session');
        }

        try {
            $profile = (new UserProfile(['profile' => $row['profile']]))->hydrate(ProfileData::class);
        } catch (SPException $e) {
            throw new NoSuchItemException('Invalid profile for Web session', previous: $e);
        }
        if (!$profile instanceof ProfileData) {
            throw new NoSuchItemException('Valid profile required for Web session');
        }

        return new WebSessionState(
            $row['generation'],
            (int) $row['isAdminApp'] === 1,
            (int) $row['isAdminAcc'] === 1,
            (int) $row['userProfileId'],
            $profile,
        );
    }

    /** @inheritDoc */
    public function withSignInState(TotpRecoveryVersion $expected, callable $persist): mixed
    {
        return $this->transaction('persist_sign_in', function (PDO $connection) use ($expected, $persist): mixed {
            if (!$this->lockEnrollment($connection, $expected->userId)
                || $this->lockAndReadVersion($connection, $expected->userId) != $expected
            ) {
                throw $this->writeFailed();
            }

            return $persist();
        }, webState: true);
    }

    public function resetMarker(int $userId): ?string
    {
        $marker = $this->execute(
            $this->storage->getConnection(),
            'read_reset_marker',
            'SELECT resetMarker FROM TotpWebState WHERE userId = ?',
            [$userId]
        )->fetchColumn();

        return is_string($marker) ? $marker : null;
    }

    public function hasEnrollment(int $userId): bool
    {
        return $this->execute(
            $this->storage->getConnection(),
            'check_enrollment',
            'SELECT userId FROM TotpEnrollment WHERE userId = ?',
            [$userId]
        )->fetchColumn() !== false;
    }

    public function reserveAttempt(int $userId): bool
    {
        return $this->transaction('reserve_attempt', function (PDO $connection) use ($userId): bool {
            if (!$this->lockEnabledUser($connection, $userId)) {
                return false;
            }
            $this->execute(
                $connection,
                'initialize_web_state',
                'INSERT INTO TotpWebState (userId) VALUES (?) ON DUPLICATE KEY UPDATE userId = VALUES(userId)',
                [$userId]
            );
            $state = $this->execute(
                $connection,
                'lock_attempt_state',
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
                'update_attempt_state',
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
        return $this->transaction('consume_totp_step', function (PDO $connection) use ($version, $step): bool {
            if (!$this->matches($connection, $version)) {
                return false;
            }
            $userId = $version->userId;
            $state = $this->execute(
                $connection,
                'lock_step_state',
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
                'update_totp_step',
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
        ?callable $commitWrapper = null,
        string $ipAddress = '',
    ): ?array {
        if (!$enrollment->active || strlen($marker) !== 16) {
            return null;
        }
        $userId = $enrollment->userId;
        [$payload, $key] = $this->enrollments->encode($enrollment);
        $version = TotpRecoveryVersion::initial($userId);
        [$codes, $verifiers] = $this->prepareCodes($version);

        return $this->transaction('confirm_reset', function (PDO $connection) use (
            $userId,
            $marker,
            $primaryVerifiedAt,
            $seedCreatedAt,
            $confirmedStep,
            $ipAddress,
            $payload,
            $key,
            $version,
            $codes,
            $verifiers,
            $commitWrapper,
        ): ?array {
            $login = $this->lockEnabledUserLogin($connection, $userId);
            if ($login === null || $this->lockEnrollmentRow($connection, $userId)) {
                return null;
            }
            $current = $this->execute(
                $connection,
                'lock_reset_marker',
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
            $this->persistNewEnrollment(
                $connection,
                $userId,
                $payload,
                $key,
                $version,
                $verifiers,
                $confirmedStep,
                clearResetMarker: true,
            );

            // The wrapper writer uses the same shared database connection and joins this transaction.
            if ($commitWrapper !== null) {
                $commitWrapper();
            }

            $this->writeAdministratorAudit(
                $connection,
                $userId,
                $userId,
                mb_substr($login, 0, 25),
                $ipAddress,
                ['authorization' => 'web_reset_or_required'],
                'totp.enroll',
                'authenticator_enrolled',
            );

            return array_values($codes);
        }, webState: true, audit: true);
    }

    public function confirmMandatoryEnrollment(
        #[\SensitiveParameter] TotpEnrollment $enrollment,
        int $primaryVerifiedAt,
        int $seedCreatedAt,
        int $confirmedStep,
        string $ipAddress,
        ?string $actorSessionGeneration,
        ?string $policySessionGeneration,
        ?callable $commitWrapper = null,
    ): ?array {
        if (!$enrollment->active) {
            return null;
        }
        $userId = $enrollment->userId;
        [$payload, $key] = $this->enrollments->encode($enrollment);
        $version = TotpRecoveryVersion::initial($userId);
        [$codes, $verifiers] = $this->prepareCodes($version);

        return $this->transaction('confirm_mandatory_enrollment', function (PDO $connection) use (
            $userId,
            $primaryVerifiedAt,
            $seedCreatedAt,
            $confirmedStep,
            $ipAddress,
            $payload,
            $key,
            $version,
            $codes,
            $verifiers,
            $commitWrapper,
            $actorSessionGeneration,
            $policySessionGeneration,
        ): ?array {
            $policy = $this->lockPolicy($connection);
            if (!$policy->mandatory || $policy->sessionGeneration !== $policySessionGeneration) {
                return null;
            }
            $login = $this->lockEnabledUserLogin($connection, $userId);
            if ($login === null
                || $this->lockActorSessionGeneration($connection, $userId) !== $actorSessionGeneration
                || $this->lockEnrollmentRow($connection, $userId)
            ) {
                return null;
            }
            $this->execute(
                $connection,
                'initialize_web_state',
                'INSERT INTO TotpWebState (userId) VALUES (?) ON DUPLICATE KEY UPDATE userId = VALUES(userId)',
                [$userId]
            );
            $current = $this->execute(
                $connection,
                'lock_reset_marker',
                'SELECT resetMarker FROM TotpWebState WHERE userId = ? FOR UPDATE',
                [$userId]
            )->fetchColumn();
            $now = time();
            if ($current !== null
                || min($primaryVerifiedAt, $seedCreatedAt) <= $now - 300
                || max($primaryVerifiedAt, $seedCreatedAt) > $now
                || !$this->isCurrentStep($confirmedStep, $now)
            ) {
                return null;
            }
            $this->persistNewEnrollment($connection, $userId, $payload, $key, $version, $verifiers, $confirmedStep);

            if ($commitWrapper !== null) {
                $commitWrapper();
            }

            $this->writeAdministratorAudit(
                $connection,
                $userId,
                $userId,
                mb_substr($login, 0, 25),
                $ipAddress,
                ['authorization' => 'mandatory_policy_login'],
                'totp.enroll',
                'authenticator_enrolled',
            );

            return array_values($codes);
        }, webState: true, audit: true, policy: true);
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
                'read_verifier',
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

        return $this->transaction('consume', function (PDO $connection) use ($expected, $slot, $verifier): bool {
            if (!$this->matches($connection, $expected)) {
                return false;
            }

            $deleted = $this->execute(
                $connection,
                'consume_verifier',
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

        return $this->transaction('regenerate', function (PDO $connection) use ($userId, $sessionBinding, $proof, $next, $codes, $verifiers): ?array {
            if (!$this->allowsMutation($connection, $userId, $sessionBinding, $proof, TotpMutationPurpose::Regenerate)) {
                return null;
            }
            if ($proof->isPasswordBacked() && !$proof->matchesCredential($this->lockActorCredential($connection, $userId))) {
                return null;
            }
            $this->execute($connection, 'delete_user_verifiers', 'DELETE FROM TotpRecoveryVerifier WHERE userId = ?', [$userId]);
            $this->insertVerifiers($connection, $userId, $verifiers);
            if ($this->execute(
                $connection,
                'update_set_generation',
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

        return $this->transaction('replace', function (PDO $connection) use (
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
                    'lock_reset_marker',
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
                    'advance_totp_step',
                    'UPDATE TotpWebState SET lastTotpStep = GREATEST(COALESCE(lastTotpStep, 0), ?) WHERE userId = ?',
                    [$confirmedStep, $userId]
                );
            }
            if ($this->execute(
                $connection,
                'update_enrollment',
                'UPDATE TotpEnrollment SET payload = ?, protectedKey = ? WHERE userId = ?',
                [$payload, $key, $userId]
            )->rowCount() !== 1) {
                throw $this->writeFailed();
            }
            $this->execute($connection, 'delete_user_verifiers', 'DELETE FROM TotpRecoveryVerifier WHERE userId = ?', [$userId]);
            if ($this->execute(
                $connection,
                'update_recovery_version',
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
    private function persistNewEnrollment(
        PDO $connection,
        int $userId,
        #[\SensitiveParameter] string $payload,
        #[\SensitiveParameter] string $key,
        TotpRecoveryVersion $version,
        #[\SensitiveParameter] array $verifiers,
        int $confirmedStep,
        bool $clearResetMarker = false,
    ): void {
        $this->execute(
            $connection,
            'insert_enrollment',
            'INSERT INTO TotpEnrollment (userId, payload, protectedKey) VALUES (?, ?, ?)',
            [$userId, $payload, $key]
        );
        $this->execute(
            $connection,
            'insert_recovery_set',
            'INSERT INTO TotpRecoverySet (userId, enrollmentGeneration, setGeneration) VALUES (?, ?, ?)',
            [$userId, $version->enrollmentGeneration, $version->setGeneration]
        );
        $this->insertVerifiers($connection, $userId, $verifiers);
        $sql = $clearResetMarker
            ? 'UPDATE TotpWebState SET resetMarker = NULL, lastTotpStep = GREATEST(COALESCE(lastTotpStep, 0), ?) WHERE userId = ?'
            : 'UPDATE TotpWebState SET lastTotpStep = GREATEST(COALESCE(lastTotpStep, 0), ?) WHERE userId = ?';
        if ($this->execute(
            $connection,
            $clearResetMarker ? 'confirm_reset_marker' : 'advance_totp_step',
            $sql,
            [$confirmedStep, $userId]
        )->rowCount() !== 1) {
            throw $this->writeFailed();
        }
    }

    /** @param array<int,string> $verifiers */
    private function insertVerifiers(PDO $connection, int $userId, #[\SensitiveParameter] array $verifiers): void
    {
        foreach ($verifiers as $slot => $verifier) {
            $this->execute(
                $connection,
                'insert_verifier',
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
            'lock_verifier_slots',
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
        $user = $this->execute($connection, 'lock_enabled_user', 'SELECT isDisabled FROM `User` WHERE id = ? FOR UPDATE', [$userId]);
        $disabled = $user->fetchColumn();

        return $disabled !== false && (int)$disabled === 0;
    }

    private function lockEnabledUserLogin(PDO $connection, int $userId): ?string
    {
        $user = $this->execute(
            $connection,
            'lock_enabled_user_login',
            'SELECT login, isDisabled FROM `User` WHERE id = ? FOR UPDATE',
            [$userId]
        )->fetch(PDO::FETCH_ASSOC);

        return $user !== false && (int)$user['isDisabled'] === 0 && is_string($user['login'])
            ? $user['login']
            : null;
    }

    private function lockEnrollmentRow(PDO $connection, int $userId): bool
    {
        return $this->execute(
            $connection,
            'lock_enrollment',
            'SELECT userId FROM TotpEnrollment WHERE userId = ? FOR UPDATE',
            [$userId]
        )->fetchColumn() !== false;
    }

    private function lockActiveEnrollment(PDO $connection, int $userId): bool
    {
        $row = $this->execute(
            $connection,
            'lock_active_enrollment',
            'SELECT payload, protectedKey FROM TotpEnrollment WHERE userId = ? FOR UPDATE',
            [$userId]
        )->fetch(PDO::FETCH_ASSOC);

        return $row !== false && $this->enrollments->decode($userId, $row['payload'], $row['protectedKey'])->active;
    }

    private function lockAndReadVersion(PDO $connection, int $userId): ?TotpRecoveryVersion
    {
        $row = $this->execute(
            $connection,
            'lock_recovery_version',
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

    private function lockPolicy(PDO $connection): TotpPolicyState
    {
        $row = $this->execute(
            $connection,
            'lock_totp_policy',
            'SELECT mandatory, sessionGeneration FROM TotpPolicy WHERE id = 1 FOR UPDATE',
            []
        )->fetch(PDO::FETCH_ASSOC);
        return $this->hydratePolicyState($row);
    }

    /** @param array<string, mixed>|false $row */
    private function hydratePolicyState(array|false $row): TotpPolicyState
    {
        if ($row === false || !in_array($row['mandatory'], [0, 1, '0', '1'], true)
            || !is_string($row['sessionGeneration'])
        ) {
            throw TotpEnrollmentStorageException::writeFailed('TOTP policy is unavailable');
        }

        $mandatory = (int)$row['mandatory'] === 1;
        $generation = $row['sessionGeneration'];
        if ($generation === '' ? $mandatory : preg_match('/^[a-f0-9]{32}$/D', $generation) !== 1) {
            throw TotpEnrollmentStorageException::writeFailed('TOTP policy is unavailable');
        }

        return new TotpPolicyState($mandatory, $generation === '' ? null : $generation);
    }

    private function lockActorCredential(PDO $connection, int $actorId): ?string
    {
        $credential = $this->execute(
            $connection,
            'read_actor_credential',
            'SELECT pass FROM User WHERE id = ? AND COALESCE(isChangePass, 0) = 0 FOR UPDATE',
            [$actorId],
        )->fetchColumn();

        return is_string($credential) && $credential !== '' ? $credential : null;
    }

    private function lockActorSessionGeneration(PDO $connection, int $actorId): ?string
    {
        $generation = $this->execute(
            $connection,
            'lock_actor_session_generation',
            'SELECT generation FROM TotpWebSessionGeneration WHERE userId = ? FOR UPDATE',
            [$actorId],
        )->fetchColumn();

        return is_string($generation) ? $generation : null;
    }

    private function lockSelfServiceUser(
        PDO $connection,
        int $userId,
        #[\SensitiveParameter] string $credentialRevision,
    ): ?string {
        $user = $this->execute(
            $connection,
            'lock_enroll_user',
            'SELECT login, pass, isDisabled, isChangePass FROM `User` WHERE id = ? FOR UPDATE',
            [$userId]
        )->fetch(PDO::FETCH_ASSOC);
        if ($user === false || (int)$user['isDisabled'] !== 0 || (int)$user['isChangePass'] !== 0
            || !is_string($user['pass']) || $user['pass'] === ''
            || !is_string($user['login'])
        ) {
            return null;
        }
        $expectedRevision = TotpMutationProof::credentialRevision($user['pass']);
        if ($expectedRevision === null || !hash_equals($expectedRevision, $credentialRevision)) {
            return null;
        }

        return $user['login'];
    }

    /**
     * @template T
     * @param callable(PDO): T $operation
     * @return T
     */
    private function transaction(
        string $name,
        callable $operation,
        ?PDO $connection = null,
        bool $webState = false,
        bool $audit = false,
        bool $policy = false
    ): mixed {
        $connection ??= $this->storage->getConnection();
        $this->assertCanStart($connection);
        try {
            if (!$connection->beginTransaction()) {
                throw $this->writeFailed();
            }
            $this->requestLock->protectWrite($connection);
            $this->assertTransactionalTables($connection, $webState, $audit, $policy);
            $result = $operation($connection);
            if (!$this->preparedSql->commit($connection, 'totp.recovery.' . $name)) {
                throw $this->writeFailed();
            }

            return $result;
        } catch (PDOException) {
            throw $this->writeFailed();
        } finally {
            if ($connection->inTransaction()) {
                try {
                    $this->preparedSql->rollBack($connection, 'totp.recovery.' . $name);
                } catch (PDOException) {
                    throw $this->writeFailed();
                }
            }
        }
    }

    private function assertTransactionalTables(PDO $connection, bool $webState, bool $audit, bool $policy = false): void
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
        if ($policy) {
            $tables[] = 'TotpPolicy';
        }
        foreach ($tables as $table) {
            $this->execute($connection, 'lock_table_metadata', "SELECT 1 FROM `$table` LIMIT 0 FOR UPDATE", [])->closeCursor();
        }
        $placeholders = implode(', ', array_fill(0, count($tables), '?'));
        $engines = $this->execute(
            $connection,
            'read_table_engines',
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
    private function execute(
        PDO $connection,
        string $operation,
        string $sql,
        #[\SensitiveParameter] array $parameters
    ): PDOStatement {
        try {
            $statement = $this->preparedSql->execute($connection, 'totp.recovery.' . $operation, $sql, $parameters);
        } catch (PDOException) {
            throw $this->writeFailed();
        }
        if ($statement === false) {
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
