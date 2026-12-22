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

namespace OrangeHRM\Installer\Migration\Fork\LeavePolicy;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\ForeignKeyConstraint;
use Doctrine\DBAL\Types\Types;
use OrangeHRM\Installer\Util\V1\DataGroupHelper;
use OrangeHRM\Installer\Util\V1\LangStringHelper;
use OrangeHRM\Installer\Util\V1\SchemaHelper;

/**
 * Fork patch (leave policy rules): optional holidays table, marriage anniversary field, rule settings,
 * optional holiday screens, menu, API permission and lang strings. Each piece is checked on its own,
 * so it is safe to run again after a partial failure (MySQL DDL is not transactional). Used by the
 * installer migration and by `bin/console orangehrm:leave:leave-policy-schema`.
 * See docs/fork-leave-policy.md
 */
class SchemaUpdate
{
    public const OPTIONAL_HOLIDAY_TABLE = 'ohrm_optional_holiday';
    public const OPTIONAL_HOLIDAY_INDEX = 'optional_holiday_location_id_date';
    public const OPTIONAL_HOLIDAY_FOREIGN_KEY = 'optional_holiday_location_id';
    public const ANNIVERSARY_COLUMN = 'emp_marriage_anniversary';
    public const ANNIVERSARY_COPIED_KEY = 'leave.policy.anniversary_copied_from_licence';
    /** Rows moved by the one-off move, for the rollback */
    public const ANNIVERSARY_BACKUP_TABLE = 'ohrm_fork_anniversary_licence_backup';
    private const ANNIVERSARY_MOVE_CONDITION = 'emp_marital_status = :married AND emp_dri_lice_exp_date IS NOT NULL
                 AND emp_marriage_anniversary IS NULL';
    public const API_DATA_GROUP = 'apiv2_leave_optional_holidays';
    public const PICKS_API_DATA_GROUP = 'apiv2_leave_optional_holiday_picks';
    public const LIST_SCREEN_URL = 'viewOptionalHolidays';
    public const MENU_TITLE = 'Optional Holidays';

    /**
     * Config key => leave type name it is seeded from (empty when no such leave type).
     */
    public const LEAVE_TYPE_KEYS = [
        'leave.policy.casual_leave_type_id' => 'Casual Leave',
        'leave.policy.optional_leave_type_id' => 'Optional Holiday',
        'leave.policy.birthday_leave_type_id' => 'Birthday Leave',
        'leave.policy.marriage_anniversary_leave_type_id' => 'Marriage Anniversary Leave',
        'leave.policy.work_anniversary_leave_type_id' => 'Work Anniversary Leave',
    ];

    public const VALUE_KEYS = [
        'leave.policy.casual_max_days_per_month' => '2',
        'leave.policy.casual_max_consecutive_days' => '2',
        'leave.policy.work_anniversary_milestone_years' => '5,10,15',
    ];

    private Connection $connection;
    private SchemaHelper $schemaHelper;
    private DataGroupHelper $dataGroupHelper;

    public function __construct(Connection $connection)
    {
        $this->connection = $connection;
        $this->schemaHelper = new SchemaHelper($connection);
        $this->dataGroupHelper = new DataGroupHelper($connection);
    }

    public function apply(): void
    {
        $this->createOptionalHolidayTable();
        $this->addMarriageAnniversary();
        $this->seedConfig();
        (new LangStringHelper($this->connection))->insertOrUpdateLangStrings(__DIR__, 'leave');
        (new LangStringHelper($this->connection))->insertOrUpdateLangStrings(__DIR__, 'pim');
        $this->seedPermissions();
        $this->seedMenu();
    }

    private function createOptionalHolidayTable(): void
    {
        if (!$this->schemaHelper->tableExists([self::OPTIONAL_HOLIDAY_TABLE])) {
            $this->schemaHelper->createTable(self::OPTIONAL_HOLIDAY_TABLE)
                ->addColumn('id', Types::INTEGER, ['Autoincrement' => true, 'Unsigned' => true])
                ->addColumn('name', Types::STRING, ['Length' => 200])
                ->addColumn('date', Types::DATE_MUTABLE)
                ->addColumn('location_id', Types::INTEGER, ['Notnull' => false, 'Default' => null])
                ->setPrimaryKey(['id'])
                ->addIndex(['location_id', 'date'], self::OPTIONAL_HOLIDAY_INDEX)
                ->create();
        }
        // Checked on its own: a run that failed after creating the table must still add it
        $foreignKeys = $this->schemaHelper->getSchemaManager()->listTableForeignKeys(self::OPTIONAL_HOLIDAY_TABLE);
        foreach ($foreignKeys as $foreignKey) {
            if ($foreignKey->getName() === self::OPTIONAL_HOLIDAY_FOREIGN_KEY) {
                return;
            }
        }
        $this->schemaHelper->addForeignKey(
            self::OPTIONAL_HOLIDAY_TABLE,
            new ForeignKeyConstraint(
                ['location_id'],
                'ohrm_location',
                ['id'],
                self::OPTIONAL_HOLIDAY_FOREIGN_KEY,
                ['onDelete' => 'CASCADE']
            )
        );
    }

    /**
     * Adds the column, then once (guarded by a config row) moves the anniversary dates that were kept
     * in the driving licence expiry field of married employees. The moved rows are copied to
     * self::ANNIVERSARY_BACKUP_TABLE first, in the same transaction.
     */
    public function addMarriageAnniversary(): void
    {
        if (!$this->schemaHelper->columnExists('hs_hr_employee', self::ANNIVERSARY_COLUMN)) {
            $this->schemaHelper->addColumn(
                'hs_hr_employee',
                self::ANNIVERSARY_COLUMN,
                Types::DATE_MUTABLE,
                ['Notnull' => false, 'Default' => null]
            );
        }
        if ($this->getConfigValue(self::ANNIVERSARY_COPIED_KEY) !== null) {
            return;
        }
        // Before the transaction: MySQL DDL commits implicitly
        if (!$this->schemaHelper->tableExists([self::ANNIVERSARY_BACKUP_TABLE])) {
            $this->schemaHelper->createTable(self::ANNIVERSARY_BACKUP_TABLE)
                ->addColumn('id', Types::INTEGER, ['Autoincrement' => true, 'Unsigned' => true])
                ->addColumn('emp_number', Types::INTEGER)
                ->addColumn('emp_dri_lice_exp_date', Types::DATE_MUTABLE)
                ->addColumn('moved_on', Types::DATE_MUTABLE)
                ->setPrimaryKey(['id'])
                ->create();
        }
        $this->connection->transactional(function (Connection $connection) {
            $connection->executeStatement(
                'INSERT INTO ' . self::ANNIVERSARY_BACKUP_TABLE . ' (emp_number, emp_dri_lice_exp_date, moved_on)
                 SELECT emp_number, emp_dri_lice_exp_date, :movedOn FROM hs_hr_employee
                 WHERE ' . self::ANNIVERSARY_MOVE_CONDITION,
                ['married' => 'Married', 'movedOn' => date('Y-m-d')]
            );
            $connection->executeStatement(
                'UPDATE hs_hr_employee SET emp_marriage_anniversary = emp_dri_lice_exp_date, emp_dri_lice_exp_date = NULL
                 WHERE ' . self::ANNIVERSARY_MOVE_CONDITION,
                ['married' => 'Married']
            );
            $this->insertConfig(self::ANNIVERSARY_COPIED_KEY, date('Y-m-d'));
        });
    }

    private function seedConfig(): void
    {
        foreach (self::LEAVE_TYPE_KEYS as $key => $leaveTypeName) {
            if ($this->getConfigValue($key) !== null) {
                continue;
            }
            $id = $this->connection->createQueryBuilder()
                ->select('leaveType.id')
                ->from('ohrm_leave_type', 'leaveType')
                ->where('leaveType.name = :name')
                ->setParameter('name', $leaveTypeName)
                ->andWhere('leaveType.deleted = 0')
                ->orderBy('leaveType.id')
                ->setMaxResults(1)
                ->executeQuery()
                ->fetchOne();
            $this->insertConfig($key, $id === false ? '' : (string)$id);
        }
        foreach (self::VALUE_KEYS as $key => $value) {
            if ($this->getConfigValue($key) === null) {
                $this->insertConfig($key, $value);
            }
        }
    }

    private function seedPermissions(): void
    {
        if (!$this->dataGroupExists(self::API_DATA_GROUP)) {
            $this->dataGroupHelper->insertApiPermissions(__DIR__ . '/permission/api.yaml');
        }
        if (!$this->dataGroupExists(self::PICKS_API_DATA_GROUP)) {
            $this->dataGroupHelper->insertApiPermissions(__DIR__ . '/permission/api-picks.yaml');
        }
        $moduleId = $this->dataGroupHelper->getModuleIdByName('leave');
        if ($this->findScreenId($moduleId, self::LIST_SCREEN_URL) === false) {
            $this->dataGroupHelper->insertScreenPermissions(__DIR__ . '/permission/screen.yaml');
        }
    }

    private function seedMenu(): void
    {
        $leaveMenuId = $this->connection->createQueryBuilder()
            ->select('menuItem.id')
            ->from('ohrm_menu_item', 'menuItem')
            ->where('menuItem.menu_title = :title')
            ->setParameter('title', 'Leave')
            ->andWhere('menuItem.level = 1')
            ->executeQuery()
            ->fetchOne();
        $configureMenuId = $this->connection->createQueryBuilder()
            ->select('menuItem.id')
            ->from('ohrm_menu_item', 'menuItem')
            ->where('menuItem.menu_title = :title')
            ->setParameter('title', 'Configure')
            ->andWhere('menuItem.parent_id = :parentId')
            ->setParameter('parentId', $leaveMenuId)
            ->executeQuery()
            ->fetchOne();
        if ($configureMenuId === false) {
            return;
        }
        $exists = $this->connection->createQueryBuilder()
            ->select('menuItem.id')
            ->from('ohrm_menu_item', 'menuItem')
            ->where('menuItem.menu_title = :title')
            ->setParameter('title', self::MENU_TITLE)
            ->andWhere('menuItem.parent_id = :parentId')
            ->setParameter('parentId', $configureMenuId)
            ->executeQuery()
            ->fetchOne();
        if ($exists !== false) {
            return;
        }
        $screenId = $this->findScreenId($this->dataGroupHelper->getModuleIdByName('leave'), self::LIST_SCREEN_URL);
        $this->connection->createQueryBuilder()
            ->insert('ohrm_menu_item')
            ->values([
                'menu_title' => ':title',
                'screen_id' => ':screenId',
                'parent_id' => ':parentId',
                'level' => ':level',
                'order_hint' => ':orderHint',
                'status' => ':status',
            ])
            ->setParameter('title', self::MENU_TITLE)
            ->setParameter('screenId', $screenId)
            ->setParameter('parentId', $configureMenuId)
            ->setParameter('level', 3)
            ->setParameter('orderHint', 450)
            ->setParameter('status', 1)
            ->executeStatement();
    }

    /**
     * @param int|string $moduleId
     * @return int|string|false
     */
    private function findScreenId($moduleId, string $url)
    {
        return $this->connection->createQueryBuilder()
            ->select('screen.id')
            ->from('ohrm_screen', 'screen')
            ->where('screen.module_id = :moduleId')
            ->setParameter('moduleId', $moduleId)
            ->andWhere('screen.action_url = :url')
            ->setParameter('url', $url)
            ->executeQuery()
            ->fetchOne();
    }

    private function dataGroupExists(string $name): bool
    {
        return $this->connection->createQueryBuilder()
            ->select('dataGroup.id')
            ->from('ohrm_data_group', 'dataGroup')
            ->where('dataGroup.name = :name')
            ->setParameter('name', $name)
            ->executeQuery()
            ->fetchOne() !== false;
    }

    private function getConfigValue(string $key): ?string
    {
        $value = $this->connection->createQueryBuilder()
            ->select('config.value')
            ->from('hs_hr_config', 'config')
            ->where('config.name = :name')
            ->setParameter('name', $key)
            ->executeQuery()
            ->fetchOne();
        return $value === false ? null : (string)$value;
    }

    private function insertConfig(string $key, string $value): void
    {
        $this->connection->createQueryBuilder()
            ->insert('hs_hr_config')
            ->values(['name' => ':name', 'value' => ':value'])
            ->setParameter('name', $key)
            ->setParameter('value', $value)
            ->executeStatement();
    }
}
