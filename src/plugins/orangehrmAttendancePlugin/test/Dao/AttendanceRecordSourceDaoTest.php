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

namespace OrangeHRM\Tests\Attendance\Dao;

use OrangeHRM\Attendance\Dao\AttendanceRecordSourceDao;
use OrangeHRM\Config\Config;
use OrangeHRM\Tests\Util\TestCase;
use OrangeHRM\Tests\Util\TestDataService;

/**
 * Fork patch (attendance sources)
 * @group Attendance
 * @group Dao
 */
class AttendanceRecordSourceDaoTest extends TestCase
{
    private AttendanceRecordSourceDao $dao;
    private int $web;
    private int $api;
    private int $unknown;

    protected function setUp(): void
    {
        TestDataService::populate(
            Config::get(Config::PLUGINS_DIR) . '/orangehrmAttendancePlugin/test/fixtures/AttendanceRecordSourceDao.yml'
        );
        $connection = $this->getEntityManager()->getConnection();
        $id = fn (string $key) => (int)$connection->fetchOne(
            'SELECT id FROM ohrm_attendance_source WHERE source_key = ?',
            [$key]
        );
        $this->web = $id('web');
        $this->api = $id('api');
        $this->unknown = $id('unknown');
        $this->dao = new AttendanceRecordSourceDao();
    }

    private function row(int $recordId): array
    {
        return $this->getEntityManager()->getConnection()->fetchAssociative(
            'SELECT * FROM ohrm_attendance_record_source WHERE attendance_record_id = ?',
            [$recordId]
        ) ?: [];
    }

    public function testNewRow(): void
    {
        $this->dao->apply(1, $this->web, null, null, null, false, false, $this->unknown);
        $row = $this->row(1);
        $this->assertEquals($this->web, $row['punch_in_source_id']);
        $this->assertNull($row['punch_out_source_id']);
        $this->assertNull($row['punch_in_edited_at']);
    }

    public function testUpsertKeepsPunchIn(): void
    {
        $this->dao->apply(2, $this->web, null, null, null, false, false, $this->unknown);
        $this->dao->apply(2, null, $this->api, null, 9, false, false, $this->unknown);
        $row = $this->row(2);
        $this->assertEquals($this->web, $row['punch_in_source_id']);
        $this->assertEquals($this->api, $row['punch_out_source_id']);
        $this->assertEquals(9, $row['punch_out_client_id']);
        $this->assertNull($row['punch_in_client_id']);
    }

    public function testMissingRowGetsUnknownPunchIn(): void
    {
        $this->dao->apply(2, null, $this->web, null, null, false, false, $this->unknown);
        $this->assertEquals(['punchIn' => 'unknown', 'punchOut' => 'web'], $this->dao->getSourceKeys([2])[2]);
        $this->assertEquals($this->unknown, $this->row(2)['punch_in_source_id']);
    }

    public function testEditedFlags(): void
    {
        $this->dao->apply(2, $this->web, $this->web, null, null, false, false, $this->unknown);
        $this->dao->apply(2, null, null, null, null, false, true, $this->unknown);
        $row = $this->row(2);
        $this->assertNull($row['punch_in_edited_at']);
        $this->assertNotNull($row['punch_out_edited_at']);
        $this->assertEquals($this->web, $row['punch_out_source_id']);
    }

    public function testNothingToApplyWritesNoRow(): void
    {
        $this->dao->apply(1, null, null, null, null, false, false, $this->unknown);
        $this->assertEquals([], $this->row(1));
    }

    public function testReadRules(): void
    {
        // 1: no row, punched in; 2: no row, punched out; 3: row without punch-out source but punched out
        $this->dao->apply(3, $this->web, null, null, null, false, false, $this->unknown);
        $this->assertEquals(
            [
                1 => ['punchIn' => 'unknown', 'punchOut' => null],
                2 => ['punchIn' => 'unknown', 'punchOut' => 'unknown'],
                3 => ['punchIn' => 'web', 'punchOut' => 'unknown'],
            ],
            $this->dao->getSourceKeys([1, 2, 3])
        );
        $this->assertEquals([], $this->dao->getSourceKeys([]));
    }
}
