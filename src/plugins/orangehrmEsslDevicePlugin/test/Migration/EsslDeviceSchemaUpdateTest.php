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

namespace OrangeHRM\Tests\EsslDevice\Migration;

use OrangeHRM\Attendance\Dao\AttendanceRecordSourceDao;
use OrangeHRM\Config\Config;
use OrangeHRM\Installer\Migration\Fork\AttendanceSources\SchemaUpdate as AttendanceSourcesSchemaUpdate;
use OrangeHRM\Installer\Migration\Fork\EsslDevice\SchemaUpdate;
use OrangeHRM\Tests\Util\TestCase;
use OrangeHRM\Tests\Util\TestDataService;

/**
 * Fork patch (eSSL device)
 * @group EsslDevice
 */
class EsslDeviceSchemaUpdateTest extends TestCase
{
    protected function setUp(): void
    {
        TestDataService::populate(
            Config::get(Config::PLUGINS_DIR) . '/orangehrmEsslDevicePlugin/test/fixtures/EsslDeviceSchema.yaml'
        );
        // Other suites' fixtures truncate the core rows the step builds on (roles, modules, screens, menu items, data groups)
        $coreFixtures = Config::get(Config::TEST_DIR) . '/phpunit/fixtures/';
        TestDataService::populate($coreFixtures . 'MenuItem.yaml', true);
        TestDataService::populate($coreFixtures . 'DataGroupPermission.yaml', true);
        if ($this->getConnection()->fetchOne("SELECT id FROM ohrm_user_role WHERE name = 'Admin'") === false) {
            $this->getConnection()->insert('ohrm_user_role', ['name' => 'Admin', 'display_name' => 'Admin', 'is_assignable' => 1, 'is_predefined' => 1]);
        }
        // Left over from an earlier run whose data groups were just truncated
        $this->getConnection()->executeStatement('DELETE FROM ohrm_api_permission WHERE api_name LIKE ?', ['OrangeHRM\\\\EsslDevice\\\\%']);
        $connection = $this->getConnection();
        $connection->executeStatement("DELETE FROM ohrm_attendance_source WHERE source_key = 'essl'");
        $connection->executeStatement("DELETE FROM ohrm_module WHERE name = 'essl_device'");
        $connection->executeStatement("DELETE FROM ohrm_attendance_source_status_log WHERE source_key = 'essl'");
        $connection->executeStatement("DELETE FROM hs_hr_config WHERE name LIKE 'essl_device.%'");
        $connection->executeStatement("DELETE FROM ohrm_oauth2_client WHERE client_id = 'essl-sync' OR name = 'essl-sync'");
        // Other suites' fixtures may empty ohrm_module; the API permission belongs to the attendance module
        if ($connection->fetchOne("SELECT id FROM ohrm_module WHERE name = 'attendance'") === false) {
            $connection->insert('ohrm_module', ['name' => 'attendance', 'status' => 1, 'display_name' => 'Time']);
        }
        foreach (AttendanceSourcesSchemaUpdate::BUILT_IN_SOURCES as $key) {
            AttendanceSourcesSchemaUpdate::insertSource($connection, $key, null, false);
        }
        // Written as unknown before the step (e.g. punched out on the web between two deploys)
        $connection->insert('ohrm_attendance_record_source', [
            'attendance_record_id' => 6,
            'punch_in_source_id' => $this->getSourceId('unknown'),
            'punch_out_source_id' => $this->getSourceId('unknown'),
        ]);
    }

    protected function tearDown(): void
    {
        $connection = $this->getConnection();
        $connection->executeStatement('DELETE FROM ohrm_attendance_record_source');
        $connection->executeStatement("DELETE FROM ohrm_attendance_source WHERE source_key = 'essl'");
        $connection->executeStatement("DELETE FROM ohrm_module WHERE name = 'essl_device'");
        $connection->executeStatement("DELETE FROM hs_hr_config WHERE name LIKE 'essl_device.%'");
        $connection->executeStatement("DELETE FROM ohrm_oauth2_client WHERE client_id = 'essl-sync' OR name = 'essl-sync'");
        // The settings page the step adds: leftover rows would collide with ids other suites reuse
        $connection->executeStatement("DELETE FROM ohrm_menu_item WHERE menu_title = 'eSSL Device' AND level = 3");
        $connection->executeStatement("DELETE FROM ohrm_screen WHERE action_url = 'viewEsslDeviceSettings'");
        $connection->executeStatement("DELETE FROM ohrm_api_permission WHERE api_name LIKE 'OrangeHRM\\\\\\\\EsslDevice\\\\\\\\%'");
        $connection->executeStatement("DELETE FROM ohrm_data_group WHERE name = 'apiv2_essl_device_settings'");
    }

    private function getConnection()
    {
        return $this->getEntityManager()->getConnection();
    }

    private function getSourceId(string $key): int
    {
        return (int)$this->getConnection()->fetchOne('SELECT id FROM ohrm_attendance_source WHERE source_key = ?', [$key]);
    }

    private function getSourceKeys(): array
    {
        return (new AttendanceRecordSourceDao())->getSourceKeys([1, 2, 3, 4, 5, 6]);
    }

    private function addEsslSyncClient(): int
    {
        $this->getConnection()->insert('ohrm_oauth2_client', [
            'name' => 'eSSL sync', 'client_id' => 'essl-sync', 'client_secret' => 'x', 'redirect_uri' => '',
            'is_confidential' => 1, 'enabled' => 1,
        ]);
        return (int)$this->getConnection()->lastInsertId();
    }

    public function testBackfillAndHeal(): void
    {
        (new SchemaUpdate($this->getConnection()))->apply();

        $this->assertEquals([
            1 => ['punchIn' => 'essl', 'punchOut' => 'essl'],
            2 => ['punchIn' => 'unknown', 'punchOut' => 'essl'],
            3 => ['punchIn' => 'unknown', 'punchOut' => 'unknown'],
            4 => ['punchIn' => 'essl', 'punchOut' => null],
            5 => ['punchIn' => 'essl', 'punchOut' => 'unknown'],
            6 => ['punchIn' => 'essl', 'punchOut' => 'essl'],
        ], $this->getSourceKeys());
        $this->assertFalse($this->getConnection()->fetchOne(
            'SELECT 1 FROM ohrm_attendance_record_source WHERE attendance_record_id = 3'
        ));
    }

    public function testRerunDoesNotReadNotesOfLaterRecords(): void
    {
        $connection = $this->getConnection();
        (new SchemaUpdate($connection))->apply();
        // After go-live: a record without a row (e.g. written by another system) with the device note,
        // and a device record whose punch out was written with no source
        $connection->executeStatement('DELETE FROM ohrm_attendance_record_source WHERE attendance_record_id = 4');
        $connection->executeStatement('UPDATE ohrm_attendance_record_source SET punch_out_source_id = NULL WHERE attendance_record_id = 1');
        (new SchemaUpdate($connection))->apply();

        $keys = $this->getSourceKeys();
        $this->assertEquals(['punchIn' => 'unknown', 'punchOut' => null], $keys[4]);
        $this->assertEquals(['punchIn' => 'essl', 'punchOut' => 'unknown'], $keys[1]);
    }

    public function testApplyIsIdempotent(): void
    {
        $this->addEsslSyncClient();
        (new SchemaUpdate($this->getConnection()))->apply();
        $keys = $this->getSourceKeys();
        $this->assertSame([], (new SchemaUpdate($this->getConnection()))->apply());

        $this->assertEquals($keys, $this->getSourceKeys());
        $this->assertEquals(1, $this->getConnection()->fetchOne("SELECT COUNT(*) FROM ohrm_attendance_source WHERE source_key = 'essl'"));
        $this->assertEquals(1, $this->getConnection()->fetchOne("SELECT COUNT(*) FROM ohrm_module WHERE name = 'essl_device'"));
        $this->assertEquals(1, $this->getConnection()->fetchOne("SELECT COUNT(*) FROM ohrm_attendance_source_status_log WHERE source_key = 'essl'"));
    }

    public function testPresenceTableIsCreatedOnceWithKeysAndUniqueIndex(): void
    {
        $connection = $this->getConnection();
        $connection->executeStatement('DROP TABLE IF EXISTS ohrm_attendance_device_presence');
        (new SchemaUpdate($connection))->apply();
        (new SchemaUpdate($connection))->apply();

        $schemaManager = $connection->createSchemaManager();
        $foreignKeys = array_map(
            fn ($fk) => [$fk->getLocalColumns(), $fk->getForeignTableName(), $fk->getOption('onDelete')],
            array_values($schemaManager->listTableForeignKeys('ohrm_attendance_device_presence'))
        );
        $this->assertCount(2, $foreignKeys);
        $this->assertContains([['emp_number'], 'hs_hr_employee', 'CASCADE'], $foreignKeys);
        $this->assertContains(['source_id'], array_column($foreignKeys, 0));
        $this->assertContains('ohrm_attendance_source', array_column($foreignKeys, 1));
        $unique = array_values(array_filter(
            $schemaManager->listTableIndexes('ohrm_attendance_device_presence'),
            fn ($index) => $index->isUnique() && !$index->isPrimary()
        ));
        $this->assertCount(1, $unique);
        $this->assertSame(['emp_number', 'source_id', 'work_date'], $unique[0]->getColumns());
        $columns = array_keys($schemaManager->listTableColumns('ohrm_attendance_device_presence'));
        foreach (['first_utc', 'last_utc', 'first_user_time', 'last_user_time', 'timezone_offset', 'timezone_name', 'updated_at'] as $column) {
            $this->assertContains($column, $columns);
        }
    }

    public function testSourceIsOfficePresenceOfTheModule(): void
    {
        (new SchemaUpdate($this->getConnection()))->apply();

        $this->assertEquals(
            ['module_name' => 'essl_device', 'office_presence' => 1],
            $this->getConnection()->fetchAssociative("SELECT module_name, office_presence FROM ohrm_attendance_source WHERE source_key = 'essl'")
        );
    }

    public function testClientIdsFromClientNamedEsslSync(): void
    {
        // Production's client: named essl-sync, with a generated client_id
        $this->getConnection()->insert('ohrm_oauth2_client', [
            'name' => 'essl-sync', 'client_id' => '1c1df1b568ff52ac8a1d23c9f6f215ab', 'client_secret' => 'x',
            'redirect_uri' => '', 'is_confidential' => 1, 'enabled' => 1,
        ]);
        $id = (int)$this->getConnection()->lastInsertId();
        $this->assertSame([], (new SchemaUpdate($this->getConnection()))->apply());

        $this->assertEquals(json_encode([$id]), $this->getConnection()->fetchOne(
            "SELECT value FROM hs_hr_config WHERE name = 'essl_device.oauth_client_ids'"
        ));
    }

    public function testClientIdsFromEsslSync(): void
    {
        $id = $this->addEsslSyncClient();
        $this->assertSame([], (new SchemaUpdate($this->getConnection()))->apply());

        $this->assertEquals(json_encode([$id]), $this->getConnection()->fetchOne(
            "SELECT value FROM hs_hr_config WHERE name = 'essl_device.oauth_client_ids'"
        ));
    }

    public function testNoEsslSyncClientWarns(): void
    {
        $warnings = (new SchemaUpdate($this->getConnection()))->apply();

        $this->assertCount(1, $warnings);
        $this->assertStringContainsString('essl-sync', $warnings[0]);
        $this->assertEquals('[]', $this->getConnection()->fetchOne(
            "SELECT value FROM hs_hr_config WHERE name = 'essl_device.oauth_client_ids'"
        ));
    }

    public function testClientIdsSetOnce(): void
    {
        $this->getConnection()->insert('hs_hr_config', ['name' => 'essl_device.oauth_client_ids', 'value' => '[5,6]']);
        $this->addEsslSyncClient();
        (new SchemaUpdate($this->getConnection()))->apply();

        $this->assertEquals('[5,6]', $this->getConnection()->fetchOne(
            "SELECT value FROM hs_hr_config WHERE name = 'essl_device.oauth_client_ids'"
        ));
    }

    public function testModuleAddedSwitchedOffAndLogged(): void
    {
        // Device records exist, but imports stay off until an admin switches the module on
        (new SchemaUpdate($this->getConnection()))->apply();

        $this->assertEquals(
            ['status' => 0, 'display_name' => 'eSSL Device'],
            $this->getConnection()->fetchAssociative("SELECT status, display_name FROM ohrm_module WHERE name = 'essl_device'")
        );
        $this->assertEquals(0, $this->getConnection()->fetchOne(
            "SELECT enabled FROM ohrm_attendance_source_status_log WHERE source_key = 'essl'"
        ));
    }

    public function testExistingModuleUntouched(): void
    {
        $this->getConnection()->insert('ohrm_module', ['name' => 'essl_device', 'status' => 1, 'display_name' => 'eSSL Device']);
        (new SchemaUpdate($this->getConnection()))->apply();

        $this->assertEquals(1, $this->getConnection()->fetchOne("SELECT status FROM ohrm_module WHERE name = 'essl_device'"));
        $this->assertFalse($this->getConnection()->fetchOne(
            "SELECT 1 FROM ohrm_attendance_source_status_log WHERE source_key = 'essl'"
        ));
    }

    public function testPermissionRenamedToTheNewClass(): void
    {
        $connection = $this->getConnection();
        // As left by the old Fork/AttendanceDeviceImport step
        $connection->executeStatement('DELETE FROM ohrm_api_permission WHERE api_name IN (?, ?)', [SchemaUpdate::OLD_API_NAME, SchemaUpdate::API_NAME]);
        $connection->executeStatement("DELETE FROM ohrm_data_group WHERE name = 'apiv2_attendance_device_import'");
        $connection->insert('ohrm_data_group', ['name' => 'apiv2_attendance_device_import', 'description' => 'API-v2 Attendance - Device Import', 'can_read' => 0, 'can_create' => 1, 'can_update' => 0, 'can_delete' => 0]);
        $dataGroupId = $connection->fetchOne("SELECT id FROM ohrm_data_group WHERE name = 'apiv2_attendance_device_import'");
        $connection->insert('ohrm_api_permission', [
            'api_name' => SchemaUpdate::OLD_API_NAME,
            'module_id' => $connection->fetchOne("SELECT id FROM ohrm_module WHERE name = 'attendance'"),
            'data_group_id' => $dataGroupId,
        ]);
        (new SchemaUpdate($connection))->apply();

        $this->assertEquals(0, $connection->fetchOne('SELECT COUNT(*) FROM ohrm_api_permission WHERE api_name = ?', [SchemaUpdate::OLD_API_NAME]));
        $this->assertEquals(1, $connection->fetchOne('SELECT COUNT(*) FROM ohrm_api_permission WHERE api_name = ?', [SchemaUpdate::API_NAME]));
    }

    public function testPermissionAlreadyRenamedIsLeftAlone(): void
    {
        $connection = $this->getConnection();
        (new SchemaUpdate($connection))->apply();
        $connection->executeStatement("DELETE FROM ohrm_data_group WHERE name = 'apiv2_attendance_device_import' AND id NOT IN (SELECT data_group_id FROM ohrm_api_permission)");
        (new SchemaUpdate($connection))->apply();

        $this->assertEquals(1, $connection->fetchOne('SELECT COUNT(*) FROM ohrm_api_permission WHERE api_name = ?', [SchemaUpdate::API_NAME]));
    }

    public function testPermissionInsertedOnAFreshDatabase(): void
    {
        $connection = $this->getConnection();
        $connection->executeStatement(
            "DELETE permission FROM ohrm_user_role_data_group permission
             JOIN ohrm_data_group dataGroup ON dataGroup.id = permission.data_group_id
             WHERE dataGroup.name = 'apiv2_attendance_device_import'"
        );
        $connection->executeStatement(
            "DELETE apiPermission FROM ohrm_api_permission apiPermission
             JOIN ohrm_data_group dataGroup ON dataGroup.id = apiPermission.data_group_id
             WHERE dataGroup.name = 'apiv2_attendance_device_import'"
        );
        $connection->executeStatement('DELETE FROM ohrm_api_permission WHERE api_name IN (?, ?)', [SchemaUpdate::OLD_API_NAME, SchemaUpdate::API_NAME]);
        $connection->executeStatement("DELETE FROM ohrm_data_group WHERE name = 'apiv2_attendance_device_import'");
        if ($connection->fetchOne("SELECT id FROM ohrm_user_role WHERE name = 'Admin'") === false) {
            $connection->insert('ohrm_user_role', ['name' => 'Admin', 'display_name' => 'Admin', 'is_assignable' => 1, 'is_predefined' => 1]);
        }
        (new SchemaUpdate($connection))->apply();

        $this->assertEquals(1, $connection->fetchOne('SELECT COUNT(*) FROM ohrm_api_permission WHERE api_name = ?', [SchemaUpdate::API_NAME]));
        $this->assertEquals(['create' => 1, 'read' => 0], $connection->fetchAssociative(
            "SELECT permission.can_create AS `create`, permission.can_read AS `read` FROM ohrm_user_role_data_group permission
             JOIN ohrm_data_group dataGroup ON dataGroup.id = permission.data_group_id
             JOIN ohrm_user_role role ON role.id = permission.user_role_id
             WHERE dataGroup.name = 'apiv2_attendance_device_import' AND role.name = 'Admin'"
        ));
    }

    private function getConfig(string $name)
    {
        return $this->getConnection()->fetchOne('SELECT value FROM hs_hr_config WHERE name = ?', [$name]);
    }

    public function testSettingsSeededWithDefaults(): void
    {
        (new SchemaUpdate($this->getConnection()))->apply();

        $this->assertSame('00:00', $this->getConfig('essl_device.day_start'));
        $this->assertSame('18:00', $this->getConfig('essl_device.punch_out_from'));
        $this->assertFalse($this->getConfig('essl_device.last_import_at'));
    }

    public function testSettingsAlreadyThereAreKept(): void
    {
        $this->getConnection()->insert('hs_hr_config', ['name' => 'essl_device.day_start', 'value' => '06:00']);
        (new SchemaUpdate($this->getConnection()))->apply();
        (new SchemaUpdate($this->getConnection()))->apply();

        $this->assertSame('06:00', $this->getConfig('essl_device.day_start'));
        $this->assertSame('18:00', $this->getConfig('essl_device.punch_out_from'));
        $this->assertEquals(1, $this->getConnection()->fetchOne("SELECT COUNT(*) FROM hs_hr_config WHERE name = 'essl_device.punch_out_from'"));
    }

    public function testSettingsPageIsAdminOnlyAndInTheConfigurationMenuOnce(): void
    {
        $connection = $this->getConnection();
        (new SchemaUpdate($connection))->apply();
        (new SchemaUpdate($connection))->apply();

        $this->assertEquals(1, $connection->fetchOne(
            "SELECT COUNT(*) FROM ohrm_screen screen JOIN ohrm_module module ON module.id = screen.module_id
             WHERE module.name = 'admin' AND screen.action_url = 'viewEsslDeviceSettings'"
        ));
        $this->assertEquals(['Admin'], $connection->fetchFirstColumn(
            "SELECT role.name FROM ohrm_user_role_screen permission
             JOIN ohrm_screen screen ON screen.id = permission.screen_id
             JOIN ohrm_user_role role ON role.id = permission.user_role_id
             WHERE screen.action_url = 'viewEsslDeviceSettings' AND permission.can_read = 1"
        ));
        $this->assertEquals(1, $connection->fetchOne(
            "SELECT COUNT(*) FROM ohrm_menu_item item
             JOIN ohrm_menu_item configuration ON configuration.id = item.parent_id
             JOIN ohrm_menu_item admin ON admin.id = configuration.parent_id
             JOIN ohrm_screen screen ON screen.id = item.screen_id
             WHERE item.menu_title = 'eSSL Device' AND configuration.menu_title = 'Configuration'
                 AND admin.menu_title = 'Admin' AND admin.level = 1 AND screen.action_url = 'viewEsslDeviceSettings'"
        ));
    }

    public function testSettingsApiPermissionIsAdminOnly(): void
    {
        $connection = $this->getConnection();
        (new SchemaUpdate($connection))->apply();
        (new SchemaUpdate($connection))->apply();

        $this->assertEquals(1, $connection->fetchOne(
            'SELECT COUNT(*) FROM ohrm_api_permission WHERE api_name = ?',
            ['OrangeHRM\\EsslDevice\\Api\\EsslDeviceSettingsAPI']
        ));
        $rows = $connection->fetchAllAssociative(
            "SELECT role.name AS role, permission.can_read AS r, permission.can_update AS u, permission.can_create AS c, permission.can_delete AS d
             FROM ohrm_user_role_data_group permission
             JOIN ohrm_data_group dataGroup ON dataGroup.id = permission.data_group_id
             JOIN ohrm_user_role role ON role.id = permission.user_role_id
             WHERE dataGroup.name = 'apiv2_essl_device_settings'"
        );
        $this->assertEquals([['role' => 'Admin', 'r' => 1, 'u' => 1, 'c' => 0, 'd' => 0]], $rows);
    }

    public function testSettingsLangStringsExist(): void
    {
        (new SchemaUpdate($this->getConnection()))->apply();

        $this->assertEquals(1, $this->getConnection()->fetchOne(
            "SELECT COUNT(*) FROM ohrm_i18n_lang_string WHERE unit_id = 'essl_day_start'"
        ));
    }
}
