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

namespace OrangeHRM\Tests\Wfo\Evaluation;

use OrangeHRM\Wfo\Evaluation\WfoEngine;
use PHPUnit\Framework\TestCase;

/**
 * Fork patch (WFO)
 *
 * WfoEngine::dueOn: who is due in the office on one date (Today's Schedule). Standard scenario: Weekly FIXED 2,
 * Tue + Thu from Mon 4 Jan 2027; Tue 12 Jan 2027 is a scheduled day, Wed 13 Jan is not.
 *
 * @group Wfo
 * @group Evaluation
 */
class WfoEngineDueOnTest extends TestCase
{
    private const TUE_THU = EmployeeInputsBuilder::TUE | EmployeeInputsBuilder::THU;

    private const SCHEDULE = ['why' => 'SCHEDULE', 'leavePending' => false, 'clientName' => null];

    public function testScheduledWeekdayIsDue(): void
    {
        $this->assertSame(self::SCHEDULE, $this->dueOn(new EmployeeInputsBuilder(), '2027-01-12'));
    }

    public function testOtherWeekdayIsNotDue(): void
    {
        $this->assertNull($this->dueOn(new EmployeeInputsBuilder(), '2027-01-13'));
    }

    public function testApprovedLeaveIsNotDue(): void
    {
        $this->assertNull($this->dueOn((new EmployeeInputsBuilder())->leave('2027-01-12', 'FULL'), '2027-01-12'));
    }

    public function testPendingLeaveIsDueWithLeavePending(): void
    {
        $this->assertSame(
            ['why' => 'SCHEDULE', 'leavePending' => true, 'clientName' => null],
            $this->dueOn((new EmployeeInputsBuilder())->leave('2027-01-12', 'PENDING'), '2027-01-12')
        );
    }

    public function testHolidayIsNotDue(): void
    {
        $this->assertNull($this->dueOn((new EmployeeInputsBuilder())->holiday('2027-01-12'), '2027-01-12'));
    }

    public function testHalfDayHolidayFollowsTheHalfDaySetting(): void
    {
        $b = (new EmployeeInputsBuilder())->holiday('2027-01-12', true);
        $this->assertSame(self::SCHEDULE, $this->dueOn($b, '2027-01-12'));

        $this->assertNull($this->dueOn($b->setting('half_day_excuses', '1'), '2027-01-12'));
    }

    public function testHalfLeaveOnAHalfHolidayIsNotDue(): void
    {
        $b = (new EmployeeInputsBuilder())->holiday('2027-01-12', true)->leave('2027-01-12', 'HALF');
        $this->assertNull($this->dueOn($b, '2027-01-12'));
    }

    public function testHometownIsNotDue(): void
    {
        $b = (new EmployeeInputsBuilder())->hometown('2027-01-11', '2027-01-15');
        $this->assertNull($this->dueOn($b, '2027-01-12'));
    }

    public function testWaivedExceptionIsNotDue(): void
    {
        $b = (new EmployeeInputsBuilder())->exception('2027-01-12', 'APPROVED_WAIVED', null, '2027-01-08');
        $this->assertNull($this->dueOn($b, '2027-01-12'));
    }

    public function testApprovedMakeupExceptionForTheDateIsNotDue(): void
    {
        $b = (new EmployeeInputsBuilder())->exception('2027-01-12', 'APPROVED_MAKEUP', '2027-01-15', '2027-01-08');
        $this->assertNull($this->dueOn($b, '2027-01-12'));
    }

    public function testPendingExceptionIsStillDue(): void
    {
        $b = (new EmployeeInputsBuilder())->exception('2027-01-12', 'PENDING');
        $this->assertSame(self::SCHEDULE, $this->dueOn($b, '2027-01-12'));
    }

    public function testNamedMakeupDateIsDueAsMakeup(): void
    {
        $b = (new EmployeeInputsBuilder())->exception('2027-01-12', 'APPROVED_MAKEUP', '2027-01-15', '2027-01-08');
        $this->assertSame(
            ['why' => 'MAKEUP', 'leavePending' => false, 'clientName' => null],
            $this->dueOn($b, '2027-01-15')
        );
        $this->assertSame(
            ['why' => 'MAKEUP', 'leavePending' => true, 'clientName' => null],
            $this->dueOn($b->leave('2027-01-15', 'PENDING'), '2027-01-15')
        );
    }

    public function testMakeupDateOfAPendingExceptionIsNotDue(): void
    {
        $b = (new EmployeeInputsBuilder())->exception('2027-01-12', 'PENDING', '2027-01-15');
        $this->assertNull($this->dueOn($b, '2027-01-15'));
    }

    public function testPostingOnAWorkingDayIsDueAtTheClient(): void
    {
        $b = (new EmployeeInputsBuilder())->posting('2027-01-11', '2027-01-17', 'Northwind Traders');
        $posting = ['why' => 'POSTING', 'leavePending' => false, 'clientName' => 'Northwind Traders'];
        $this->assertSame($posting, $this->dueOn($b, '2027-01-12'));
        $this->assertSame($posting, $this->dueOn($b, '2027-01-13'));
    }

    public function testPostingOnANonWorkingDayIsNotDue(): void
    {
        $b = (new EmployeeInputsBuilder())->posting('2027-01-11', '2027-01-17', 'Northwind Traders');
        $this->assertNull($this->dueOn($b, '2027-01-16'));
    }

    public function testPostingDayOnLeaveIsNotDue(): void
    {
        $b = (new EmployeeInputsBuilder())->posting('2027-01-11', '2027-01-17')->leave('2027-01-12', 'FULL');
        $this->assertNull($this->dueOn($b, '2027-01-12'));
    }

    public function testBeforeGoLiveIsNotDue(): void
    {
        $b = (new EmployeeInputsBuilder())->policyFrom('2026-12-28', 1, 9, 2, self::TUE_THU);
        $this->assertNull($this->dueOn($b, '2026-12-29'));
        $this->assertSame(self::SCHEDULE, $this->dueOn($b, '2027-01-05'));
    }

    public function testModuleOffIsNotDue(): void
    {
        $b = (new EmployeeInputsBuilder())->moduleOff('2027-01-11', '2027-01-15');
        $this->assertNull($this->dueOn($b, '2027-01-12'));
    }

    public function testTerminatedIsNotDue(): void
    {
        $b = (new EmployeeInputsBuilder())->terminated('2027-01-08');
        $this->assertNull($this->dueOn($b, '2027-01-12'));
    }

    public function testFlexVersionIsNotDue(): void
    {
        $b = (new EmployeeInputsBuilder())->policyFrom('2027-01-11', 2, 20, 2, self::TUE_THU, 'FLEX');
        $this->assertNull($this->dueOn($b, '2027-01-12'));
    }

    public function testExemptIsNotDue(): void
    {
        $this->assertNull($this->dueOn((new EmployeeInputsBuilder())->exempt('2027-01-11'), '2027-01-12'));
    }

    public function testInvalidScheduleIsNotDue(): void
    {
        $b = (new EmployeeInputsBuilder())->schedule('2027-01-11', EmployeeInputsBuilder::TUE);
        $this->assertNull($this->dueOn($b, '2027-01-12'));
    }

    public function testNoPresenceSourceIsStillDue(): void
    {
        $b = (new EmployeeInputsBuilder())->noPresenceSourceSince('1970-01-01');
        $this->assertSame(self::SCHEDULE, $this->dueOn($b, '2027-01-12'));
    }

    private function dueOn(EmployeeInputsBuilder $b, string $date): ?array
    {
        return (new WfoEngine())->dueOn($b->build(), $date);
    }
}
