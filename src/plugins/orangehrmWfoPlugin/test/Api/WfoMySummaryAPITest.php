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

namespace OrangeHRM\Tests\Wfo\Api;

use DateTime;
use DateTimeZone;
use OrangeHRM\Config\Config;
use OrangeHRM\Core\Api\V2\Exception\ForbiddenException;
use OrangeHRM\Core\Api\V2\Request;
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
use OrangeHRM\Framework\Http\Request as HttpRequest;
use OrangeHRM\Framework\Services;
use OrangeHRM\Leave\Service\HolidayService;
use OrangeHRM\Leave\Service\OptionalHolidayService;
use OrangeHRM\Pim\Service\EmployeeService;
use OrangeHRM\Tests\Util\KernelTestCase;
use OrangeHRM\Tests\Util\Mock\MockAuthUser;
use OrangeHRM\Tests\Util\TestDataService;
use OrangeHRM\Tests\Wfo\Service\ReportServiceTest;
use OrangeHRM\Wfo\Api\WfoMySummaryAPI;

/**
 * WfoNeedsSetup.yaml: today is Sat 2026-12-12 (UTC 10:00, asOf 2026-12-11); go-live is 2026-12-16 unless a test
 * changes it
 * @group Wfo
 * @group APIv2
 */
class WfoMySummaryAPITest extends KernelTestCase
{
    protected function setUp(): void
    {
        TestDataService::populate(
            Config::get(Config::PLUGINS_DIR) . '/orangehrmWfoPlugin/test/fixtures/WfoNeedsSetup.yaml'
        );
        $this->getEntityManager()->getConnection()->insert('ohrm_work_week', [
            'id' => 1, 'mon' => 0, 'tue' => 0, 'wed' => 0, 'thu' => 0, 'fri' => 0, 'sat' => 8, 'sun' => 8,
        ]);
    }

    protected function tearDown(): void
    {
        $connection = $this->getEntityManager()->getConnection();
        $connection->executeStatement('DELETE FROM ohrm_wfo_day_result');
        $connection->executeStatement('DELETE FROM ohrm_wfo_period_result');
        $connection->executeStatement('DELETE FROM ohrm_work_week');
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
        ]);
        parent::tearDown();
    }

    private function summary(?int $empNumber, string $now = '2026-12-12 10:00:00'): array
    {
        $authUser = $this->getMockBuilder(MockAuthUser::class)
            ->onlyMethods(['getEmpNumber'])
            ->disableOriginalConstructor()
            ->getMock();
        $authUser->method('getEmpNumber')->willReturn($empNumber);
        $helper = $this->getMockBuilder(DateTimeHelperService::class)->onlyMethods(['getNow'])->getMock();
        $helper->method('getNow')->willReturn(new DateTime($now, new DateTimeZone('UTC')));
        $this->createKernelWithMockServices([
            Services::AUTH_USER => $authUser,
            Services::DATETIME_HELPER_SERVICE => $helper,
            Services::EMPLOYEE_SERVICE => new EmployeeService(),
            Services::HOLIDAY_SERVICE => new HolidayService(),
            OptionalHolidayService::SERVICE_ID => new OptionalHolidayService(),
        ]);
        $api = new WfoMySummaryAPI(new Request(new HttpRequest()));
        return $api->getOne()->normalize();
    }

    public function testStandardPolicyWithTueThuSchedule(): void
    {
        $data = $this->summary(18);
        $this->assertEquals(
            ['name' => 'Standard', 'period' => 'W', 'scheduleType' => 'FIXED', 'requiredDays' => 2],
            $data['policy']
        );
        $this->assertEquals(['weekdays' => ['Tue', 'Thu'], 'effectiveFrom' => '2026-12-07'], $data['schedule']);
        $this->assertFalse($data['exempt']);
        $this->assertNull($data['clientPosting']);
        $this->assertTrue($data['showOtherRequestsLink']);
        $this->assertEquals('2026-12-16', $data['goLiveDate']);
    }

    public function testNotStartedBeforeGoLive(): void
    {
        $this->assertFalse($this->summary(18)['started']);
    }

    public function testStartedOnGoLiveDay(): void
    {
        $this->assertTrue($this->summary(18, '2026-12-16 10:00:00')['started']);
    }

    public function testNotStartedWithoutGoLiveDate(): void
    {
        TestDataService::truncateSpecificTables([\OrangeHRM\Entity\Config::class]);
        $data = $this->summary(18);
        $this->assertNull($data['goLiveDate']);
        $this->assertFalse($data['started']);
    }

    public function testExempt(): void
    {
        $data = $this->summary(20);
        $this->assertTrue($data['exempt']);
        $this->assertNull($data['policy']);
    }

    public function testClientPosting(): void
    {
        $data = $this->summary(11);
        $this->assertEquals(['clientName' => 'Acme', 'fromDate' => '2026-12-01', 'toDate' => null], $data['clientPosting']);
        $this->assertNull($data['policy']);
        $this->assertFalse($data['exempt']);
    }

    public function testFutureAssignmentIsNotInForce(): void
    {
        $data = $this->summary(10);
        $this->assertNull($data['policy']);
        $this->assertFalse($data['exempt']);
    }

    public function testFutureAssignmentIsShownAsUpcoming(): void
    {
        $this->assertEquals(
            ['policyName' => 'Standard', 'exempt' => false, 'effectiveFrom' => '2027-01-04'],
            $this->summary(10)['upcoming']
        );
    }

    public function testNoUpcomingAssignment(): void
    {
        $this->assertNull($this->summary(18)['upcoming']);
    }

    public function testUpcomingExempt(): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            "INSERT INTO ohrm_wfo_assignment (emp_number, policy_id, effective_from, created_at)
             VALUES (18, NULL, '2027-01-04', '2026-12-01 00:00:00')"
        );
        $this->assertEquals(
            ['policyName' => null, 'exempt' => true, 'effectiveFrom' => '2027-01-04'],
            $this->summary(18)['upcoming']
        );
    }

    public function testUserWithoutEmployeeIsForbidden(): void
    {
        $this->expectException(ForbiddenException::class);
        $this->summary(null);
    }

    public function testNoResultsYet(): void
    {
        $data = $this->summary(18);
        $this->assertNull($data['currentPeriod']);
        $this->assertNull($data['previousPeriod']);
        $this->assertSame([], $data['upcomingDays']);
        $this->assertSame([], $data['openMakeUps']);
        $this->assertSame('2026-12-11', $data['resultsAsOf']);
    }

    private function insertPeriod(int $empNumber, string $start, string $end, string $status, array $changes = []): void
    {
        $this->getEntityManager()->getConnection()->insert('ohrm_wfo_period_result', array_merge([
            'emp_number' => $empNumber,
            'period_start' => $start,
            'period_end' => $end,
            'required' => 2,
            'achieved' => 0,
            'excused' => 0,
            'made_up' => 0,
            'open_misses' => 0,
            'violations' => 0,
            'status' => $status,
            'is_final' => 0,
            'evaluated_at' => '2026-12-11 18:00:00',
        ], $changes));
    }

    private function insertDay(int $empNumber, string $date, array $changes = []): void
    {
        ReportServiceTest::insertDay(
            $this->getEntityManager()->getConnection(),
            $empNumber,
            $date,
            array_merge(['policy_version_id' => null], $changes)
        );
    }

    public function testCurrentAndPreviousPeriodFromStoredRows(): void
    {
        $this->insertPeriod(18, '2026-11-23', '2026-11-29', 'COMPLIANT', ['achieved' => 2, 'is_final' => 1]);
        $this->insertPeriod(18, '2026-11-30', '2026-12-06', 'VIOLATION', [
            'achieved' => 1, 'excused' => 1, 'made_up' => 1, 'open_misses' => 0, 'violations' => 1, 'is_final' => 1,
        ]);
        $this->insertPeriod(18, '2026-12-07', '2026-12-13', 'IN_PROGRESS', ['achieved' => 1, 'open_misses' => 1]);
        $this->insertPeriod(11, '2026-12-07', '2026-12-13', 'COMPLIANT', ['achieved' => 2]);

        $data = $this->summary(18);
        $this->assertSame([
            'periodStart' => '2026-12-07',
            'periodEnd' => '2026-12-13',
            'required' => 2,
            'achieved' => 1,
            'excused' => 0,
            'madeUp' => 0,
            'openMisses' => 1,
            'violations' => 0,
            'status' => 'IN_PROGRESS',
        ], $data['currentPeriod']);
        $this->assertSame([
            'periodStart' => '2026-11-30',
            'periodEnd' => '2026-12-06',
            'required' => 2,
            'achieved' => 1,
            'excused' => 1,
            'madeUp' => 1,
            'openMisses' => 0,
            'violations' => 1,
            'status' => 'VIOLATION',
        ], $data['previousPeriod']);
    }

    public function testPreviousPeriodWithoutACurrentOne(): void
    {
        $this->insertPeriod(18, '2026-11-30', '2026-12-06', 'COMPLIANT', ['achieved' => 2, 'is_final' => 1]);
        $data = $this->summary(18);
        $this->assertNull($data['currentPeriod']);
        $this->assertSame('2026-11-30', $data['previousPeriod']['periodStart']);
    }

    public function testUpcomingDaysAndOpenMakeUps(): void
    {
        $this->insertDay(18, '2026-12-03', ['status' => 'VIOLATION', 'window_end' => '2026-12-10', 'is_final' => 1]);
        $this->insertDay(18, '2026-12-08', ['status' => 'MISSED_OPEN', 'window_end' => '2026-12-22']);
        // made up live by a correction (the overlay), so no longer open
        $this->insertDay(18, '2026-12-10', ['status' => 'MISSED_OPEN', 'window_end' => '2026-12-24']);
        ReportServiceTest::insertCorrection($this->getEntityManager()->getConnection(), 18, '2026-12-10', true);
        $this->insertDay(18, '2026-12-15');
        $this->insertDay(18, '2026-12-16', ['status' => 'EXCUSED', 'reason' => 'LEAVE']);
        $this->insertDay(18, '2026-12-17');
        $this->insertDay(18, '2027-01-07');
        $this->insertDay(18, '2027-01-12');
        $this->insertDay(11, '2026-12-15');
        $this->insertDay(11, '2026-12-09', ['status' => 'MISSED_OPEN', 'window_end' => '2026-12-23']);

        $data = $this->summary(18);
        $this->assertSame(['2026-12-15', '2026-12-17', '2027-01-07'], $data['upcomingDays']);
        $this->assertSame([['date' => '2026-12-08', 'windowEnd' => '2026-12-22']], $data['openMakeUps']);
    }

    public function testCarriesTheDashboardBlocks(): void
    {
        // today is Sat 2026-12-12 (asOf 2026-12-11); the week is Mon 7 to Sun 13
        $this->insertDay(18, '2026-12-08', ['status' => 'MISSED_OPEN', 'window_end' => '2026-12-22']);
        $this->insertDay(18, '2026-12-15');

        $data = $this->summary(18);

        $this->assertSame(
            ['2026-12-07', '2026-12-08', '2026-12-09', '2026-12-10', '2026-12-11'],
            array_column($data['thisWeek'], 'date')
        );
        $this->assertSame('2026-12-12', $data['today']['date']);
        $this->assertFalse($data['today']['officeDay']);
        $this->assertSame('2026-12-15', $data['today']['nextOfficeDay']['date']);
        $this->assertSame(['2026-12-15'], array_column($data['upcomingOfficeDays'], 'date'));
        $this->assertSame(['2026-12-08'], array_column($data['missedDays'], 'date'));
        $this->assertTrue($data['missedDays'][0]['canApply']);
    }

    public function testDashboardBlocksAreEmptyWithoutResults(): void
    {
        $data = $this->summary(20);
        $this->assertSame([], $data['upcomingOfficeDays']);
        $this->assertSame([], $data['missedDays']);
        $this->assertFalse($data['today']['officeDay']);
        $this->assertNull($data['today']['nextOfficeDay']);
    }
}
