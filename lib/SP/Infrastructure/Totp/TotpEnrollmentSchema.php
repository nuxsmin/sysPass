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
use SP\Domain\Database\Ports\DatabaseInterface;
use SP\Domain\Database\Ports\QueryFactoryInterface;
use SP\Domain\Totp\Ports\TotpEnrollmentSchema as TotpEnrollmentSchemaPort;
use SP\Domain\Upgrade\Services\UpgradeException;

final readonly class TotpEnrollmentSchema implements TotpEnrollmentSchemaPort
{
    public function __construct(
        private DatabaseInterface $database,
        private QueryFactoryInterface $queryFactory
    ) {
    }

    public function assertValid(): void
    {
        $this->assertTable('TotpEnrollment', [
            ['userId', 'smallint', true, null],
            ['payload', 'varbinary', false, 512],
            ['protectedKey', 'varbinary', false, 512],
        ], ['userId'], 'User', 'id', 'Incompatible TOTP enrollment table');
    }

    public function assertRecoveryValid(): void
    {
        $this->assertTable('TotpRecoverySet', [
            ['userId', 'smallint', true, null],
            ['enrollmentGeneration', 'varbinary', false, 23],
            ['setGeneration', 'varbinary', false, 23],
        ], ['userId'], 'TotpEnrollment', 'userId', 'Incompatible TOTP recovery set table');
        $this->assertTable('TotpRecoveryVerifier', [
            ['userId', 'smallint', true, null],
            ['slot', 'tinyint', true, null],
            ['verifier', 'varbinary', false, 255],
        ], ['userId', 'slot'], 'TotpRecoverySet', 'userId', 'Incompatible TOTP recovery verifier table');
    }

    public function assertWebStateValid(): void
    {
        $this->assertTable('TotpWebState', [
            ['userId', 'smallint', true, null],
            ['resetMarker', 'varbinary', false, 16, true],
            ['attemptWindow', 'bigint', true, null],
            ['attempts', 'tinyint', true, null],
            ['lastTotpStep', 'bigint', true, null, true],
        ], ['userId'], 'User', 'id', 'Incompatible TOTP Web state table');
    }

    public function assertWebSessionGenerationValid(): void
    {
        $this->assertTable('TotpWebSessionGeneration', [
            ['userId', 'smallint', true, null],
            ['generation', 'varbinary', false, 32],
        ], ['userId'], 'User', 'id', 'Incompatible TOTP Web session generation table');
    }

    public function assertPolicyValid(): void
    {
        $this->assertTable('TotpPolicy', [
            ['id', 'tinyint', true, null],
            ['mandatory', 'tinyint', true, null],
            ['sessionGeneration', 'varbinary', false, 32],
        ], ['id'], null, null, 'Incompatible TOTP policy table');
    }

    /**
     * @param list<array{string, string, bool, ?int, 4?:bool}> $expectedColumns
     * @param list<string> $primaryKey
     */
    private function assertTable(
        string $table,
        array $expectedColumns,
        array $primaryKey,
        ?string $parentTable,
        ?string $parentColumn,
        string $message
    ): void {
        $engines = $this->fetchMetadata(
            "SELECT ENGINE FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?",
            $table
        );
        $engine = $engines[0][0] ?? null;

        $columns = $this->fetchMetadata(
            "SELECT COLUMN_NAME, DATA_TYPE, COLUMN_TYPE, CHARACTER_MAXIMUM_LENGTH, IS_NULLABLE, EXTRA
             FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?
             ORDER BY ORDINAL_POSITION",
            $table,
            PDO::FETCH_ASSOC
        );

        $keys = $this->fetchMetadata(
            "SELECT IF(k.CONSTRAINT_NAME = 'PRIMARY', 'primary', 'foreign'), k.COLUMN_NAME,
                    IF(k.REFERENCED_TABLE_SCHEMA = DATABASE(), k.REFERENCED_TABLE_NAME, NULL),
                    k.REFERENCED_COLUMN_NAME, r.DELETE_RULE
             FROM information_schema.KEY_COLUMN_USAGE k
             LEFT JOIN information_schema.REFERENTIAL_CONSTRAINTS r
               ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME
               AND r.TABLE_NAME = k.TABLE_NAME
             WHERE k.TABLE_SCHEMA = DATABASE() AND k.TABLE_NAME = ?
               AND (k.CONSTRAINT_NAME = 'PRIMARY' OR k.REFERENCED_TABLE_NAME IS NOT NULL)
             ORDER BY k.CONSTRAINT_NAME = 'PRIMARY' DESC, k.ORDINAL_POSITION",
            $table
        );
        $expectedKeys = array_map(static fn(string $column): array => ['primary', $column, null, null, null], $primaryKey);
        if ($parentTable !== null && $parentColumn !== null) {
            $expectedKeys[] = ['foreign', 'userId', $parentTable, $parentColumn, 'CASCADE'];
        }

        if (!is_string($engine)
            || strcasecmp($engine, 'InnoDB') !== 0
            || !$this->hasExpectedColumns($columns, $expectedColumns)
            || $keys !== $expectedKeys
            || !$this->hasCompatibleUniqueIndexes($table, $primaryKey)
            || !$this->hasNoCheckConstraints($table)) {
            throw UpgradeException::error($message);
        }
    }

    private function hasNoCheckConstraints(string $table): bool
    {
        $rows = $this->fetchMetadata(
            "SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_TYPE = 'CHECK'",
            $table
        );

        return in_array($rows[0][0] ?? null, [0, '0'], true);
    }

    /** @param list<string> $primaryKey */
    private function hasCompatibleUniqueIndexes(string $table, array $primaryKey): bool
    {
        $uniqueColumns = $this->fetchMetadata(
            "SELECT INDEX_NAME, IF(SUB_PART IS NULL, COLUMN_NAME, NULL)
             FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND NON_UNIQUE = 0 AND INDEX_NAME <> 'PRIMARY'",
            $table
        );
        $indexes = [];
        foreach ($uniqueColumns as [$name, $column]) {
            $indexes[$name][] = $column;
        }

        // A unique index containing the full primary key cannot reject otherwise valid rows.
        foreach ($indexes as $columns) {
            if (array_diff($primaryKey, $columns) !== []) {
                return false;
            }
        }

        return true;
    }

    /** @return list<array<array-key, mixed>> */
    private function fetchMetadata(string $sql, string $table, int $mode = PDO::FETCH_NUM): array
    {
        $query = $this->queryFactory->buildQuery($sql, [1 => $table]);

        return iterator_to_array($this->database->doFetchWithOptions(
            $this->queryFactory->buildQueryData($query),
            mode: $mode
        ), false);
    }

    /**
     * @param list<array<array-key, mixed>> $columns
     * @param list<array{string, string, bool, ?int, 4?:bool}> $expected
     */
    private function hasExpectedColumns(array $columns, array $expected): bool
    {
        if (count($columns) !== count($expected)) {
            return false;
        }

        foreach ($expected as $index => [$name, $type, $unsigned, $length]) {
            $column = $columns[$index];
            $nullable = $expected[$index][4] ?? false;
            if ($column['COLUMN_NAME'] !== $name
                || $column['DATA_TYPE'] !== $type
                || str_ends_with($column['COLUMN_TYPE'], ' unsigned') !== $unsigned
                || ($column['CHARACTER_MAXIMUM_LENGTH'] === null ? null : (int)$column['CHARACTER_MAXIMUM_LENGTH']) !== $length
                || $column['IS_NULLABLE'] !== ($nullable ? 'YES' : 'NO')
                || $column['EXTRA'] !== '') {
                return false;
            }
        }

        return true;
    }
}
