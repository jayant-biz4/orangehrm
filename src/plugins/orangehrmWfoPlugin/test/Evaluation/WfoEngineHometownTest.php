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

use OrangeHRM\Entity\WfoDayResult;
use OrangeHRM\Wfo\Evaluation\EmployeeInputs;
use OrangeHRM\Wfo\Evaluation\EvaluationResult;
use OrangeHRM\Wfo\Evaluation\WfoEngine;
use PHPUnit\Framework\TestCase;

/**
 * Fork patch (WFO)
 *
 * Approved home-town periods excuse expected office days. Standard scenario (Tue + Thu, makeup_weeks 2,
 * January 2027).
 *
 * @group Wfo
 * @group Evaluation
 */
class WfoEngineHometownTest extends TestCase
{
    private const TUE_THU = EmployeeInputsBuilder::TUE | EmployeeInputsBuilder::THU;

    public function testExpectedDayInPeriodExcusedHometown(): void
    {
        $b = $this->standard('2027-01-12', [])->hometown('2027-01-11', '2027-01-15');
        $day = $this->evaluate($b, '2027-01-15')->days['2027-01-14'];

        $this->assertSame(WfoDayResult::STATUS_EXCUSED, $day->status);
        $this->assertSame(WfoDayResult::REASON_HOMETOWN, $day->reason);
    }

    public function testFutureDayInPeriodExcusedNotNotYet(): void
    {
        $b = $this->standard('2027-01-08', [])->hometown('2027-01-11', '2027-01-15');
        $result = $this->evaluate($b, '2027-01-08');

        $this->assertSame(WfoDayResult::STATUS_EXCUSED, $result->days['2027-01-12']->status);
        $this->assertSame(WfoDayResult::REASON_HOMETOWN, $result->days['2027-01-12']->reason);
        $this->assertSame(WfoDayResult::STATUS_NOT_YET, $result->days['2027-01-19']->status);
    }

    public function testHolidayInPeriodKeepsHolidayReason(): void
    {
        $b = $this->standard('2027-01-08', [])->hometown('2027-01-11', '2027-01-15')->holiday('2027-01-12');
        $day = $this->evaluate($b, '2027-01-15')->days['2027-01-12'];

        $this->assertSame(WfoDayResult::STATUS_EXCUSED, $day->status);
        $this->assertSame(WfoDayResult::REASON_HOLIDAY, $day->reason);
    }

    public function testFullLeaveInPeriodKeepsLeaveReason(): void
    {
        $b = $this->standard('2027-01-08', [])->hometown('2027-01-11', '2027-01-15')
            ->leave('2027-01-12', EmployeeInputs::LEAVE_FULL);
        $day = $this->evaluate($b, '2027-01-15')->days['2027-01-12'];

        $this->assertSame(WfoDayResult::STATUS_EXCUSED, $day->status);
        $this->assertSame(WfoDayResult::REASON_LEAVE, $day->reason);
    }

    public function testPendingLeaveInPeriodIsHometown(): void
    {
        $b = $this->standard('2027-01-08', [])->hometown('2027-01-11', '2027-01-15')
            ->leave('2027-01-12', EmployeeInputs::LEAVE_PENDING);
        $day = $this->evaluate($b, '2027-01-15')->days['2027-01-12'];

        $this->assertSame(WfoDayResult::STATUS_EXCUSED, $day->status);
        $this->assertSame(WfoDayResult::REASON_HOMETOWN, $day->reason);
    }

    public function testAttendedInPeriodStaysAttended(): void
    {
        $b = $this->standard('2027-01-12', [])->hometown('2027-01-11', '2027-01-15');
        $day = $this->evaluate($b, '2027-01-15')->days['2027-01-12'];

        $this->assertSame(WfoDayResult::STATUS_ATTENDED, $day->status);
        $this->assertNull($day->reason);
    }

    public function testUnscheduledOfficeDayInPeriodIsExtraAndMakesUp(): void
    {
        $b = $this->standard('2027-01-08', ['2027-01-05'])->hometown('2027-01-11', '2027-01-15')
            ->present('2027-01-13');
        $result = $this->evaluate($b, '2027-01-15');

        $this->assertSame(WfoDayResult::STATUS_EXTRA, $result->days['2027-01-13']->status);
        $this->assertSame(WfoDayResult::STATUS_MADE_UP, $result->days['2027-01-05']->status);
        $this->assertSame('2027-01-13', $result->days['2027-01-05']->makeupDay);
    }

    public function testPeriodExtendsMakeupWindow(): void
    {
        $without = $this->standard('2027-01-26', ['2027-01-05']);
        $with = $this->standard('2027-01-26', ['2027-01-05'])->hometown('2027-01-11', '2027-01-15');

        $this->assertSame('2027-01-24', $this->evaluate($without, '2027-02-05')->days['2027-01-05']->windowEnd);
        $this->assertSame('2027-01-29', $this->evaluate($with, '2027-02-05')->days['2027-01-05']->windowEnd);
    }

    private function standard(string $presentUntil, array $misses): EmployeeInputsBuilder
    {
        return (new EmployeeInputsBuilder())->presentOn('2027-01-04', $presentUntil, self::TUE_THU, $misses);
    }

    private function evaluate(EmployeeInputsBuilder $b, string $asOf): EvaluationResult
    {
        return (new WfoEngine())->evaluate($b->build(), $asOf, $asOf);
    }
}
