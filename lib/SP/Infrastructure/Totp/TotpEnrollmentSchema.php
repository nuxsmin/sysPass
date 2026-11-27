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
use SP\Domain\Database\Ports\DbStorageHandler;
use SP\Domain\Totp\Ports\TotpEnrollmentSchema as TotpEnrollmentSchemaPort;
use SP\Domain\Upgrade\Services\UpgradeException;

final readonly class TotpEnrollmentSchema implements TotpEnrollmentSchemaPort
{
    public function __construct(private DbStorageHandler $storage)
    {
    }

    public function assertValid(): void
    {
        $connection = $this->storage->getConnection();
        $engine = $connection->query(
            "SELECT ENGINE FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'TotpEnrollment'"
        )->fetchColumn();

        $columns = $connection->query(
            "SELECT COLUMN_NAME, DATA_TYPE, COLUMN_TYPE, CHARACTER_MAXIMUM_LENGTH, IS_NULLABLE, EXTRA
             FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'TotpEnrollment'
             ORDER BY ORDINAL_POSITION"
        )->fetchAll(PDO::FETCH_ASSOC);

        $keys = $connection->query(
            "SELECT IF(k.CONSTRAINT_NAME = 'PRIMARY', 'primary', 'foreign'), k.COLUMN_NAME,
                    IF(k.REFERENCED_TABLE_SCHEMA = DATABASE(), k.REFERENCED_TABLE_NAME, NULL),
                    k.REFERENCED_COLUMN_NAME, r.DELETE_RULE
             FROM information_schema.KEY_COLUMN_USAGE k
             LEFT JOIN information_schema.REFERENTIAL_CONSTRAINTS r
               ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME
               AND r.TABLE_NAME = k.TABLE_NAME
             WHERE k.TABLE_SCHEMA = DATABASE() AND k.TABLE_NAME = 'TotpEnrollment'
               AND (k.CONSTRAINT_NAME = 'PRIMARY' OR k.REFERENCED_TABLE_NAME IS NOT NULL)
             ORDER BY k.CONSTRAINT_NAME = 'PRIMARY' DESC, k.ORDINAL_POSITION"
        )->fetchAll(PDO::FETCH_NUM);
        $expectedKeys = [['primary', 'userId', null, null, null], ['foreign', 'userId', 'User', 'id', 'CASCADE']];

        if (!is_string($engine)
            || strcasecmp($engine, 'InnoDB') !== 0
            || !$this->hasExpectedColumns($columns)
            || $keys !== $expectedKeys) {
            throw UpgradeException::error('Incompatible TOTP enrollment table');
        }
    }

    /** @param list<array<string, mixed>> $columns */
    private function hasExpectedColumns(array $columns): bool
    {
        if (array_column($columns, 'COLUMN_NAME') !== ['userId', 'payload', 'protectedKey']
            || array_column($columns, 'IS_NULLABLE') !== ['NO', 'NO', 'NO']
            || array_column($columns, 'EXTRA') !== ['', '', '']) {
            return false;
        }

        return $columns[0]['DATA_TYPE'] === 'smallint'
            && str_ends_with($columns[0]['COLUMN_TYPE'], ' unsigned')
            && $columns[1]['DATA_TYPE'] === 'varbinary'
            && (int)$columns[1]['CHARACTER_MAXIMUM_LENGTH'] === 512
            && $columns[2]['DATA_TYPE'] === 'varbinary'
            && (int)$columns[2]['CHARACTER_MAXIMUM_LENGTH'] === 512;
    }
}
