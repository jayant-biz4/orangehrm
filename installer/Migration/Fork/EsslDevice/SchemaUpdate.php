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

namespace OrangeHRM\Installer\Migration\Fork\EsslDevice;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\ForeignKeyConstraint;
use Doctrine\DBAL\Types\Types;
use RuntimeException;
use OrangeHRM\Installer\Migration\Fork\AttendanceSources\SchemaUpdate as AttendanceSourcesSchemaUpdate;
use OrangeHRM\Installer\Util\V1\DataGroupHelper;
use OrangeHRM\Installer\Util\V1\LangStringHelper;
use OrangeHRM\Installer\Util\V1\SchemaHelper;

/**
 * Fork patch (eSSL device), see docs/fork-essl-device.md. Each step is guarded: safe to run repeatedly.
 * The module goes in last: until it exists the import answers 403, so a sync during the deploy can't
 * write a punch without its source.
 */
class SchemaUpdate
{
    public const SOURCE_KEY = 'essl';
    public const MODULE_NAME = 'essl_device';
    public const MODULE_DISPLAY_NAME = 'eSSL Device';
    public const CONFIG_CLIENT_IDS = 'essl_device.oauth_client_ids';
    public const DEFAULT_CLIENT_ID = 'essl-sync';
    public const DEVICE_NOTE = 'eSSL device';
    public const API_DATA_GROUP = 'apiv2_attendance_device_import';
    public const API_NAME = 'OrangeHRM\\EsslDevice\\Api\\DeviceImportAPI';
    public const OLD_API_NAME = 'OrangeHRM\\Attendance\\Api\\AttendanceDeviceImportAPI';
    public const PRESENCE_TABLE = 'ohrm_attendance_device_presence';
    public const SETTINGS_API_DATA_GROUP = 'apiv2_essl_device_settings';
    public const SETTINGS_SCREEN_URL = 'viewEsslDeviceSettings';
    public const SETTINGS_MENU_TITLE = 'eSSL Device';
    /** Seeded only when missing: an Admin's choice is never overwritten */
    public const DEFAULT_SETTINGS = [
        'essl_device.day_start' => '00:00',
        'essl_device.punch_out_from' => '18:00',
    ];

    private Connection $connection;
    private SchemaHelper $schemaHelper;

    public function __construct(Connection $connection)
    {
        $this->connection = $connection;
        $this->schemaHelper = new SchemaHelper($connection);
    }

    /**
     * @return string[] warnings for the operator
     */
    public function apply(): array
    {
        $warnings = [];
        AttendanceSourcesSchemaUpdate::insertSource($this->connection, self::SOURCE_KEY, self::MODULE_NAME, true);
        // Notes only tell the device's records apart before sources are recorded: once the module exists
        // (added last, so the step ran through), a re-run must not read notes of later records
        if (!$this->moduleExists()) {
            $this->backfill();
        }
        $this->createPresenceTable();
        $this->applyApiPermission();
        $this->seedSettings();
        $this->seedSettingsPage();
        if (!$this->configExists(self::CONFIG_CLIENT_IDS)) {
            // By client_id, else by name (a client created in Admin gets a generated client_id)
            $clientId = $this->connection->fetchOne(
                'SELECT id FROM ohrm_oauth2_client WHERE client_id = :key OR name = :key
                 ORDER BY client_id = :key DESC, id LIMIT 1',
                ['key' => self::DEFAULT_CLIENT_ID]
            );
            $ids = $clientId === false ? [] : [(int)$clientId];
            if ($clientId === false) {
                $warnings[] = sprintf(
                    'OAuth client `%s` not found: no client may import punches until one is added with orangehrm:essl-device:clients --add',
                    self::DEFAULT_CLIENT_ID
                );
            }
            $this->connection->insert('hs_hr_config', ['name' => self::CONFIG_CLIENT_IDS, 'value' => json_encode($ids)]);
        }
        $this->insertModule();
        return $warnings;
    }

    /**
     * Records the device punched before sources existed, told by their notes: punch in `essl` when its note is
     * the device note; punch out `essl` when its note is the device note (a web record the device closed), or
     * when the record is a device record and its punch out has no note (the device never wrote one). Only those
     * records get a row: no row already reads `unknown`. Then heals rows that read `unknown` but match.
     */
    private function backfill(): void
    {
        $params = ['note' => self::DEVICE_NOTE, 'essl' => $this->getSourceId(self::SOURCE_KEY), 'unknown' => $this->getSourceId('unknown')];
        $inRule = 'record.punch_in_note = :note';
        $outRule = 'record.punch_out_utc_time IS NOT NULL AND (record.punch_out_note = :note'
            . " OR (record.punch_in_note = :note AND (record.punch_out_note IS NULL OR record.punch_out_note = '')))";

        $this->connection->executeStatement(
            "INSERT INTO ohrm_attendance_record_source (attendance_record_id, punch_in_source_id, punch_out_source_id)
             SELECT record.id,
                 IF($inRule, :essl, :unknown),
                 CASE WHEN $outRule THEN :essl WHEN record.punch_out_utc_time IS NULL THEN NULL ELSE :unknown END
             FROM ohrm_attendance_record record
             WHERE (record.punch_in_note = :note OR record.punch_out_note = :note)
                 AND NOT EXISTS (SELECT 1 FROM ohrm_attendance_record_source recordSource
                     WHERE recordSource.attendance_record_id = record.id)",
            $params
        );
        $this->connection->executeStatement(
            "UPDATE ohrm_attendance_record_source recordSource
             JOIN ohrm_attendance_record record ON record.id = recordSource.attendance_record_id
             SET recordSource.punch_in_source_id = :essl
             WHERE recordSource.punch_in_source_id = :unknown AND $inRule",
            $params
        );
        $this->connection->executeStatement(
            "UPDATE ohrm_attendance_record_source recordSource
             JOIN ohrm_attendance_record record ON record.id = recordSource.attendance_record_id
             SET recordSource.punch_out_source_id = :essl
             WHERE (recordSource.punch_out_source_id = :unknown OR recordSource.punch_out_source_id IS NULL)
                 AND $outRule",
            $params
        );
    }

    /**
     * The first and last device punch of each employee's work day, whatever the day's attendance record says.
     * Created before the module, so no import can run without it. Foreign keys are checked by name, so a run
     * that failed after creating the table still adds them.
     */
    private function createPresenceTable(): void
    {
        if (!$this->schemaHelper->tableExists([self::PRESENCE_TABLE])) {
            $table = $this->schemaHelper->createTable(self::PRESENCE_TABLE)
                ->addColumn('id', Types::INTEGER, ['Autoincrement' => true])
                ->addColumn('emp_number', Types::INTEGER)
                ->addColumn('source_id', Types::INTEGER)
                ->addColumn('work_date', Types::DATE_MUTABLE)
                ->addColumn('first_utc', Types::DATETIME_MUTABLE)
                ->addColumn('last_utc', Types::DATETIME_MUTABLE)
                ->addColumn('first_user_time', Types::DATETIME_MUTABLE)
                ->addColumn('last_user_time', Types::DATETIME_MUTABLE)
                ->addColumn('timezone_offset', Types::STRING, ['Length' => 8])
                ->addColumn('timezone_name', Types::STRING, ['Length' => 64])
                ->addColumn('updated_at', Types::DATETIME_MUTABLE)
                ->setPrimaryKey(['id']);
            $table->addUniqueIndex(['emp_number', 'source_id', 'work_date'], 'essl_presence_emp_source_date');
            $table->addIndex(['work_date'], 'essl_presence_work_date');
            $table->create();
        }
        $existing = [];
        foreach ($this->schemaHelper->getSchemaManager()->listTableForeignKeys(self::PRESENCE_TABLE) as $foreignKey) {
            $existing[strtolower($foreignKey->getName())] = true;
        }
        $foreignKeys = [
            new ForeignKeyConstraint(['emp_number'], 'hs_hr_employee', ['emp_number'], 'essl_presence_emp_number', ['onDelete' => 'CASCADE']),
            new ForeignKeyConstraint(['source_id'], 'ohrm_attendance_source', ['id'], 'essl_presence_source_id'),
        ];
        foreach ($foreignKeys as $foreignKey) {
            if (!isset($existing[strtolower($foreignKey->getName())])) {
                $this->schemaHelper->addForeignKey(self::PRESENCE_TABLE, $foreignKey);
            }
        }
    }

    /**
     * API permissions are keyed by class name: rename it, or add the data group on a fresh database
     */
    private function applyApiPermission(): void
    {
        $countByName = fn (string $name) => (int)$this->connection->fetchOne(
            'SELECT COUNT(*) FROM ohrm_api_permission WHERE api_name = ?',
            [$name]
        );
        if ($countByName(self::API_NAME) > 0) {
            return;
        }
        if ($countByName(self::OLD_API_NAME) > 0) {
            $this->connection->executeStatement(
                'UPDATE ohrm_api_permission SET api_name = :new WHERE api_name = :old',
                ['new' => self::API_NAME, 'old' => self::OLD_API_NAME]
            );
            return;
        }
        if ($this->connection->fetchOne('SELECT id FROM ohrm_data_group WHERE name = ?', [self::API_DATA_GROUP]) === false) {
            (new DataGroupHelper($this->connection))->insertApiPermissions(__DIR__ . '/permission/api.yaml');
        }
    }

    private function seedSettings(): void
    {
        foreach (self::DEFAULT_SETTINGS as $name => $value) {
            if (!$this->configExists($name)) {
                $this->connection->insert('hs_hr_config', ['name' => $name, 'value' => $value]);
            }
        }
    }

    /**
     * The settings page, Admin > Configuration > eSSL Device: its API permission (Admin only), screen, menu item and
     * lang strings. Each is checked on its own. The screen belongs to the admin module, so it stays reachable while
     * the eSSL module is off.
     */
    private function seedSettingsPage(): void
    {
        $dataGroupHelper = new DataGroupHelper($this->connection);
        if ($this->connection->fetchOne('SELECT id FROM ohrm_data_group WHERE name = ?', [self::SETTINGS_API_DATA_GROUP]) === false) {
            $dataGroupHelper->insertApiPermissions(__DIR__ . '/permission/settings-api.yaml');
        }
        if ($this->findSettingsScreenId() === false) {
            $dataGroupHelper->insertScreenPermissions(__DIR__ . '/permission/screen.yaml');
        }
        $adminMenuId = $this->connection->fetchOne("SELECT id FROM ohrm_menu_item WHERE menu_title = 'Admin' AND level = 1 AND parent_id IS NULL");
        $configurationMenuId = $adminMenuId === false ? false : $this->connection->fetchOne(
            "SELECT id FROM ohrm_menu_item WHERE menu_title = 'Configuration' AND level = 2 AND parent_id = ?",
            [$adminMenuId]
        );
        if ($configurationMenuId === false) {
            throw new RuntimeException('Menu item Admin > Configuration not found');
        }
        $screenId = $this->findSettingsScreenId();
        if ($this->connection->fetchOne('SELECT id FROM ohrm_menu_item WHERE screen_id = ?', [$screenId]) === false) {
            $maxOrder = $this->connection->fetchOne('SELECT MAX(order_hint) FROM ohrm_menu_item WHERE parent_id = ?', [$configurationMenuId]);
            $this->connection->insert('ohrm_menu_item', [
                'menu_title' => self::SETTINGS_MENU_TITLE,
                'screen_id' => $screenId,
                'parent_id' => $configurationMenuId,
                'level' => 3,
                'order_hint' => (int)$maxOrder + 100,
                'status' => 1,
            ]);
        }
        // The page's strings sit with the source labels, in the attendance group
        (new LangStringHelper($this->connection))->insertOrUpdateLangStrings(
            dirname(__DIR__) . '/AttendanceSources',
            'attendance'
        );
    }

    /**
     * @return int|string|false
     */
    private function findSettingsScreenId()
    {
        return $this->connection->fetchOne(
            "SELECT screen.id FROM ohrm_screen screen JOIN ohrm_module module ON module.id = screen.module_id
             WHERE module.name = 'admin' AND screen.action_url = ?",
            [self::SETTINGS_SCREEN_URL]
        );
    }

    private function moduleExists(): bool
    {
        return $this->connection->fetchOne('SELECT id FROM ohrm_module WHERE name = ?', [self::MODULE_NAME]) !== false;
    }

    private function insertModule(): void
    {
        if ($this->moduleExists()) {
            return;
        }
        // Added switched off: imports start when an admin switches the module on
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

    private function getSourceId(string $key): int
    {
        return (int)$this->connection->fetchOne('SELECT id FROM ohrm_attendance_source WHERE source_key = ?', [$key]);
    }

    private function configExists(string $name): bool
    {
        return $this->connection->fetchOne('SELECT name FROM hs_hr_config WHERE name = ?', [$name]) !== false;
    }
}
