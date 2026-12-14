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
use OrangeHRM\Installer\Migration\Fork\AttendanceSources\SchemaUpdate as AttendanceSourcesSchemaUpdate;
use OrangeHRM\Installer\Util\V1\DataGroupHelper;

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

    private Connection $connection;

    public function __construct(Connection $connection)
    {
        $this->connection = $connection;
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
        $this->applyApiPermission();
        if (!$this->configExists(self::CONFIG_CLIENT_IDS)) {
            $clientId = $this->connection->fetchOne(
                'SELECT id FROM ohrm_oauth2_client WHERE client_id = ?',
                [self::DEFAULT_CLIENT_ID]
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

    private function moduleExists(): bool
    {
        return $this->connection->fetchOne('SELECT id FROM ohrm_module WHERE name = ?', [self::MODULE_NAME]) !== false;
    }

    private function insertModule(): void
    {
        if ($this->moduleExists()) {
            return;
        }
        $esslId = $this->getSourceId(self::SOURCE_KEY);
        $enabled = $this->connection->fetchOne(
            'SELECT 1 FROM ohrm_attendance_record_source WHERE punch_in_source_id = :id OR punch_out_source_id = :id LIMIT 1',
            ['id' => $esslId]
        ) !== false;
        $this->connection->insert('ohrm_module', [
            'name' => self::MODULE_NAME,
            'status' => $enabled ? 1 : 0,
            'display_name' => self::MODULE_DISPLAY_NAME,
        ]);
        $this->connection->executeStatement(
            'INSERT INTO ohrm_attendance_source_status_log (source_key, enabled, changed_at) VALUES (?, ?, UTC_TIMESTAMP())',
            [self::SOURCE_KEY, $enabled ? 1 : 0]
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
