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

namespace OrangeHRM\Tests\Leave\Service;

use DateTime;
use OrangeHRM\Entity\Employee;
use OrangeHRM\Entity\Leave;
use OrangeHRM\Entity\LeaveEntitlement;
use OrangeHRM\Entity\LeaveType;
use OrangeHRM\Framework\Services;
use OrangeHRM\Leave\Dao\LeavePolicyDao;
use OrangeHRM\Leave\Dao\LeaveTypeDao;
use OrangeHRM\Leave\Dto\LeaveParameterObject;
use OrangeHRM\Leave\Dto\LeavePeriod;
use OrangeHRM\Leave\Service\LeavePeriodService;
use OrangeHRM\Leave\Exception\LeaveAllocationServiceException;
use OrangeHRM\Leave\Service\LeavePolicyService;
use OrangeHRM\Leave\Service\LeaveTypeService;
use OrangeHRM\Leave\Service\OptionalHolidayService;
use OrangeHRM\Leave\Service\WorkScheduleService;
use OrangeHRM\Leave\WorkSchedule\WorkScheduleInterface;
use OrangeHRM\Pim\Service\EmployeeService;
use OrangeHRM\Tests\Util\KernelTestCase;

/**
 * Fork patch (leave policy rules). Weekends are Sat/Sun; 2026-12-04 is a Friday.
 *
 * @group Leave
 * @group Service
 */
class LeavePolicyServiceTest extends KernelTestCase
{
    private const EMP = 7;
    private const CASUAL = 11;
    private const OPTIONAL = 2;
    private const BIRTHDAY = 9;
    private const MARRIAGE_ANNIVERSARY = 10;
    private const WORK_ANNIVERSARY = 14;

    /** @var string[] full-day holidays (Y-m-d) */
    private array $holidays = [];
    /** @var array<array{date: DateTime, lengthDays: float}> */
    private array $existing = [];
    private ?Employee $employee = null;
    /** @var string[] */
    private array $optionalDates = [];
    private ?LeavePolicyDao $dao = null;
    /** Leave period start (m-d); prod uses 01-02 */
    private string $periodStart = '01-02';
    /** @var int[] leave type ids not found in the database */
    private array $missingLeaveTypeIds = [];

    protected function setUp(): void
    {
        $this->missingLeaveTypeIds = [];
        $this->holidays = [];
        $this->existing = [];
        $this->optionalDates = [];
        $this->periodStart = '01-02';
        $this->employee = new Employee();
        $this->employee->setEmpNumber(self::EMP);
        $this->employee->setFirstName('Test');
        $this->employee->setLastName('Employee');
    }

    private function createService(): LeavePolicyService
    {
        $workSchedule = $this->getMockBuilder(WorkScheduleInterface::class)->getMock();
        $workSchedule->method('isNonWorkingDay')
            ->willReturnCallback(static fn (DateTime $day) => (int)$day->format('N') >= 6);
        $workSchedule->method('isHoliday')
            ->willReturnCallback(fn (DateTime $day) => in_array($day->format('Y-m-d'), $this->holidays, true));
        $workScheduleService = $this->getMockBuilder(WorkScheduleService::class)
            ->onlyMethods(['getWorkSchedule'])
            ->getMock();
        $workScheduleService->method('getWorkSchedule')->willReturn($workSchedule);

        $leaveTypeDao = $this->getMockBuilder(LeaveTypeDao::class)->onlyMethods(['getLeaveTypeById'])->getMock();
        $leaveTypeDao->method('getLeaveTypeById')->willReturnCallback(function (int $id) {
            if (in_array($id, $this->missingLeaveTypeIds, true)) {
                return null;
            }
            $leaveType = new LeaveType();
            $leaveType->setId($id);
            $leaveType->setName([
                self::BIRTHDAY => 'Birthday Leave',
                self::MARRIAGE_ANNIVERSARY => 'Marriage Anniversary Leave',
            ][$id] ?? 'Work Anniversary Leave');
            return $leaveType;
        });
        $leaveTypeService = $this->getMockBuilder(LeaveTypeService::class)->onlyMethods(['getLeaveTypeDao'])->getMock();
        $leaveTypeService->method('getLeaveTypeDao')->willReturn($leaveTypeDao);

        $employeeService = $this->getMockBuilder(EmployeeService::class)
            ->onlyMethods(['getEmployeeByEmpNumber'])
            ->getMock();
        $employeeService->method('getEmployeeByEmpNumber')->willReturnCallback(fn () => $this->employee);

        $optionalHolidayService = $this->getMockBuilder(OptionalHolidayService::class)
            ->onlyMethods(['getOptionalHolidayDatesForEmployee'])
            ->getMock();
        $optionalHolidayService->method('getOptionalHolidayDatesForEmployee')
            ->willReturnCallback(fn () => $this->optionalDates);

        $leavePeriodService = $this->getMockBuilder(LeavePeriodService::class)
            ->onlyMethods(['getCurrentLeavePeriodByDate'])
            ->getMock();
        $leavePeriodService->method('getCurrentLeavePeriodByDate')->willReturnCallback(function (DateTime $date) {
            $start = new DateTime($date->format('Y') . '-' . $this->periodStart);
            if ($start > $date) {
                $start->modify('-1 year');
            }
            return new LeavePeriod($start, (clone $start)->modify('+1 year -1 day'));
        });

        $this->createKernelWithMockServices([
            Services::LEAVE_PERIOD_SERVICE => $leavePeriodService,
            Services::WORK_SCHEDULE_SERVICE => $workScheduleService,
            Services::LEAVE_TYPE_SERVICE => $leaveTypeService,
            Services::EMPLOYEE_SERVICE => $employeeService,
            OptionalHolidayService::SERVICE_ID => $optionalHolidayService,
        ]);

        $this->dao = $this->getMockBuilder(LeavePolicyDao::class)
            ->onlyMethods(['getActiveLeaveDays', 'getEntitlementsWithDaysLeft', 'getLinkedActiveDays', 'saveEntitlement'])
            ->getMock();
        $this->dao->method('getActiveLeaveDays')->willReturnCallback(
            fn (int $e, int $t, DateTime $from, DateTime $to) => array_values(array_filter(
                $this->existing,
                static fn (array $row) => $row['date'] >= $from && $row['date'] <= $to
            ))
        );

        $settings = [
            LeavePolicyService::KEY_CASUAL_LEAVE_TYPE_ID => self::CASUAL,
            LeavePolicyService::KEY_CASUAL_MAX_DAYS_PER_MONTH => 2,
            LeavePolicyService::KEY_CASUAL_MAX_CONSECUTIVE_DAYS => 2,
            LeavePolicyService::KEY_OPTIONAL_LEAVE_TYPE_ID => self::OPTIONAL,
            LeavePolicyService::KEY_BIRTHDAY_LEAVE_TYPE_ID => self::BIRTHDAY,
            LeavePolicyService::KEY_MARRIAGE_ANNIVERSARY_LEAVE_TYPE_ID => self::MARRIAGE_ANNIVERSARY,
            LeavePolicyService::KEY_WORK_ANNIVERSARY_LEAVE_TYPE_ID => self::WORK_ANNIVERSARY,
            LeavePolicyService::KEY_WORK_ANNIVERSARY_MILESTONE_YEARS => '5,10,15',
        ];
        $service = $this->getMockBuilder(LeavePolicyService::class)
            ->onlyMethods(['getLeavePolicyDao', 'getSetting'])
            ->getMock();
        $service->method('getLeavePolicyDao')->willReturn($this->dao);
        $service->method('getSetting')->willReturnCallback(
            static fn (string $key) => isset($settings[$key]) ? (string)$settings[$key] : null
        );
        return $service;
    }

    private function existing(string $date, float $length = 1): void
    {
        $this->existing[] = ['date' => new DateTime($date), 'lengthDays' => $length];
    }

    /**
     * @param int $leaveTypeId
     * @param string $from
     * @param string $to
     * @param float $length per working day
     */
    private function validate(int $leaveTypeId, string $from, ?string $to = null, float $length = 1): void
    {
        $service = $this->createService();
        $to ??= $from;
        $leaves = [];
        for ($day = new DateTime($from); $day <= new DateTime($to); $day->modify('+1 day')) {
            $leave = new Leave();
            $leave->setDate(clone $day);
            $nonWorking = (int)$day->format('N') >= 6 || in_array($day->format('Y-m-d'), $this->holidays, true);
            $leave->setLengthDays($nonWorking ? 0 : $length);
            $leave->setStatus(
                (int)$day->format('N') >= 6
                    ? Leave::LEAVE_STATUS_LEAVE_WEEKEND
                    : (in_array($day->format('Y-m-d'), $this->holidays, true)
                    ? Leave::LEAVE_STATUS_LEAVE_HOLIDAY
                    : Leave::LEAVE_STATUS_LEAVE_PENDING_APPROVAL)
            );
            $leaves[] = $leave;
        }
        $service->validate(
            new LeaveParameterObject(self::EMP, $leaveTypeId, new DateTime($from), new DateTime($to)),
            $leaves
        );
    }

    private function expectVacationError(): void
    {
        $this->expectException(LeaveAllocationServiceException::class);
        $this->expectExceptionMessage(
            'Please use EL if you want long duration leaves. Casual leaves are meant to be used for urgent work etc.'
        );
    }

    public function testCasualSingleDayAllowed(): void
    {
        $this->validate(self::CASUAL, '2026-12-04');
        $this->addToAssertionCount(1);
    }

    public function testCasualFridayToMondayInOneRequest(): void
    {
        $this->expectVacationError();
        $this->validate(self::CASUAL, '2026-12-04', '2026-12-07');
    }

    public function testCasualMondayAfterExistingFriday(): void
    {
        $this->existing('2026-12-04');
        $this->expectVacationError();
        $this->validate(self::CASUAL, '2026-12-07');
    }

    public function testCasualFridayBeforeExistingMonday(): void
    {
        $this->existing('2026-12-07');
        $this->expectVacationError();
        $this->validate(self::CASUAL, '2026-12-04');
    }

    public function testCasualMondayAndFridayOfSameWeekAllowed(): void
    {
        $this->existing('2026-12-07');
        $this->validate(self::CASUAL, '2026-12-11');
        $this->addToAssertionCount(1);
    }

    public function testCasualTwoAdjacentDaysAllowed(): void
    {
        $this->validate(self::CASUAL, '2026-12-08', '2026-12-09');
        $this->addToAssertionCount(1);
    }

    public function testCasualThirdConsecutiveDay(): void
    {
        $this->existing('2026-12-09', 1);
        $this->existing('2026-12-10', 0.5);
        $this->expectVacationError();
        // Month total is exactly 2, so only the chain rule fails
        $this->validate(self::CASUAL, '2026-12-08', '2026-12-08', 0.5);
    }

    public function testCasualThreeDaysInOneRequest(): void
    {
        $this->expectVacationError();
        $this->validate(self::CASUAL, '2026-12-08', '2026-12-10', 0.5);
    }

    public function testCasualAroundMidweekHoliday(): void
    {
        $this->holidays = ['2026-12-09'];
        $this->existing('2026-12-08');
        $this->expectVacationError();
        $this->validate(self::CASUAL, '2026-12-10');
    }

    public function testCasualNextToHolidayOnOneSideAllowed(): void
    {
        $this->holidays = ['2026-12-09'];
        $this->validate(self::CASUAL, '2026-12-10');
        $this->addToAssertionCount(1);
    }

    public function testCasualSandwichAcrossMonths(): void
    {
        $this->holidays = ['2027-01-01'];
        $this->existing('2026-12-31');
        $this->expectVacationError();
        $this->validate(self::CASUAL, '2027-01-04');
    }

    public function testCasualMonthlyLimit(): void
    {
        $this->existing('2026-12-01');
        $this->existing('2026-12-15', 0.5);
        $this->expectException(LeaveAllocationServiceException::class);
        $this->expectExceptionMessage('Casual leave is limited to 2 days per month');
        $this->validate(self::CASUAL, '2026-12-22');
    }

    public function testCasualMonthlyLimitReachedExactly(): void
    {
        $this->existing('2026-12-01');
        $this->existing('2026-12-15', 0.5);
        $this->validate(self::CASUAL, '2026-12-22', null, 0.5);
        $this->addToAssertionCount(1);
    }

    public function testCasualHalfDaysCountHalfTowardMonthlyLimit(): void
    {
        // Four half days in the month add up to the limit of 2
        $this->existing('2026-12-01', 0.5);
        $this->existing('2026-12-03', 0.5);
        $this->existing('2026-12-15', 0.5);
        $this->validate(self::CASUAL, '2026-12-17', null, 0.5);
        $this->addToAssertionCount(1);
    }

    public function testCasualHalfDayOverMonthlyLimit(): void
    {
        $this->existing('2026-12-01', 0.5);
        $this->existing('2026-12-03', 0.5);
        $this->existing('2026-12-15', 0.5);
        $this->existing('2026-12-17', 0.5);
        $this->expectException(LeaveAllocationServiceException::class);
        $this->expectExceptionMessage('Casual leave is limited to 2 days per month');
        $this->validate(self::CASUAL, '2026-12-22', null, 0.5);
    }

    public function testCasualMonthlyLimitCountsByLeaveDateMonth(): void
    {
        $this->existing('2026-11-02');
        $this->existing('2026-11-10');
        $this->validate(self::CASUAL, '2026-12-01');
        $this->addToAssertionCount(1);
    }

    public function testCasualOldViolationsDoNotBlockUnrelatedRequest(): void
    {
        $this->existing('2026-11-02');
        $this->existing('2026-11-03');
        $this->existing('2026-11-04');
        $this->validate(self::CASUAL, '2026-12-01');
        $this->addToAssertionCount(1);
    }

    public function testOtherLeaveTypeIgnored(): void
    {
        $this->existing('2026-12-04');
        $this->validate(1, '2026-12-07');
        $this->addToAssertionCount(1);
    }

    public function testOptionalLeaveOnOptionalHoliday(): void
    {
        $this->optionalDates = ['2026-12-24'];
        $this->validate(self::OPTIONAL, '2026-12-24');
        $this->addToAssertionCount(1);
    }

    public function testOptionalLeaveOnOtherDay(): void
    {
        $this->optionalDates = ['2026-12-24'];
        $this->expectException(LeaveAllocationServiceException::class);
        $this->expectExceptionMessage('Optional Holiday leave can only be taken on a declared optional holiday');
        $this->validate(self::OPTIONAL, '2026-12-23', '2026-12-24');
    }

    public function testBirthdayOnWeekendMovesToMonday(): void
    {
        $this->employee->setBirthday(new DateTime('1990-12-05'));
        $this->validate(self::BIRTHDAY, '2026-12-07');
        $this->addToAssertionCount(1);
    }

    public function testBirthdayOnOtherDay(): void
    {
        $this->employee->setBirthday(new DateTime('1990-12-05'));
        $this->expectException(LeaveAllocationServiceException::class);
        $this->expectExceptionMessage('Birthday Leave can only be taken on 2026-12-04, 2026-12-07');
        $this->validate(self::BIRTHDAY, '2026-12-03');
    }

    public function testBirthdayOnWeekendAllowsFridayBefore(): void
    {
        $this->employee->setBirthday(new DateTime('1990-12-05'));
        $this->validate(self::BIRTHDAY, '2026-12-04');
        $this->addToAssertionCount(1);
    }

    public function testBirthdayOnWorkingDayOnlyThatDay(): void
    {
        $this->employee->setBirthday(new DateTime('1990-12-08'));
        $this->expectException(LeaveAllocationServiceException::class);
        $this->expectExceptionMessage('Birthday Leave can only be taken on 2026-12-08');
        $this->validate(self::BIRTHDAY, '2026-12-07');
    }

    public function testBirthdayPriorDayNotInPreviousLeavePeriod(): void
    {
        // Calendar-year leave period: Friday 2027-12-31 belongs to the previous period
        $this->periodStart = '01-01';
        $this->employee->setBirthday(new DateTime('1990-01-01'));
        $this->expectException(LeaveAllocationServiceException::class);
        $this->expectExceptionMessage('Birthday Leave can only be taken on 2028-01-03');
        $this->validate(self::BIRTHDAY, '2027-12-31');
    }

    public function testBirthdayPriorDayInPreviousYear(): void
    {
        // 2028-01-01 is a Saturday: Friday 2027-12-31 is allowed
        $this->employee->setBirthday(new DateTime('1990-01-01'));
        $this->validate(self::BIRTHDAY, '2027-12-31');
        $this->addToAssertionCount(1);
    }

    public function testBirthdayPushedIntoNextYear(): void
    {
        $this->holidays = ['2026-12-28', '2026-12-29', '2026-12-30', '2026-12-31', '2027-01-01'];
        $this->employee->setBirthday(new DateTime('1990-12-26'));
        $this->validate(self::BIRTHDAY, '2027-01-04');
        $this->addToAssertionCount(1);
    }

    public function testBirthdayOn29FebInNonLeapYear(): void
    {
        $this->employee->setBirthday(new DateTime('1992-02-29'));
        // 2027-02-28 is a Sunday
        $this->validate(self::BIRTHDAY, '2027-03-01');
        $this->addToAssertionCount(1);
    }

    public function testBirthdayMissing(): void
    {
        $this->expectException(LeaveAllocationServiceException::class);
        $this->expectExceptionMessage('Birthday Leave: no date of birth on record');
        $this->validate(self::BIRTHDAY, '2026-12-07');
    }

    public function testMarriageAnniversaryOnTheDay(): void
    {
        $this->employee->setMarriageAnniversary(new DateTime('2015-12-08'));
        $this->validate(self::MARRIAGE_ANNIVERSARY, '2026-12-08');
        $this->addToAssertionCount(1);
    }

    public function testMarriageAnniversaryOnWeekendMovesToMonday(): void
    {
        // 2026-12-05 is a Saturday: Friday before and Monday after
        $this->employee->setMarriageAnniversary(new DateTime('2015-12-05'));
        $this->validate(self::MARRIAGE_ANNIVERSARY, '2026-12-07');
        $this->validate(self::MARRIAGE_ANNIVERSARY, '2026-12-04');
        $this->addToAssertionCount(1);
    }

    public function testMarriageAnniversaryOnOtherDay(): void
    {
        // The birthday is not used for this leave type
        $this->employee->setBirthday(new DateTime('1990-12-09'));
        $this->employee->setMarriageAnniversary(new DateTime('2015-12-08'));
        $this->expectException(LeaveAllocationServiceException::class);
        $this->expectExceptionMessage('Marriage Anniversary Leave can only be taken on 2026-12-08');
        $this->validate(self::MARRIAGE_ANNIVERSARY, '2026-12-09');
    }

    public function testMarriageAnniversaryNotInWeddingYear(): void
    {
        $this->employee->setMarriageAnniversary(new DateTime('2026-12-08'));
        $this->expectException(LeaveAllocationServiceException::class);
        $this->expectExceptionMessage('Marriage Anniversary Leave can only be taken on 2027-12-08');
        $this->validate(self::MARRIAGE_ANNIVERSARY, '2026-12-08');
    }

    public function testMarriageAnniversaryMissing(): void
    {
        $this->employee->setBirthday(new DateTime('1990-12-08'));
        $this->expectException(LeaveAllocationServiceException::class);
        $this->expectExceptionMessage('Marriage Anniversary Leave: no marriage anniversary on record');
        $this->validate(self::MARRIAGE_ANNIVERSARY, '2026-12-08');
    }

    public function testConfiguredLeaveTypeMissingStillChecksWithGenericName(): void
    {
        // A setting pointing to a leave type id that does not exist must not be a PHP error
        $this->missingLeaveTypeIds = [self::BIRTHDAY];
        $this->employee->setBirthday(new DateTime('1990-12-08'));
        $this->expectException(LeaveAllocationServiceException::class);
        $this->expectExceptionMessage('This leave can only be taken on 2026-12-08');
        $this->validate(self::BIRTHDAY, '2026-12-07');
    }

    public function testConfiguredWorkAnniversaryLeaveTypeMissing(): void
    {
        $this->missingLeaveTypeIds = [self::WORK_ANNIVERSARY];
        $this->expectException(LeaveAllocationServiceException::class);
        $this->expectExceptionMessage('This leave: no joined date on record');
        $this->validate(self::WORK_ANNIVERSARY, '2026-12-07');
    }

    public function testWorkAnniversaryAnyDayInMilestoneYear(): void
    {
        // 5 years on 2026-12-03: usable until 2027-12-02, across the leave period boundary
        $this->employee->setJoinedDate(new DateTime('2021-12-03'));
        $this->validate(self::WORK_ANNIVERSARY, '2026-12-03');
        $this->validate(self::WORK_ANNIVERSARY, '2027-03-15', '2027-03-19');
        $this->validate(self::WORK_ANNIVERSARY, '2027-12-02');
        $this->addToAssertionCount(1);
    }

    public function testWorkAnniversaryExpiresOnNextAnniversary(): void
    {
        $this->employee->setJoinedDate(new DateTime('2021-12-03'));
        $this->expectException(LeaveAllocationServiceException::class);
        $this->expectExceptionMessage('Work Anniversary Leave can only be taken from 2026-12-03 to 2027-12-02');
        $this->validate(self::WORK_ANNIVERSARY, '2027-12-03');
    }

    public function testWorkAnniversaryNotBeforeMilestone(): void
    {
        // Credited up to a week early; still only from the anniversary itself
        $this->employee->setJoinedDate(new DateTime('2021-12-03'));
        $this->expectException(LeaveAllocationServiceException::class);
        $this->expectExceptionMessage('Work Anniversary Leave can only be taken from 2026-12-03 to 2027-12-02');
        $this->validate(self::WORK_ANNIVERSARY, '2026-12-02');
    }

    public function testWorkAnniversaryNonMilestoneYear(): void
    {
        // 6 years on 2026-12-03: nearest milestone shown is the 5-year one
        $this->employee->setJoinedDate(new DateTime('2020-12-03'));
        $this->expectException(LeaveAllocationServiceException::class);
        $this->expectExceptionMessage('Work Anniversary Leave can only be taken from 2025-12-03 to 2026-12-02');
        $this->validate(self::WORK_ANNIVERSARY, '2026-12-07');
    }

    public function testWorkAnniversaryJoinedDateMissing(): void
    {
        $this->expectException(LeaveAllocationServiceException::class);
        $this->expectExceptionMessage('Work Anniversary Leave: no joined date on record');
        $this->validate(self::WORK_ANNIVERSARY, '2026-12-07');
    }

    private function entitlement(int $id, int $leaveTypeId, string $from, string $to, float $days, float $used): LeaveEntitlement
    {
        $leaveType = new LeaveType();
        $leaveType->setId($leaveTypeId);
        $entitlement = new LeaveEntitlement();
        $entitlement->setId($id);
        $entitlement->setEmployee($this->employee);
        $entitlement->setLeaveType($leaveType);
        $entitlement->setFromDate(new DateTime($from));
        $entitlement->setToDate(new DateTime($to));
        $entitlement->setNoOfDays($days);
        $entitlement->setDaysUsed($used);
        $entitlement->setNote('');
        return $entitlement;
    }

    public function testLapse(): void
    {
        $this->employee->setBirthday(new DateTime('1990-12-05'));
        $service = $this->createService();
        $passed = $this->entitlement(1, self::BIRTHDAY, '2026-01-02', '2027-01-01', 1, 0);
        $used = $this->entitlement(2, self::BIRTHDAY, '2025-01-02', '2026-01-01', 1, 0);
        $this->dao->method('getEntitlementsWithDaysLeft')->willReturn([$passed, $used]);
        $this->dao->method('getLinkedActiveDays')->willReturnCallback(static fn (int $id) => $id === 2 ? 1.0 : 0.0);
        $this->dao->expects($this->once())->method('saveEntitlement')->with($passed);

        // Window is Mon 2026-12-07: not lapsed on that day, lapsed the day after
        $this->assertSame([], $service->lapseDatedLeave(new DateTime('2026-12-07'), false));
        $lapsed = $service->lapseDatedLeave(new DateTime('2026-12-08'), false);
        $this->assertCount(1, $lapsed);
        $this->assertSame(1, $lapsed[0]['entitlementId']);
        $this->assertEquals(0, $passed->getNoOfDays());
        $this->assertSame('Lapsed 2026-12-08: 1 day(s)', $passed->getNote());
    }

    public function testLapseDryRunChangesNothing(): void
    {
        $this->employee->setBirthday(new DateTime('1990-12-05'));
        $service = $this->createService();
        $entitlement = $this->entitlement(1, self::BIRTHDAY, '2026-01-02', '2027-01-01', 1, 0);
        $this->dao->method('getEntitlementsWithDaysLeft')->willReturn([$entitlement]);
        $this->dao->method('getLinkedActiveDays')->willReturn(0.0);
        $this->dao->expects($this->never())->method('saveEntitlement');

        $this->assertCount(1, $service->lapseDatedLeave(new DateTime('2026-12-08'), true));
        $this->assertEquals(1, $entitlement->getNoOfDays());
    }
}
