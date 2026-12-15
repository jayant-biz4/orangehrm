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

namespace OrangeHRM\Installer\Migration\Fork\TeamsBot;

use Doctrine\DBAL\Connection;
use OrangeHRM\Installer\Migration\Fork\AttendanceSources\SchemaUpdate as AttendanceSourcesSchemaUpdate;

/**
 * Fork patch (Teams bot), see docs/fork-attendance-sources.md. Each part is skipped when already done.
 */
class SchemaUpdate
{
    public const SOURCE_KEY = 'teams';
    public const MODULE_NAME = 'teams_bot';
    public const MODULE_DISPLAY_NAME = 'Teams Bot';
    public const CONFIG_CLIENT_IDS = 'teams_bot.oauth_client_ids';

    private Connection $connection;

    public function __construct(Connection $connection)
    {
        $this->connection = $connection;
    }

    public function apply(): void
    {
        AttendanceSourcesSchemaUpdate::insertSource($this->connection, self::SOURCE_KEY, self::MODULE_NAME, false);
        if ($this->connection->fetchOne('SELECT name FROM hs_hr_config WHERE name = ?', [self::CONFIG_CLIENT_IDS]) === false) {
            $this->connection->insert('hs_hr_config', ['name' => self::CONFIG_CLIENT_IDS, 'value' => '[]']);
        }
        if ($this->connection->fetchOne('SELECT id FROM ohrm_module WHERE name = ?', [self::MODULE_NAME]) === false) {
            // Added switched off: an admin switches it on when the bot starts calling the API
            $this->connection->insert('ohrm_module', [
                'name' => self::MODULE_NAME,
                'status' => 0,
                'display_name' => self::MODULE_DISPLAY_NAME,
            ]);
            $this->connection->executeStatement(
                'INSERT INTO ohrm_attendance_source_status_log (source_key, enabled, changed_at) VALUES (?, 0, UTC_TIMESTAMP())',
                [self::SOURCE_KEY]
            );
        }
    }
}
