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

namespace OrangeHRM\Tests\Attendance\Service;

use OrangeHRM\Attendance\Service\AttendanceQueryService;
use OrangeHRM\Config\Config;
use OrangeHRM\Installer\Migration\Fork\AttendanceSources\SchemaUpdate;
use OrangeHRM\Tests\Util\TestCase;
use OrangeHRM\Tests\Util\TestDataService;

/**
 * Fork patch (attendance sources): employees seen through given sources, e.g. WFO's office presence
 * @group Attendance
 * @group Service
 */
class AttendanceQueryServiceSourcesTest extends TestCase
{
    protected function setUp(): void
    {
        TestDataService::populate(
            Config::get(Config::PLUGINS_DIR) . '/orangehrmAttendancePlugin/test/fixtures/AttendanceQueryServiceSources.yml'
        );
        $connection = $this->getEntityManager()->getConnection();
        foreach (SchemaUpdate::BUILT_IN_SOURCES as $key) {
            SchemaUpdate::insertSource($connection, $key, null, false);
        }
        SchemaUpdate::insertSource($connection, 'essl', 'essl_device', true);
        SchemaUpdate::insertSource($connection, 'teams', 'teams_bot', false);
        $id = fn (string $key) => (int)$connection->fetchOne(
            'SELECT id FROM ohrm_attendance_source WHERE source_key = ?',
            [$key]
        );
        $rows = [
            // record => [in, out, punch_in_edited_at]
            1 => ['essl', null, null],
            2 => ['web', 'essl', null],
            3 => ['web', 'web', null],
            // record 4 (employee 4): no row
            5 => ['unknown', 'unknown', null],
            6 => ['essl', null, '2026-12-10 05:00:00'],
            7 => ['web', 'essl', null],
            8 => ['essl', null, null],
            9 => ['essl', null, null],
            10 => ['web', null, null],
        ];
        foreach ($rows as $recordId => [$in, $out, $editedAt]) {
            $connection->insert('ohrm_attendance_record_source', [
                'attendance_record_id' => $recordId,
                'punch_in_source_id' => $id($in),
                'punch_out_source_id' => $out === null ? null : $id($out),
                'punch_in_edited_at' => $editedAt,
            ]);
        }
    }

    protected function tearDown(): void
    {
        $this->getEntityManager()->getConnection()->executeStatement('DELETE FROM ohrm_attendance_record_source');
    }

    public function testEmpNumbersWithRecordsFromSources(): void
    {
        $service = new AttendanceQueryService();
        $this->assertEquals([1, 2, 6], $this->sorted($service->getEmpNumbersWithRecordsFromSources(['essl'])));
        $this->assertEquals([], $service->getEmpNumbersWithRecordsFromSources(['teams']));
        $this->assertEquals([], $service->getEmpNumbersWithRecordsFromSources([]));
        $this->assertEquals([], $service->getEmpNumbersWithRecordsFromSources(['nothing']));
    }

    public function testModuleStatusDoesNotMatter(): void
    {
        $connection = $this->getEntityManager()->getConnection();
        // Update in place: other suites' fixtures may leave rows pointing at this module
        if ($connection->update('ohrm_module', ['status' => 0], ['name' => 'essl_device']) === 0
            && $connection->fetchOne("SELECT id FROM ohrm_module WHERE name = 'essl_device'") === false) {
            $connection->insert('ohrm_module', ['name' => 'essl_device', 'status' => 0, 'display_name' => 'eSSL Device']);
        }

        $this->assertEquals(
            [1, 2, 6],
            $this->sorted((new AttendanceQueryService())->getEmpNumbersWithRecordsFromSources(['essl']))
        );
    }

    public function testRecordsFromSourcesInRange(): void
    {
        $records = (new AttendanceQueryService())->getRecordsFromSources(
            ['essl'],
            [1, 2],
            '2026-12-02 00:00:00',
            '2026-12-04 08:00:00'
        );

        // record 1 is before the range, 9 starts at its (exclusive) end, 10 belongs to another employee
        $this->assertSame([7, 8], array_map(fn ($record) => $record->getId(), $records));
        $this->assertSame([1, 2], array_map(fn ($record) => $record->getEmpNumber(), $records));
        // any source: the web punch-in is returned too, so the caller can tell web-only days
        $this->assertSame(['web', 'essl'], [$records[0]->getInSource(), $records[0]->getOutSource()]);
        $this->assertSame(['essl', null], [$records[1]->getInSource(), $records[1]->getOutSource()]);
        $this->assertSame('2026-12-04 07:30:00', $records[1]->getPunchInUserTime()->format('Y-m-d H:i:s'));
        $this->assertSame([], (new AttendanceQueryService())->getRecordsFromSources(['essl'], [], '2026-12-01', '2026-12-31'));
    }

    private function sorted(array $values): array
    {
        sort($values);
        return $values;
    }
}
