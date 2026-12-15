<?php

/**
 * OrangeHRM is a comprehensive Human Resource Management (HRM) System that captures
 * all the essential functionalities required for any enterprise.
 * Copyright (C) 2006 OrangeHRM Inc., http://www.orangehrm.com
 *
 * OrangeHRM is free software: you can redistribute it and/or modify it under the terms of
 * the GNU General Public License as published by the Free Software Foundation, either
 * version 3 of the License, or (at your option) any later version.
 *
 * OrangeHRM is distributed in the hope that it will be useful, but WITHOUT ANY WARRANTY;
 * without even the implied warranty of MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.
 * See the GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License along with OrangeHRM.
 * If not, see <https://www.gnu.org/licenses/>.
 */

namespace OrangeHRM\Installer\Migration\Fork\AttendanceSources;

use DateTime;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\ForeignKeyConstraint;
use Doctrine\DBAL\Types\Types;
use OrangeHRM\Installer\Util\V1\LangStringHelper;
use OrangeHRM\Installer\Util\V1\SchemaHelper;

/**
 * Fork patch (attendance sources): the source tables, the built-in sources and lang strings, each piece checked on
 * its own, so it is safe to run again after a partial failure (MySQL DDL is not transactional). Used by the
 * installer migration and by `bin/console orangehrm:attendance:sources-schema`. See docs/fork-attendance-sources.md
 */
class SchemaUpdate
{
    public const SOURCE_TABLE = 'ohrm_attendance_source';
    public const RECORD_SOURCE_TABLE = 'ohrm_attendance_record_source';
    public const STATUS_LOG_TABLE = 'ohrm_attendance_source_status_log';
    public const SOURCE_KEY_UNIQUE_INDEX = 'attendance_source_key_unique';
    public const RECORD_FOREIGN_KEY = 'attendance_record_source_record_id';
    public const PUNCH_IN_SOURCE_FOREIGN_KEY = 'attendance_record_source_in_source_id';
    public const PUNCH_OUT_SOURCE_FOREIGN_KEY = 'attendance_record_source_out_source_id';
    public const CONFIG_RECORDED_SINCE = 'attendance.sources_recorded_since';
    public const BUILT_IN_SOURCES = ['web', 'app', 'api', 'unknown'];

    private Connection $connection;
    private SchemaHelper $schemaHelper;

    public function __construct(Connection $connection)
    {
        $this->connection = $connection;
        $this->schemaHelper = new SchemaHelper($connection);
    }

    public function apply(): void
    {
        $this->createSourceTable();
        $this->createRecordSourceTable();
        $this->createStatusLogTable();
        foreach (self::BUILT_IN_SOURCES as $key) {
            self::insertSource($this->connection, $key, null, false);
        }
        if ($this->getConfigValue(self::CONFIG_RECORDED_SINCE) === null) {
            $this->connection->insert('hs_hr_config', [
                'name' => self::CONFIG_RECORDED_SINCE,
                'value' => (new DateTime('now', new DateTimeZone('UTC')))->format('Y-m-d'),
            ]);
        }

        $langStringHelper = new LangStringHelper($this->connection);
        $langStringHelper->insertOrUpdateLangStrings(__DIR__, 'attendance');
        $langStringHelper->insertOrUpdateLangStrings(__DIR__, 'admin');
    }

    /**
     * Adds the source if missing; used by the source plugins' steps too
     */
    public static function insertSource(Connection $connection, string $key, ?string $moduleName, bool $officePresence): void
    {
        $exists = $connection->createQueryBuilder()
            ->select('source.id')
            ->from(self::SOURCE_TABLE, 'source')
            ->where('source.source_key = :key')
            ->setParameter('key', $key)
            ->executeQuery()
            ->fetchOne();
        if ($exists === false) {
            $connection->insert(self::SOURCE_TABLE, [
                'source_key' => $key,
                'module_name' => $moduleName,
                'office_presence' => $officePresence ? 1 : 0,
            ]);
        }
    }

    private function createSourceTable(): void
    {
        if (!$this->schemaHelper->tableExists([self::SOURCE_TABLE])) {
            $this->schemaHelper->createTable(self::SOURCE_TABLE)
                ->addColumn('id', Types::INTEGER, ['Autoincrement' => true, 'Notnull' => true])
                ->addColumn('source_key', Types::STRING, ['Length' => 30, 'Notnull' => true])
                ->addColumn('module_name', Types::STRING, ['Length' => 30, 'Notnull' => false, 'Default' => null])
                ->addColumn('office_presence', Types::BOOLEAN, ['Notnull' => true, 'Default' => 0])
                ->setPrimaryKey(['id'])
                ->addUniqueIndex(['source_key'], self::SOURCE_KEY_UNIQUE_INDEX)
                ->create();
        }
    }

    private function createRecordSourceTable(): void
    {
        if (!$this->schemaHelper->tableExists([self::RECORD_SOURCE_TABLE])) {
            // attendance_record_id is BIGINT like ohrm_attendance_record.id, or MySQL refuses the foreign key
            $this->schemaHelper->createTable(self::RECORD_SOURCE_TABLE)
                ->addColumn('attendance_record_id', Types::BIGINT, ['Notnull' => true])
                ->addColumn('punch_in_source_id', Types::INTEGER, ['Notnull' => true])
                ->addColumn('punch_out_source_id', Types::INTEGER, ['Notnull' => false, 'Default' => null])
                ->addColumn('punch_in_edited_at', Types::DATETIME_MUTABLE, ['Notnull' => false, 'Default' => null])
                ->addColumn('punch_out_edited_at', Types::DATETIME_MUTABLE, ['Notnull' => false, 'Default' => null])
                ->addColumn('punch_in_client_id', Types::INTEGER, ['Notnull' => false, 'Default' => null])
                ->addColumn('punch_out_client_id', Types::INTEGER, ['Notnull' => false, 'Default' => null])
                ->setPrimaryKey(['attendance_record_id'])
                ->create();
        }

        $table = $this->connection->createSchemaManager()->introspectTable(self::RECORD_SOURCE_TABLE);
        $foreignKeys = [
            self::RECORD_FOREIGN_KEY => ['attendance_record_id', 'ohrm_attendance_record', 'CASCADE'],
            self::PUNCH_IN_SOURCE_FOREIGN_KEY => ['punch_in_source_id', self::SOURCE_TABLE, 'RESTRICT'],
            self::PUNCH_OUT_SOURCE_FOREIGN_KEY => ['punch_out_source_id', self::SOURCE_TABLE, 'RESTRICT'],
        ];
        foreach ($foreignKeys as $name => [$column, $foreignTable, $onDelete]) {
            if (!$table->hasForeignKey($name)) {
                $this->schemaHelper->addForeignKey(
                    self::RECORD_SOURCE_TABLE,
                    new ForeignKeyConstraint([$column], $foreignTable, ['id'], $name, ['onDelete' => $onDelete])
                );
            }
        }
    }

    private function createStatusLogTable(): void
    {
        if (!$this->schemaHelper->tableExists([self::STATUS_LOG_TABLE])) {
            $this->schemaHelper->createTable(self::STATUS_LOG_TABLE)
                ->addColumn('id', Types::INTEGER, ['Autoincrement' => true, 'Notnull' => true])
                ->addColumn('source_key', Types::STRING, ['Length' => 30, 'Notnull' => true])
                ->addColumn('enabled', Types::BOOLEAN, ['Notnull' => true])
                ->addColumn('changed_at', Types::DATETIME_MUTABLE, ['Notnull' => true])
                ->setPrimaryKey(['id'])
                ->create();
        }
    }

    private function getConfigValue(string $name): ?string
    {
        $value = $this->connection->createQueryBuilder()
            ->select('config.value')
            ->from('hs_hr_config', 'config')
            ->where('config.name = :name')
            ->setParameter('name', $name)
            ->executeQuery()
            ->fetchOne();
        return $value === false ? null : $value;
    }
}
