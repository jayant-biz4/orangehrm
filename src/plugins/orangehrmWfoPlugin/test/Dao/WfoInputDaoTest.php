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

namespace OrangeHRM\Tests\Wfo\Dao;

use Doctrine\DBAL\Connection;
use OrangeHRM\Attendance\Service\AttendanceSourceService;
use OrangeHRM\Config\Config;
use OrangeHRM\Framework\Services;
use OrangeHRM\Installer\Migration\Fork\AttendanceSources\SchemaUpdate;
use OrangeHRM\Leave\Service\HolidayService;
use OrangeHRM\Pim\Service\EmployeeService;
use OrangeHRM\Tests\Util\KernelTestCase;
use OrangeHRM\Tests\Util\TestDataService;
use OrangeHRM\Wfo\Dao\WfoInputDao;

/**
 * @group Wfo
 * @group Dao
 */
class WfoInputDaoTest extends KernelTestCase
{
    private WfoInputDao $dao;

    protected function setUp(): void
    {
        TestDataService::populate(
            Config::get(Config::PLUGINS_DIR) . '/orangehrmWfoPlugin/test/fixtures/WfoInputDao.yaml'
        );
        self::insertRecordSources($this->getEntityManager()->getConnection(), [
            1 => ['essl', null],
            2 => ['web', 'essl'],
            3 => ['essl', 'essl'],
            4 => ['web', 'essl'],
            5 => ['web', 'web'],
            6 => ['essl', null],
            7 => ['essl', null],
        ]);
        $this->dao = new WfoInputDao();
        $this->dao->setAttendanceSourceService($this->sourceServiceWithDayStarts());
    }

    protected function tearDown(): void
    {
        $this->getEntityManager()->getConnection()->executeStatement('DELETE FROM ohrm_attendance_device_presence');
        $this->getEntityManager()->getConnection()->executeStatement('DELETE FROM ohrm_attendance_record_source');
        parent::tearDown();
    }

    /**
     * @param array<int, array{string, ?string}> $rows record id => [punch-in source, punch-out source]
     */
    public static function insertRecordSources(Connection $connection, array $rows): void
    {
        foreach (SchemaUpdate::BUILT_IN_SOURCES as $key) {
            SchemaUpdate::insertSource($connection, $key, null, false);
        }
        SchemaUpdate::insertSource($connection, 'essl', 'essl_device', true);
        $id = fn (string $key) => (int)$connection->fetchOne(
            'SELECT id FROM ohrm_attendance_source WHERE source_key = ?',
            [$key]
        );
        $connection->executeStatement('DELETE FROM ohrm_attendance_record_source');
        foreach ($rows as $recordId => [$in, $out]) {
            $connection->insert('ohrm_attendance_record_source', [
                'attendance_record_id' => $recordId,
                'punch_in_source_id' => $id($in),
                'punch_out_source_id' => $out === null ? null : $id($out),
            ]);
        }
    }

    /**
     * eSSL's work day starts at 08:00, every other source's at midnight
     */
    private function sourceServiceWithDayStarts(): AttendanceSourceService
    {
        $service = $this->getMockBuilder(AttendanceSourceService::class)->onlyMethods(['getDayStart'])->getMock();
        $service->method('getDayStart')->willReturnCallback(fn (string $key) => $key === 'essl' ? '08:00' : '00:00');
        return $service;
    }

    public function testPresence(): void
    {
        $presence = $this->dao->getPresence([1, 2], '2027-01-04', '2027-01-31', ['essl']);

        $this->assertSame([
            // a device record only
            '2027-01-05' => ['in' => '09:00:00', 'out' => null, 'webOnly' => false],
            // a web record with a device punch-out
            '2027-01-06' => ['in' => '18:30:00', 'out' => null, 'webOnly' => false],
            // a device record plus a later web record with a device punch-out: one day, earliest to latest
            '2027-01-07' => ['in' => '09:15:00', 'out' => '18:00:00', 'webOnly' => false],
            // web only
            '2027-01-08' => ['in' => null, 'out' => null, 'webOnly' => true],
            // a 07:30 device punch-in on Tue 12 belongs to Mon 11 (eSSL day starts 08:00)
            '2027-01-11' => ['in' => '07:30:00', 'out' => null, 'webOnly' => false],
        ], $presence[1]);
        $this->assertSame(['2027-01-05' => ['in' => '09:00:00', 'out' => null, 'webOnly' => false]], $presence[2]);
    }

    public function testEarlyWebPunchInWithDevicePunchOutBelongsToThePreviousDay(): void
    {
        // Employee 2: web punch-in Wed 13 07:00, eSSL punch-out 17:00. The day starts by the punch-out's
        // source (eSSL, 08:00), so the record belongs to Tue 12; only the punch-out is a presence time
        $connection = $this->getEntityManager()->getConnection();
        $connection->insert('ohrm_attendance_record', [
            'id' => 8,
            'employee_id' => 2,
            'punch_in_utc_time' => '2027-01-13 01:30:00',
            'punch_in_time_offset' => '5.5',
            'punch_in_user_time' => '2027-01-13 07:00:00',
            'punch_out_utc_time' => '2027-01-13 11:30:00',
            'punch_out_time_offset' => '5.5',
            'punch_out_user_time' => '2027-01-13 17:00:00',
            'state' => 'PUNCHED OUT',
        ]);
        self::insertRecordSources($connection, [7 => ['essl', null], 8 => ['web', 'essl']]);

        $this->assertSame([
            '2027-01-05' => ['in' => '09:00:00', 'out' => null, 'webOnly' => false],
            '2027-01-12' => ['in' => '17:00:00', 'out' => null, 'webOnly' => false],
        ], $this->dao->getPresence([2], '2027-01-04', '2027-01-31', ['essl'])[2]);
    }

    public function testPresenceRangeAndSources(): void
    {
        // Mon 11's 07:30 punch is in the range by its work day, Fri 8 is not
        $this->assertSame(['2027-01-11'], array_keys($this->dao->getPresence([1], '2027-01-09', '2027-01-11', ['essl'])[1]));
        // with no presence source every day with records is web only
        $presence = $this->dao->getPresence([1], '2027-01-04', '2027-01-31', []);
        $this->assertSame(['in' => null, 'out' => null, 'webOnly' => true], $presence[1]['2027-01-07']);
        $this->assertSame([], $this->dao->getPresence([4], '2027-01-04', '2027-01-31', ['essl']));
    }

    private function addPresenceRow(int $empNumber, string $sourceKey, string $workDate, string $first, string $last): void
    {
        $connection = $this->getEntityManager()->getConnection();
        $connection->insert('ohrm_attendance_device_presence', [
            'emp_number' => $empNumber,
            'source_id' => (int)$connection->fetchOne('SELECT id FROM ohrm_attendance_source WHERE source_key = ?', [$sourceKey]),
            'work_date' => $workDate,
            'first_utc' => '2027-01-01 00:00:00',
            'last_utc' => '2027-01-01 00:00:00',
            'first_user_time' => "$workDate $first",
            'last_user_time' => "$workDate $last",
            'timezone_offset' => '5.5',
            'timezone_name' => 'Asia/Kolkata',
            'updated_at' => '2027-01-01 00:00:00',
        ]);
    }

    public function testPresenceRowMakesADayAttended(): void
    {
        // Fri 8 has a web record only; Thu 7 has records 09:15-18:00; Thu 14 has no record at all
        $this->addPresenceRow(1, 'essl', '2027-01-08', '09:35:00', '18:40:00');
        $this->addPresenceRow(1, 'essl', '2027-01-07', '09:05:00', '09:05:00');
        $this->addPresenceRow(1, 'essl', '2027-01-14', '10:00:00', '10:00:00');

        $presence = $this->dao->getPresence([1], '2027-01-04', '2027-01-31', ['essl'])[1];

        $this->assertSame(['in' => '09:35:00', 'out' => '18:40:00', 'webOnly' => false], $presence['2027-01-08']);
        $this->assertSame(['in' => '09:05:00', 'out' => '18:00:00', 'webOnly' => false], $presence['2027-01-07']);
        $this->assertSame(['in' => '10:00:00', 'out' => null, 'webOnly' => false], $presence['2027-01-14']);
        // days without a row are as before
        $this->assertSame(['in' => '09:00:00', 'out' => null, 'webOnly' => false], $presence['2027-01-05']);
    }

    public function testPresenceRowOfTheSamePunchesAddsNothing(): void
    {
        // The device record's own punches are also the row's first and last
        $this->addPresenceRow(1, 'essl', '2027-01-05', '09:00:00', '09:00:00');
        $this->addPresenceRow(1, 'essl', '2027-01-07', '09:15:00', '18:00:00');

        $presence = $this->dao->getPresence([1], '2027-01-04', '2027-01-31', ['essl'])[1];

        $this->assertSame(['in' => '09:00:00', 'out' => null, 'webOnly' => false], $presence['2027-01-05']);
        $this->assertSame(['in' => '09:15:00', 'out' => '18:00:00', 'webOnly' => false], $presence['2027-01-07']);
    }

    public function testPresenceRowOfANonPresenceSourceIgnored(): void
    {
        $this->addPresenceRow(1, 'web', '2027-01-08', '09:35:00', '18:40:00');

        $presence = $this->dao->getPresence([1], '2027-01-04', '2027-01-31', ['essl'])[1];

        $this->assertSame(['in' => null, 'out' => null, 'webOnly' => true], $presence['2027-01-08']);
        $this->assertArrayNotHasKey('2027-01-14', $presence);
    }

    public function testPresenceRowOutsideTheRangeOrOfOtherEmployeesIgnored(): void
    {
        $this->addPresenceRow(1, 'essl', '2027-02-02', '09:00:00', '18:00:00');
        $this->addPresenceRow(4, 'essl', '2027-01-08', '09:00:00', '18:00:00');

        $this->assertArrayNotHasKey('2027-02-02', $this->dao->getPresence([1], '2027-01-04', '2027-01-31', ['essl'])[1]);
        $this->assertSame([], $this->dao->getPresence([2], '2027-01-08', '2027-01-08', ['essl']));
    }

    public function testLeave(): void
    {
        $leave = $this->dao->getLeave([1, 2, 4], '2027-01-04', '2027-01-31');

        $this->assertSame([
            '2027-01-05' => 'FULL',     // AM + PM approved
            '2027-01-07' => 'PENDING',  // pending only
            '2027-01-08' => 'HALF',     // one approved half
            '2027-01-11' => 'HALF',     // approved half + pending half
            '2027-01-12' => 'FULL',     // taken, full day
            // Wed 6 (statuses 4 and 5) and Wed 13 (rejected, cancelled) are absent
        ], $leave[1]);
        $this->assertSame(['2027-01-05' => 'FULL'], $leave[2]);
        $this->assertArrayNotHasKey(4, $leave);
    }

    public function testHolidays(): void
    {
        $this->assertSame([
            '2027-01-14' => 4,  // half day kept
            '2027-01-26' => 0,  // recurring, expanded; full wins over the location's half day
            '2027-03-08' => 0,  // the location's own
            '2028-01-26' => 0,  // recurring, expanded into 2028
        ], $this->dao->getHolidays(1, '2027-01-01', '2028-12-31'));

        $this->assertSame(
            ['2027-01-14' => 4, '2027-01-26' => 0, '2027-03-09' => 0, '2028-01-26' => 0],
            $this->dao->getHolidays(2, '2027-01-01', '2028-12-31')
        );
        // no location: org-wide only
        $this->assertSame(
            ['2027-01-14' => 4, '2027-01-26' => 0, '2028-01-26' => 0],
            $this->dao->getHolidays(null, '2027-01-01', '2028-12-31')
        );
        $this->assertSame([], $this->dao->getHolidays(1, '2027-01-27', '2027-03-07'));
    }

    public function testWorkWeek(): void
    {
        $this->assertSame([1 => 0, 2 => 0, 3 => 0, 4 => 0, 5 => 4, 6 => 8, 7 => 8], $this->dao->getWorkWeek());
    }

    public function testEmployeeFacts(): void
    {
        $this->createKernelWithMockServices([Services::EMPLOYEE_SERVICE => new EmployeeService()]);
        $expectedLocation = (new HolidayService())->getEmployeeLocationId(5);
        $this->getEntityManager()->clear();

        $facts = $this->dao->getEmployeeFacts([1, 2, 3, 5]);

        $this->assertSame(
            ['joined' => '2020-05-01', 'locationId' => 1, 'subunitId' => 2, 'jobTitleId' => 1, 'terminatedOn' => null],
            $facts[1]
        );
        $this->assertSame(
            ['joined' => null, 'locationId' => 2, 'subunitId' => null, 'jobTitleId' => null, 'terminatedOn' => null],
            $facts[2]
        );
        $this->assertSame('2027-01-20', $facts[3]['terminatedOn']);
        $this->assertNull($facts[3]['locationId']);
        // two hs_hr_emp_locations rows: the decorator's choice, as HolidayService makes it
        $this->assertNotNull($expectedLocation);
        $this->assertSame($expectedLocation, $facts[5]['locationId']);
        $this->assertSame([1, 2, 3, 5], array_keys($facts));
    }

    public function testModuleSwitches(): void
    {
        $this->assertSame([
            ['changedAt' => '2026-12-31 20:00:00', 'on' => true],
            ['changedAt' => '2027-01-10 18:29:59', 'on' => false],
            ['changedAt' => '2027-01-17 18:30:00', 'on' => true],
        ], $this->dao->getModuleSwitches());
    }

    public function testGapsAndCorrections(): void
    {
        $this->assertSame([
            1 => [['from' => '2026-09-01', 'to' => '2026-10-01']],
            2 => [['from' => '2026-06-01', 'to' => '2026-07-01']],
        ], $this->dao->getGaps([1, 2, 3]));

        $this->assertSame([
            1 => ['2027-01-05' => true, '2027-01-07' => false],
            2 => ['2027-01-05' => true],
        ], $this->dao->getCorrections([1, 2], '2027-01-04', '2027-01-31'));
    }
}
