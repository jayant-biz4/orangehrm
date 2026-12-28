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
use OrangeHRM\Entity\WfoException;
use OrangeHRM\Wfo\Evaluation\EvaluationResult;
use OrangeHRM\Wfo\Evaluation\WfoEngine;
use PHPUnit\Framework\TestCase;

/**
 * Fork patch (WFO)
 *
 * Spec §5.2 steps 4, 6 and 7 with exceptions (plan ruling 4). Standard scenario (Tue + Thu, makeup_weeks 2,
 * January 2027); only the stated days are missed.
 *
 * @group Wfo
 * @group Evaluation
 */
class WfoEngineExceptionTest extends TestCase
{
    private const TUE_THU = EmployeeInputsBuilder::TUE | EmployeeInputsBuilder::THU;
    private const MAKEUP = WfoException::STATUS_APPROVED_MAKEUP;

    public function testS3ApprovedMakeUpOnTheNamedDate(): void
    {
        $b = $this->standard('2027-01-12', ['2027-01-05'])
            ->exception('2027-01-05', self::MAKEUP, '2027-01-08', '2027-01-05')
            ->present('2027-01-08');
        $result = $this->evaluate($b, '2027-01-12');

        $miss = $result->days['2027-01-05'];
        $this->assertSame(WfoDayResult::STATUS_MADE_UP, $miss->status);
        $this->assertSame('2027-01-08', $miss->makeupDay);
        $this->assertFalse($miss->flagNoApproval);
        $named = $result->days['2027-01-08'];
        $this->assertSame(WfoDayResult::STATUS_EXTRA, $named->status);
        $this->assertSame('2027-01-05', $named->makeupFor);
        $this->assertTrue($named->makeupNamed);
        $this->assertSame(0, $result->periods['2027-01-04']->noApprovalFlags);
    }

    public function testS4ApprovedMakeUpNeverMadeUpIsAViolationWithoutTheFlag(): void
    {
        $b = $this->standard('2027-01-26', ['2027-01-05'])
            ->exception('2027-01-05', self::MAKEUP, '2027-01-08', '2027-01-05');
        $miss = $this->evaluate($b, '2027-01-26')->days['2027-01-05'];

        $this->assertSame(WfoDayResult::STATUS_VIOLATION, $miss->status);
        $this->assertSame('2027-01-24', $miss->windowEnd);
        $this->assertTrue($miss->isFinal);
        $this->assertFalse($miss->flagNoApproval);
    }

    public function testS5WaivedIsExcused(): void
    {
        $b = $this->standard('2027-01-12', ['2027-01-05'])
            ->exception('2027-01-05', WfoException::STATUS_APPROVED_WAIVED, null, '2027-01-06');
        $result = $this->evaluate($b, '2027-01-12');

        $day = $result->days['2027-01-05'];
        $this->assertSame(WfoDayResult::STATUS_EXCUSED, $day->status);
        $this->assertSame(WfoDayResult::REASON_WAIVED, $day->reason);
        $this->assertFalse($day->flagNoApproval);
        $this->assertNull($day->windowEnd);
        $this->assertSame(0, $result->periods['2027-01-04']->noApprovalFlags);
    }

    public function testWaivedComesAfterFullDayLeaveAndBeforePendingLeave(): void
    {
        $b = $this->standard('2027-01-12', ['2027-01-05', '2027-01-07'])
            ->leave('2027-01-05', 'FULL')
            ->leave('2027-01-07', 'PENDING')
            ->exception('2027-01-05', WfoException::STATUS_APPROVED_WAIVED, null, '2027-01-06')
            ->exception('2027-01-07', WfoException::STATUS_APPROVED_WAIVED, null, '2027-01-08');
        $result = $this->evaluate($b, '2027-01-12');

        $this->assertSame(WfoDayResult::REASON_LEAVE, $result->days['2027-01-05']->reason);
        $this->assertSame(WfoDayResult::STATUS_EXCUSED, $result->days['2027-01-07']->status);
        $this->assertSame(WfoDayResult::REASON_WAIVED, $result->days['2027-01-07']->reason);
    }

    public function testS16NamedDateIsReservedForItsMiss(): void
    {
        $b = $this->standard('2027-01-12', ['2027-01-05', '2027-01-07'])
            ->exception('2027-01-07', self::MAKEUP, '2027-01-08', '2027-01-06')
            ->present('2027-01-08')
            ->present('2027-01-11');
        $result = $this->evaluate($b, '2027-01-12');

        $this->assertSame('2027-01-08', $result->days['2027-01-07']->makeupDay);
        $this->assertFalse($result->days['2027-01-07']->flagNoApproval);
        $this->assertSame('2027-01-11', $result->days['2027-01-05']->makeupDay);
        $this->assertTrue($result->days['2027-01-05']->flagNoApproval);
        $this->assertSame('2027-01-07', $result->days['2027-01-08']->makeupFor);
        $this->assertSame('2027-01-05', $result->days['2027-01-11']->makeupFor);
        $this->assertSame(1, $result->periods['2027-01-04']->noApprovalFlags);
    }

    public function testNamedDateIsReservedBeforeEarlierCandidatesAreMatched(): void
    {
        // Mon 11 would go to Tue 5 (same window end, earlier miss); Fri 15 is Tue 5's named date, so Mon 11
        // goes to Thu 7 instead.
        $b = $this->standard('2027-01-18', ['2027-01-05', '2027-01-07'])
            ->exception('2027-01-05', self::MAKEUP, '2027-01-15', '2027-01-06')
            ->present('2027-01-11')
            ->present('2027-01-15');
        $result = $this->evaluate($b, '2027-01-18');

        $this->assertSame('2027-01-15', $result->days['2027-01-05']->makeupDay);
        $this->assertSame('2027-01-11', $result->days['2027-01-07']->makeupDay);
    }

    public function testS16aNamedDateNotAttendedFallsBackToTheEarliestWindowEnd(): void
    {
        $b = $this->standard('2027-01-26', ['2027-01-05', '2027-01-12'])
            ->exception('2027-01-05', self::MAKEUP, '2027-01-08', '2027-01-05')
            ->present('2027-01-18')
            ->present('2027-01-25');
        $result = $this->evaluate($b, '2027-01-26');

        $this->assertSame('2027-01-18', $result->days['2027-01-05']->makeupDay);
        $this->assertSame('2027-01-25', $result->days['2027-01-12']->makeupDay);
    }

    public function testS20CancelledApprovalIsAPlainMiss(): void
    {
        $b = $this->standard('2027-01-12', ['2027-01-05'])
            ->exception('2027-01-05', WfoException::STATUS_CANCELLED, '2027-01-08', '2027-01-05');
        $miss = $this->evaluate($b, '2027-01-12')->days['2027-01-05'];

        $this->assertSame(WfoDayResult::STATUS_MISSED_OPEN, $miss->status);
        $this->assertTrue($miss->flagNoApproval);
        $this->assertSame('2027-01-24', $miss->windowEnd);
    }

    public function testPendingChangesNothing(): void
    {
        $b = $this->standard('2027-01-12', ['2027-01-05', '2027-01-07'])
            ->exception('2027-01-05', WfoException::STATUS_PENDING)
            ->exception('2027-01-07', WfoException::STATUS_PENDING, '2027-01-08')
            ->present('2027-01-08');
        $result = $this->evaluate($b, '2027-01-12');

        $this->assertSame(WfoDayResult::STATUS_MISSED_OPEN, $result->days['2027-01-07']->status);
        $this->assertTrue($result->days['2027-01-07']->flagNoApproval);
        $this->assertSame('2027-01-08', $result->days['2027-01-05']->makeupDay);
        $this->assertTrue($result->days['2027-01-05']->flagNoApproval);
        $this->assertFalse($result->days['2027-01-08']->makeupNamed);
    }

    public function testFr79NamedDateBecomesAHolidayAndTheMissFallsBack(): void
    {
        $b = $this->standard('2027-01-12', ['2027-01-05'])
            ->exception('2027-01-05', self::MAKEUP, '2027-01-08', '2027-01-05')
            ->holiday('2027-01-08')
            ->present('2027-01-11');
        $miss = $this->evaluate($b, '2027-01-12')->days['2027-01-05'];

        $this->assertSame(WfoDayResult::STATUS_MADE_UP, $miss->status);
        $this->assertSame('2027-01-11', $miss->makeupDay);
        $this->assertFalse($miss->flagNoApproval);
    }

    public function testMakeUpBeforeWithTheSettingAndAnApproval(): void
    {
        $b = $this->allowBefore('1')->exception('2027-01-07', self::MAKEUP, '2027-01-04', '2027-01-03');
        $result = $this->evaluate($b, '2027-01-12');

        $this->assertSame(WfoDayResult::STATUS_MADE_UP, $result->days['2027-01-07']->status);
        $this->assertSame('2027-01-04', $result->days['2027-01-07']->makeupDay);
        $this->assertSame('2027-01-07', $result->days['2027-01-04']->makeupFor);
        $this->assertTrue($result->days['2027-01-04']->makeupNamed);
    }

    public function testMakeUpBeforeAppliesToAnyEarlierCandidateOnceApproved(): void
    {
        $b = $this->allowBefore('1')
            ->present('2027-01-06')
            ->exception('2027-01-07', self::MAKEUP, '2027-01-08', '2027-01-05');
        $result = $this->evaluate($b, '2027-01-12');

        $this->assertSame('2027-01-06', $result->days['2027-01-07']->makeupDay);
        $this->assertNull($result->days['2027-01-04']->makeupFor);
    }

    /**
     * @dataProvider notMatchedBeforeProvider
     */
    public function testMakeUpBeforeNotMatched(string $setting, string $status, ?string $decidedOn): void
    {
        $b = $this->allowBefore($setting)->exception('2027-01-07', $status, '2027-01-04', $decidedOn);
        $result = $this->evaluate($b, '2027-01-12');

        $this->assertSame(WfoDayResult::STATUS_MISSED_OPEN, $result->days['2027-01-07']->status);
        $this->assertNull($result->days['2027-01-04']->makeupFor);
    }

    public function notMatchedBeforeProvider(): array
    {
        return [
            'setting off' => ['0', self::MAKEUP, '2027-01-03'],
            'pending' => ['1', WfoException::STATUS_PENDING, null],
            'cancelled' => ['1', WfoException::STATUS_CANCELLED, '2027-01-03'],
            'approved on the candidate date' => ['1', self::MAKEUP, '2027-01-04'],
            'approved after the candidate date' => ['1', self::MAKEUP, '2027-01-05'],
        ];
    }

    public function testMakeUpBeforeNeedsAnExceptionEvenWithTheSettingOn(): void
    {
        $result = $this->evaluate($this->allowBefore('1'), '2027-01-12');
        $this->assertSame(WfoDayResult::STATUS_MISSED_OPEN, $result->days['2027-01-07']->status);
        $this->assertNull($result->days['2027-01-04']->makeupFor);
    }

    public function testMakeUpBeforeReadsTheSettingOnTheMissDate(): void
    {
        $b = (new EmployeeInputsBuilder())
            ->presentOn('2027-01-04', '2027-01-12', self::TUE_THU, ['2027-01-07'])
            ->present('2027-01-04')
            ->setting('allow_makeup_before', '0')
            ->setting('allow_makeup_before', '1', '2027-01-05')
            ->exception('2027-01-07', self::MAKEUP, '2027-01-04', '2027-01-03');
        // Off on the candidate date (Mon 4), on on the miss date (Thu 7): the miss date decides.
        $this->assertSame('2027-01-04', $this->evaluate($b, '2027-01-12')->days['2027-01-07']->makeupDay);
    }

    /**
     * Thu 7 missed, present Mon 4 (before it), `allow_makeup_before` = $setting.
     */
    private function allowBefore(string $setting): EmployeeInputsBuilder
    {
        return $this->standard('2027-01-12', ['2027-01-07'])
            ->present('2027-01-04')
            ->setting('allow_makeup_before', $setting);
    }

    /**
     * Standard scenario present on every Tue and Thu from 4 Jan to $presentUntil, except $misses.
     */
    private function standard(string $presentUntil, array $misses): EmployeeInputsBuilder
    {
        return (new EmployeeInputsBuilder())->presentOn('2027-01-04', $presentUntil, self::TUE_THU, $misses);
    }

    private function evaluate(EmployeeInputsBuilder $b, string $asOf): EvaluationResult
    {
        return (new WfoEngine())->evaluate($b->build(), $asOf, $asOf);
    }
}
