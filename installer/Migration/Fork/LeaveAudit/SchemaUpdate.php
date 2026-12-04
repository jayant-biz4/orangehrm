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

namespace OrangeHRM\Installer\Migration\Fork\LeaveAudit;

use Doctrine\DBAL\Connection;

/**
 * Fork patch (leave audit): audit columns on ohrm_leave and the ohrm_leave_status_history table.
 * MySQL / MariaDB only (as OrangeHRM). Every step runs only when needed, so it is safe to repeat.
 *
 * - created_at / updated_at are filled by the database (also for writes that bypass the app).
 *   Existing rows stay NULL: there is no record of when they were created (upstream stores the
 *   leave's from date in ohrm_leave_request.date_applied, not the date it was applied).
 * - created_by / updated_by (ohrm_user.id) are filled by the app; no foreign key, so the id is kept
 *   when a user is deleted.
 */
class SchemaUpdate
{
    public const LEAVE_TABLE = 'ohrm_leave';
    public const HISTORY_TABLE = 'ohrm_leave_status_history';

    private Connection $connection;

    public function __construct(Connection $connection)
    {
        $this->connection = $connection;
    }

    public function apply(): void
    {
        foreach (['created_by', 'updated_by'] as $column) {
            if ($this->getColumn($column) === null) {
                $this->connection->executeStatement(
                    "ALTER TABLE `ohrm_leave` ADD COLUMN `$column` INT NULL DEFAULT NULL"
                );
            }
        }

        if ($this->getColumn('created_at') === null) {
            // Added without a default first, so existing rows stay NULL instead of getting today
            $this->connection->executeStatement(
                'ALTER TABLE `ohrm_leave` ADD COLUMN `created_at` DATETIME NULL DEFAULT NULL'
            );
        }
        if ($this->getColumn('created_at')['COLUMN_DEFAULT'] === null) {
            $this->connection->executeStatement(
                'ALTER TABLE `ohrm_leave` MODIFY `created_at` DATETIME NULL DEFAULT CURRENT_TIMESTAMP'
            );
        }

        if ($this->getColumn('updated_at') === null) {
            $this->connection->executeStatement(
                'ALTER TABLE `ohrm_leave` ADD COLUMN `updated_at` DATETIME NULL DEFAULT NULL'
            );
        }
        if (stripos((string)$this->getColumn('updated_at')['EXTRA'], 'on update') === false) {
            // Existing rows keep NULL; MODIFY does not touch values
            $this->connection->executeStatement(
                'ALTER TABLE `ohrm_leave` MODIFY `updated_at` DATETIME NULL
                 DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP'
            );
        }

        $this->connection->executeStatement(
            'CREATE TABLE IF NOT EXISTS `ohrm_leave_status_history` (
                `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `leave_id` INT NOT NULL,
                `leave_request_id` INT NOT NULL,
                `old_status` SMALLINT NULL DEFAULT NULL,
                `new_status` SMALLINT NOT NULL,
                `changed_by` INT NULL DEFAULT NULL,
                `changed_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                KEY `leave_status_history_leave` (`leave_id`),
                KEY `leave_status_history_request` (`leave_request_id`),
                KEY `leave_status_history_changed_at` (`changed_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
    }

    /**
     * @return array{COLUMN_DEFAULT: string|null, EXTRA: string}|null
     */
    private function getColumn(string $column): ?array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT `COLUMN_DEFAULT`, `EXTRA` FROM `information_schema`.`COLUMNS`
             WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = ? AND `COLUMN_NAME` = ?',
            [self::LEAVE_TABLE, $column]
        );
        if ($row === false) {
            return null;
        }
        // MariaDB reports a missing default as the string 'NULL'
        if ($row['COLUMN_DEFAULT'] === 'NULL') {
            $row['COLUMN_DEFAULT'] = null;
        }
        return $row;
    }
}
