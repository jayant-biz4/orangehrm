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

namespace OrangeHRM\Tests\Wfo\Service;

use DateTime;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use OrangeHRM\Config\Config;
use OrangeHRM\Core\Service\DateTimeHelperService;
use OrangeHRM\Entity\AttendanceRecord;
use OrangeHRM\Entity\Country;
use OrangeHRM\Entity\Employee;
use OrangeHRM\Entity\EmployeeTerminationRecord;
use OrangeHRM\Entity\JobTitle;
use OrangeHRM\Entity\Location;
use OrangeHRM\Entity\User;
use OrangeHRM\Entity\WfoAssignment;
use OrangeHRM\Entity\WfoClientPosting;
use OrangeHRM\Entity\WfoCorrection;
use OrangeHRM\Entity\WfoHistory;
use OrangeHRM\Entity\WfoJobTitleDefault;
use OrangeHRM\Entity\WfoPolicy;
use OrangeHRM\Entity\WfoPolicyVersion;
use OrangeHRM\Entity\WfoSchedule;
use OrangeHRM\Framework\Services;
use OrangeHRM\Leave\Service\HolidayService;
use OrangeHRM\Leave\Service\OptionalHolidayService;
use OrangeHRM\Pim\Service\EmployeeService;
use OrangeHRM\Tests\Util\KernelTestCase;
use OrangeHRM\Tests\Util\TestDataService;
use OrangeHRM\Wfo\Service\MyWfoService;

/**
 * WfoNeedsSetup.yaml: employee 18 has a FIXED Tue/Thu schedule. Now is Thu 2026-12-24 11:30 in India: today is
 * 2026-12-24, asOf 2026-12-23. Day rows are inserted by each test.
 * @group Wfo
 * @group Service
 */
class MyWfoServiceTest extends KernelTestCase
{
    private const EMP = 18;

    protected function setUp(): void
    {
        TestDataService::populate(
            Config::get(Config::PLUGINS_DIR) . '/orangehrmWfoPlugin/test/fixtures/WfoNeedsSetup.yaml'
        );
        $this->connection()->insert('ohrm_work_week', [
            'id' => 1, 'mon' => 0, 'tue' => 0, 'wed' => 0, 'thu' => 0, 'fri' => 0, 'sat' => 8, 'sun' => 8,
        ]);
        $this->connection()->insert('hs_hr_config', ['name' => 'wfo.presence_sources', 'value' => '["essl"]']);
        $helper = $this->getMockBuilder(DateTimeHelperService::class)->onlyMethods(['getNow'])->getMock();
        $helper->method('getNow')->willReturn(new DateTime('2026-12-24 06:00:00', new DateTimeZone('UTC')));
        $this->createKernelWithMockServices([
            Services::DATETIME_HELPER_SERVICE => $helper,
            Services::EMPLOYEE_SERVICE => new EmployeeService(),
            Services::HOLIDAY_SERVICE => new HolidayService(),
            OptionalHolidayService::SERVICE_ID => new OptionalHolidayService(),
        ]);
    }

    protected function tearDown(): void
    {
        $connection = $this->connection();
        $connection->executeStatement('DELETE FROM ohrm_wfo_day_result');
        $connection->executeStatement('DELETE FROM ohrm_wfo_period_result');
        $connection->executeStatement('DELETE FROM ohrm_wfo_exception');
        $connection->executeStatement('DELETE FROM ohrm_attendance_device_presence');
        $connection->executeStatement('DELETE FROM ohrm_attendance_record_source');
        $connection->executeStatement('DELETE FROM ohrm_holiday');
        $connection->executeStatement('DELETE FROM ohrm_work_week');
        $connection->executeStatement('DELETE FROM ohrm_optional_holiday');
        TestDataService::truncateSpecificTables([
            WfoCorrection::class,
            AttendanceRecord::class,
            WfoClientPosting::class,
            WfoSchedule::class,
            WfoAssignment::class,
            WfoJobTitleDefault::class,
            WfoPolicyVersion::class,
            WfoPolicy::class,
            WfoHistory::class,
            User::class,
            Location::class,
            Country::class,
            Employee::class,
            EmployeeTerminationRecord::class,
            JobTitle::class,
            \OrangeHRM\Entity\Config::class,
        ]);
        parent::tearDown();
    }

    private function connection(): Connection
    {
        return $this->getEntityManager()->getConnection();
    }

    private function day(string $date, array $changes = []): void
    {
        ReportServiceTest::insertDay(
            $this->connection(),
            self::EMP,
            $date,
            array_merge(['policy_version_id' => null], $changes)
        );
    }

    private function exception(string $date, string $status, array $changes = []): int
    {
        $this->connection()->insert('ohrm_wfo_exception', array_merge([
            'emp_number' => self::EMP,
            'date' => $date,
            'category' => 'PERSONAL',
            'reason' => 'Because',
            'status' => $status,
            'raised_by_hr' => 0,
            'created_at' => '2026-12-20 00:00:00',
        ], $changes));
        return (int)$this->connection()->lastInsertId();
    }

    private function punch(string $userTime): void
    {
        $this->connection()->insert('ohrm_attendance_record', [
            'employee_id' => self::EMP,
            'punch_in_utc_time' => '2026-12-24 04:11:00',
            'punch_in_note' => 'eSSL device',
            'punch_in_time_offset' => '5.5',
            'punch_in_timezone_name' => 'Asia/Kolkata',
            'punch_in_user_time' => $userTime,
            'state' => 'PUNCHED IN',
        ]);
        $this->connection()->insert('ohrm_attendance_record_source', [
            'attendance_record_id' => (int)$this->connection()->lastInsertId(),
            'punch_in_source_id' => (int)$this->connection()->fetchOne(
                "SELECT id FROM ohrm_attendance_source WHERE source_key = 'essl'"
            ),
            'punch_out_source_id' => null,
        ]);
    }

    private function service(): MyWfoService
    {
        return new MyWfoService();
    }

    public function testThisWeekMarksOfficeDaysAndToday(): void
    {
        $this->day('2026-12-22', ['status' => 'ATTENDED', 'is_final' => 1]);
        $this->day('2026-12-24');

        $week = $this->service()->getThisWeek(self::EMP);

        $this->assertSame(
            ['2026-12-21', '2026-12-22', '2026-12-23', '2026-12-24', '2026-12-25'],
            array_column($week, 'date')
        );
        $this->assertSame([false, true, false, true, false], array_column($week, 'officeDay'));
        $this->assertSame([false, false, false, true, false], array_column($week, 'isToday'));
        $this->assertSame([null, 'ATTENDED', null, 'NOT_YET', null], array_column($week, 'status'));
        $this->assertNull($week[1]['statusReason']);
        $this->assertNull($week[1]['holiday']);
        $this->assertNull($week[1]['leave']);
        $this->assertNull($week[1]['exception']);
    }

    public function testTodayPunchInFromPresence(): void
    {
        $this->day('2026-12-24');
        $this->day('2026-12-29');

        $today = $this->service()->getToday(self::EMP);
        $this->assertSame('2026-12-24', $today['date']);
        $this->assertTrue($today['officeDay']);
        $this->assertSame('NOT_YET', $today['status']);
        $this->assertNull($today['punchIn']);
        $this->assertSame(['date' => '2026-12-29', 'holidayName' => null], $today['nextOfficeDay']);

        $this->punch('2026-12-24 09:41:00');
        $today = $this->service()->getToday(self::EMP);
        $this->assertSame('ATTENDED', $today['status']);
        $this->assertSame('09:41', $today['punchIn']);
    }

    public function testPresenceRowAloneTodayShowsInSince(): void
    {
        // No attendance record: the device punched, but Teams or the web had today's record
        $this->day('2026-12-24');
        $this->connection()->insert('ohrm_attendance_device_presence', [
            'emp_number' => self::EMP,
            'source_id' => (int)$this->connection()->fetchOne("SELECT id FROM ohrm_attendance_source WHERE source_key = 'essl'"),
            'work_date' => '2026-12-24',
            'first_utc' => '2026-12-24 03:42:00',
            'last_utc' => '2026-12-24 03:42:00',
            'first_user_time' => '2026-12-24 09:12:00',
            'last_user_time' => '2026-12-24 09:12:00',
            'timezone_offset' => '5.5',
            'timezone_name' => 'Asia/Kolkata',
            'updated_at' => '2026-12-24 03:45:00',
        ]);

        $today = $this->service()->getToday(self::EMP);

        $this->assertSame('ATTENDED', $today['status']);
        $this->assertSame('09:12', $today['punchIn']);
    }

    public function testTodayNotAnOfficeDay(): void
    {
        $today = $this->service()->getToday(self::EMP);
        $this->assertFalse($today['officeDay']);
        $this->assertNull($today['status']);
        $this->assertNull($today['punchIn']);
        $this->assertNull($today['nextOfficeDay']);
    }

    public function testUpcomingIncludesHolidayOptionalHolidayExceptionAndMakeup(): void
    {
        foreach (
            ['2026-12-24', '2026-12-29', '2026-12-31', '2027-01-05', '2027-01-07', '2027-01-12', '2027-01-14',
                '2027-01-19', '2027-01-21', '2027-01-26'] as $date
        ) {
            $this->day($date);
        }
        $this->day('2027-01-08', ['expected' => 'NONE', 'status' => 'EXTRA', 'makeup_named' => 1]);
        $this->connection()->insert('ohrm_holiday', [
            'description' => 'Year end', 'date' => '2026-12-31', 'recurring' => 0, 'length' => 0,
        ]);
        $this->connection()->insert('ohrm_holiday', [
            'description' => 'Half thing', 'date' => '2027-01-14', 'recurring' => 0, 'length' => 4,
        ]);
        $this->connection()->insert('ohrm_optional_holiday', ['name' => 'Local fest', 'date' => '2027-01-05']);
        $id = $this->exception('2027-01-07', 'PENDING');
        $this->exception('2027-01-12', 'REJECTED');

        $upcoming = $this->service()->getUpcomingOfficeDays(self::EMP);

        $this->assertSame(
            ['2026-12-29', '2026-12-31', '2027-01-05', '2027-01-07', '2027-01-08', '2027-01-12', '2027-01-14',
                '2027-01-19'],
            array_column($upcoming, 'date')
        );
        $byDate = array_column($upcoming, null, 'date');
        $this->assertSame(
            ['date' => '2026-12-29', 'kind' => 'OFFICE', 'holiday' => null, 'optionalHoliday' => null,
                'exception' => null],
            $byDate['2026-12-29']
        );
        $this->assertSame(['name' => 'Year end', 'half' => false], $byDate['2026-12-31']['holiday']);
        $this->assertSame(['name' => 'Half thing', 'half' => true], $byDate['2027-01-14']['holiday']);
        $this->assertSame(['name' => 'Local fest'], $byDate['2027-01-05']['optionalHoliday']);
        $this->assertSame(['id' => $id, 'status' => 'PENDING'], $byDate['2027-01-07']['exception']);
        $this->assertSame('MAKEUP', $byDate['2027-01-08']['kind']);
        $this->assertNull($byDate['2027-01-12']['exception']);
        $this->assertCount(8, $this->service()->getUpcomingOfficeDays(self::EMP, 8));
        $this->assertCount(3, $this->service()->getUpcomingOfficeDays(self::EMP, 3));
    }

    public function testUpcomingNamesAFutureMakeupFromAnApprovedExceptionWithoutARow(): void
    {
        $this->day('2026-12-29');
        $this->exception('2026-12-17', 'APPROVED_MAKEUP', ['makeup_date' => '2026-12-26']);

        $upcoming = $this->service()->getUpcomingOfficeDays(self::EMP);

        $this->assertSame(['2026-12-26', '2026-12-29'], array_column($upcoming, 'date'));
        $this->assertSame(['MAKEUP', 'OFFICE'], array_column($upcoming, 'kind'));
    }

    public function testUpcomingNextOfficeDayCarriesTheHolidayName(): void
    {
        $this->day('2026-12-31');
        $this->connection()->insert('ohrm_holiday', [
            'description' => 'Year end', 'date' => '2026-12-31', 'recurring' => 0, 'length' => 4,
        ]);
        $this->assertSame(
            ['date' => '2026-12-31', 'holidayName' => 'Year end'],
            $this->service()->getToday(self::EMP)['nextOfficeDay']
        );
    }

    private function leave(string $date, int $status, int $durationType = 0): void
    {
        $connection = $this->connection();
        $connection->executeStatement("INSERT IGNORE INTO ohrm_leave_type (id, name, deleted) VALUES (1, 'Casual', 0)");
        $connection->executeStatement(
            'INSERT IGNORE INTO ohrm_leave_request (id, leave_type_id, date_applied, emp_number) VALUES (1, 1, ?, ?)',
            ['2026-12-01', self::EMP]
        );
        $connection->insert('ohrm_leave', [
            'leave_request_id' => 1, 'leave_type_id' => 1, 'emp_number' => self::EMP, 'status' => $status,
            'date' => $date, 'length_hours' => $durationType === 0 ? 8 : 4,
            'length_days' => $durationType === 0 ? 1 : 0.5, 'duration_type' => $durationType,
        ]);
    }

    public function testTodayAndWeekCarryHolidayLeaveAndException(): void
    {
        $this->day('2026-12-22');
        $this->day('2026-12-24');
        $this->connection()->insert('ohrm_holiday', [
            'description' => 'Christmas Eve', 'date' => '2026-12-24', 'recurring' => 0, 'length' => 0,
        ]);
        $this->leave('2026-12-22', 2);
        $id = $this->exception('2026-12-24', 'PENDING');

        $today = $this->service()->getToday(self::EMP);
        $this->assertSame(['name' => 'Christmas Eve', 'half' => false], $today['holiday']);
        $this->assertNull($today['leave']);
        $this->assertSame(['id' => $id, 'status' => 'PENDING'], $today['exception']);

        $byDate = array_column($this->service()->getThisWeek(self::EMP), null, 'date');
        $this->assertSame('FULL', $byDate['2026-12-22']['leave']);
        $this->assertNull($byDate['2026-12-22']['holiday']);
        $this->assertNull($byDate['2026-12-22']['exception']);
        $this->assertSame(['name' => 'Christmas Eve', 'half' => false], $byDate['2026-12-24']['holiday']);
        $this->assertSame(['id' => $id, 'status' => 'PENDING'], $byDate['2026-12-24']['exception']);
    }

    public function testTodayLeaveStates(): void
    {
        $this->day('2026-12-24');
        $this->leave('2026-12-24', 1);
        $this->assertSame('PENDING', $this->service()->getToday(self::EMP)['leave']);
    }

    public function testNextOfficeDaySkipsFullHolidayFullLeaveButNotHalfHoliday(): void
    {
        foreach (['2026-12-24', '2026-12-29', '2026-12-31', '2027-01-05', '2027-01-07'] as $date) {
            $this->day($date);
        }
        $this->connection()->insert('ohrm_holiday', [
            'description' => 'Year end', 'date' => '2026-12-29', 'recurring' => 0, 'length' => 0,
        ]);
        $this->leave('2026-12-31', 2);
        $this->connection()->insert('ohrm_holiday', [
            'description' => 'Half thing', 'date' => '2027-01-05', 'recurring' => 0, 'length' => 4,
        ]);

        $this->assertSame(
            ['date' => '2027-01-05', 'holidayName' => 'Half thing'],
            $this->service()->getToday(self::EMP)['nextOfficeDay']
        );
    }

    public function testMissedDaysCanEditIsFalseForAnExceptionRaisedByHr(): void
    {
        $this->day('2026-12-22', ['status' => 'MISSED_OPEN', 'window_end' => '2027-01-05']);
        $this->day('2026-12-18', ['status' => 'MISSED_OPEN', 'window_end' => '2027-01-01']);
        $this->exception('2026-12-22', 'PENDING', ['raised_by_hr' => 1]);
        $this->exception('2026-12-18', 'PENDING');

        $byDate = array_column($this->service()->getMissedDays(self::EMP), null, 'date');
        $this->assertFalse($byDate['2026-12-22']['canEdit']);
        $this->assertTrue($byDate['2026-12-18']['canEdit']);
    }

    public function testMissedDaysLastSixWithFlags(): void
    {
        $this->day('2026-12-01', ['status' => 'VIOLATION', 'is_final' => 1]);
        $this->day('2026-12-03', ['status' => 'MISSED_OPEN', 'window_end' => '2026-12-31', 'flag_no_approval' => 1]);
        $this->day('2026-12-08', ['status' => 'EXCUSED', 'reason' => 'WAIVED', 'is_final' => 1]);
        $this->day('2026-12-10', ['status' => 'VIOLATION', 'is_final' => 1]);
        $this->day('2026-12-15', [
            'status' => 'MADE_UP', 'makeup_day' => '2026-12-16', 'window_end' => '2026-12-22', 'is_final' => 1,
        ]);
        $this->day('2026-12-18', ['status' => 'MISSED_OPEN', 'window_end' => '2027-01-01']);
        $this->day('2026-12-22', ['status' => 'MISSED_OPEN', 'window_end' => '2027-01-05']);
        // not qualifying
        $this->day('2026-12-17', ['status' => 'ATTENDED', 'is_final' => 1]);
        $this->day('2026-12-16', ['status' => 'EXCUSED', 'reason' => 'LEAVE', 'is_final' => 1]);
        $this->day('2026-12-24');
        $pending = $this->exception('2026-12-18', 'PENDING', ['category' => 'ILLNESS']);
        $this->exception('2026-12-22', 'REJECTED');
        $this->exception('2026-12-10', 'APPROVED_WAIVED');

        $missed = $this->service()->getMissedDays(self::EMP);

        $this->assertSame(
            ['2026-12-22', '2026-12-18', '2026-12-15', '2026-12-10', '2026-12-08', '2026-12-03'],
            array_column($missed, 'date')
        );
        $byDate = array_column($missed, null, 'date');
        // rejected: not active, so none; within the 7 day backdate
        $this->assertSame(
            [
                'date' => '2026-12-22', 'status' => 'MISSED_OPEN', 'windowEnd' => '2027-01-05', 'makeupDay' => null,
                'flagNoApproval' => false, 'exception' => null, 'canApply' => true, 'canEdit' => false,
            ],
            $byDate['2026-12-22']
        );
        $this->assertSame(
            ['id' => $pending, 'status' => 'PENDING', 'category' => 'ILLNESS'],
            $byDate['2026-12-18']['exception']
        );
        $this->assertFalse($byDate['2026-12-18']['canApply']);
        $this->assertTrue($byDate['2026-12-18']['canEdit']);
        // past the backdate
        $this->assertFalse($byDate['2026-12-15']['canApply']);
        $this->assertNull($byDate['2026-12-15']['exception']);
        $this->assertSame('2026-12-16', $byDate['2026-12-15']['makeupDay']);
        $this->assertSame('APPROVED_WAIVED', $byDate['2026-12-10']['exception']['status']);
        $this->assertFalse($byDate['2026-12-10']['canEdit']);
        $this->assertTrue($byDate['2026-12-03']['flagNoApproval']);
    }

    public function testMissedDaysDropsADayMadeUpLiveByACorrection(): void
    {
        $this->day('2026-12-22', ['status' => 'MISSED_OPEN', 'window_end' => '2027-01-05']);
        ReportServiceTest::insertCorrection($this->connection(), self::EMP, '2026-12-22', true);

        $this->assertSame([], $this->service()->getMissedDays(self::EMP));
    }
}
