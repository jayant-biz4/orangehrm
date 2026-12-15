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

namespace OrangeHRM\Tests\Attendance\Migration;

use OrangeHRM\Attendance\Dao\AttendanceDao;
use OrangeHRM\Config\Config;
use OrangeHRM\Installer\Migration\Fork\AttendanceSources\SchemaUpdate;
use OrangeHRM\Tests\Util\TestCase;
use OrangeHRM\Tests\Util\TestDataService;

/**
 * Fork patch (attendance sources)
 * @group Attendance
 * @group Migration
 */
class AttendanceSourcesSchemaUpdateTest extends TestCase
{
    protected function setUp(): void
    {
        TestDataService::populate(
            Config::get(Config::PLUGINS_DIR) . '/orangehrmAttendancePlugin/test/fixtures/AttendanceSourcesSchema.yml'
        );
        // Other suites may empty the lang string groups the step writes to
        $connection = $this->getEntityManager()->getConnection();
        foreach (['attendance', 'admin'] as $group) {
            if ($connection->fetchOne('SELECT id FROM ohrm_i18n_group WHERE name = ?', [$group]) === false) {
                $connection->insert('ohrm_i18n_group', ['name' => $group, 'title' => ucfirst($group)]);
            }
        }
    }

    private function apply(): void
    {
        (new SchemaUpdate($this->getEntityManager()->getConnection()))->apply();
    }

    public function testApplyIsIdempotent(): void
    {
        $this->apply();
        $this->apply();
        $keys = $this->getEntityManager()->getConnection()
            ->fetchFirstColumn("SELECT source_key FROM ohrm_attendance_source WHERE module_name IS NULL ORDER BY id");
        $this->assertEquals(SchemaUpdate::BUILT_IN_SOURCES, $keys);
    }

    public function testRecordIdColumnIsBigint(): void
    {
        $this->apply();
        $type = $this->getEntityManager()->getConnection()->fetchOne(
            "SELECT DATA_TYPE FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ohrm_attendance_record_source'
             AND COLUMN_NAME = 'attendance_record_id'"
        );
        $this->assertEquals('bigint', $type);
    }

    public function testCascadeOnDqlBulkDelete(): void
    {
        $this->apply();
        $connection = $this->getEntityManager()->getConnection();
        $webId = $connection->fetchOne("SELECT id FROM ohrm_attendance_source WHERE source_key = 'web'");
        $connection->insert('ohrm_attendance_record_source', [
            'attendance_record_id' => 1,
            'punch_in_source_id' => $webId,
        ]);

        (new AttendanceDao())->deleteAttendanceRecords([1]);

        $this->assertEquals(
            0,
            $connection->fetchOne('SELECT COUNT(*) FROM ohrm_attendance_record_source WHERE attendance_record_id = 1')
        );
    }

    public function testRecordedSinceSetOnce(): void
    {
        $connection = $this->getEntityManager()->getConnection();
        $connection->delete('hs_hr_config', ['name' => SchemaUpdate::CONFIG_RECORDED_SINCE]);
        $connection->insert('hs_hr_config', ['name' => SchemaUpdate::CONFIG_RECORDED_SINCE, 'value' => '2026-01-01']);
        $this->apply();
        $this->assertEquals(
            '2026-01-01',
            $connection->fetchOne('SELECT value FROM hs_hr_config WHERE name = ?', [SchemaUpdate::CONFIG_RECORDED_SINCE])
        );
    }
}
