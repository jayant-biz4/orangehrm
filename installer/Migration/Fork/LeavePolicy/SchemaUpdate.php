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
 * Fork patch (leave policy): optional holidays table, optional holiday screens, menu, API permission
 * and lang strings. The leave policy rules (settings, marriage anniversary field) are not in this
 * release. Each piece is checked on its own, so it is safe to run again after a partial failure (MySQL
 * DDL is not transactional). Used by the installer migration and by
 * `bin/console orangehrm:leave:leave-policy-schema`.
 * See docs/fork-leave-policy.md
 */
class SchemaUpdate
{
    public const OPTIONAL_HOLIDAY_TABLE = 'ohrm_optional_holiday';
    public const OPTIONAL_HOLIDAY_INDEX = 'optional_holiday_location_id_date';
    public const OPTIONAL_HOLIDAY_FOREIGN_KEY = 'optional_holiday_location_id';
    public const API_DATA_GROUP = 'apiv2_leave_optional_holidays';
    public const LIST_SCREEN_URL = 'viewOptionalHolidays';
    public const MENU_TITLE = 'Optional Holidays';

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
        (new LangStringHelper($this->connection))->insertOrUpdateLangStrings(__DIR__, 'leave');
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

    private function seedPermissions(): void
    {
        if (!$this->dataGroupExists(self::API_DATA_GROUP)) {
            $this->dataGroupHelper->insertApiPermissions(__DIR__ . '/permission/api.yaml');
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
}
