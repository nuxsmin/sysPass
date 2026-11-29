<?php
declare(strict_types=1);
/**
 * sysPass
 * @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
 * This file is part of sysPass, distributed under the GNU General Public License v3 or later.
 */

namespace SP\Infrastructure\Crypt;

use SP\Domain\Common\Services\ServiceException;
use SP\Domain\Crypt\Ports\TemporaryKeyCleanup as TemporaryKeyCleanupPort;
use SP\Domain\Crypt\Ports\TemporaryMasterPassService;
use SP\Domain\Database\Ports\DbStorageHandler;
use Throwable;

/** Serializes expiry with temporary-key generation by locking its first row. */
final readonly class TemporaryKeyCleanup implements TemporaryKeyCleanupPort
{
    public function __construct(private DbStorageHandler $storage)
    {
    }

    public function cleanup(): bool
    {
        $db = $this->storage->getConnection();
        if ($db->inTransaction()) {
            throw ServiceException::error('Temporary password cleanup requires a separate transaction');
        }

        try {
            $engine = $db->query("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'Config'")->fetchColumn();
            if (!is_string($engine) || strcasecmp($engine, 'InnoDB') !== 0) {
                throw ServiceException::error('Temporary password cleanup requires InnoDB');
            }
            $db->beginTransaction();
            $lock = $db->prepare('SELECT value FROM Config WHERE parameter = ? FOR UPDATE');
            $lock->execute(['tempmaster_pass']);
            $encrypted = $lock->fetchColumn();
            if ($encrypted === false || $encrypted === '') {
                $db->commit();
                return false;
            }

            $metadata = [];
            foreach (['tempmaster_passtime', 'tempmaster_maxtime', 'tempmaster_attempts'] as $param) {
                $lock->execute([$param]);
                $metadata[$param] = $lock->fetchColumn();
            }
            $created = (int)$metadata['tempmaster_passtime'];
            $expires = (int)$metadata['tempmaster_maxtime'];
            $attempts = (int)$metadata['tempmaster_attempts'];
            if ($expires !== 0 && $created > 0 && time() < $expires
                && $attempts < TemporaryMasterPassService::MAX_ATTEMPTS) {
                $db->commit();
                return false;
            }

            $update = $db->prepare('UPDATE Config SET value = ? WHERE parameter = ?');
            foreach ([
                'tempmaster_pass' => '', 'tempmaster_passkey' => '', 'tempmaster_passhash' => '',
                'tempmaster_passtime' => '0', 'tempmaster_maxtime' => '0', 'tempmaster_attempts' => '0',
            ] as $param => $value) {
                $update->execute([$value, $param]);
            }
            $db->commit();
            return true;
        } catch (Throwable $e) {
            // PDO transaction state may change on a server-side failure.
            // @phpstan-ignore if.alwaysFalse
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw ServiceException::error('Temporary password cleanup failed', null, 0, $e instanceof \Exception ? $e : null);
        }
    }
}
