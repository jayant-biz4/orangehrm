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
use OrangeHRM\Wfo\Evaluation\EvaluationResult;
use OrangeHRM\Wfo\Evaluation\WfoEngine;
use PHPUnit\Framework\TestCase;

/**
 * Fork patch (WFO)
 *
 * Spec §5.2 steps 5–8: make-up windows, matching by earliest window end, violations.
 * Standard scenario (Tue + Thu, makeup_weeks 2, January 2027). Ruling A: only the stated days are missed.
 *
 * @group Wfo
 * @group Evaluation
 */
class WfoEngineMakeUpTest extends TestCase
{
    private const TUE_THU = EmployeeInputsBuilder::TUE | EmployeeInputsBuilder::THU;

    public function testS2MissMadeUpInsideTheWindow(): void
    {
        $b = $this->standard('2027-01-12', ['2027-01-05'])->present('2027-01-11');
        $result = $this->evaluate($b, '2027-01-12');

        $miss = $result->days['2027-01-05'];
        $this->assertSame(WfoDayResult::STATUS_MADE_UP, $miss->status);
        $this->assertSame('2027-01-11', $miss->makeupDay);
        $this->assertSame('2027-01-24', $miss->windowEnd);
        $this->assertTrue($miss->flagNoApproval);

        $extra = $result->days['2027-01-11'];
        $this->assertSame(WfoDayResult::STATUS_EXTRA, $extra->status);
        $this->assertSame('2027-01-05', $extra->makeupFor);
    }

    public function testS4ViolationOnlyOnceTheWindowEndIsFinal(): void
    {
        // Ruling 2: Sun 24 is final two work days later (Mon 25, Tue 26).
        $open = $this->evaluate($this->standard('2027-01-25', ['2027-01-05']), '2027-01-25')->days['2027-01-05'];
        $this->assertSame(WfoDayResult::STATUS_MISSED_OPEN, $open->status);
        $this->assertSame('2027-01-24', $open->windowEnd);

        $closed = $this->evaluate($this->standard('2027-01-26', ['2027-01-05']), '2027-01-26')->days['2027-01-05'];
        $this->assertSame(WfoDayResult::STATUS_VIOLATION, $closed->status);
        $this->assertNull($closed->makeupDay);
        $this->assertTrue($closed->isFinal);
        $this->assertTrue($closed->flagNoApproval);
    }

    public function testS15ModuleOffExtendsTheWindowByCalendarDays(): void
    {
        $b = $this->standard('2027-01-12', ['2027-01-05'])->moduleOff('2027-01-11', '2027-01-17');
        $this->assertSame('2027-01-31', $this->evaluate($b, '2027-01-12')->days['2027-01-05']->windowEnd);
    }

    public function testHolidaysExtendTheWindowByWorkDays(): void
    {
        // S21 with holidays instead of a home-town period: 24 Jan + 5 work days.
        $b = $this->standard('2027-01-10', ['2027-01-05']);
        foreach (['2027-01-11', '2027-01-12', '2027-01-13', '2027-01-14', '2027-01-15'] as $date) {
            $b->holiday($date);
        }
        $this->assertSame('2027-01-29', $this->evaluate($b, '2027-01-12')->days['2027-01-05']->windowEnd);
    }

    public function testS24OpenEndedPostingKeepsTheMissOpen(): void
    {
        // Ruling 7: the loop stops once the window end passes the range end (today + 28 = 17 Feb).
        $b = $this->standard('2027-01-10', ['2027-01-05'])->posting('2027-01-11');
        $miss = $this->evaluate($b, '2027-01-20')->days['2027-01-05'];
        $this->assertSame(WfoDayResult::STATUS_MISSED_OPEN, $miss->status);
        $this->assertGreaterThan('2027-02-17', $miss->windowEnd);
    }

    public function testEarliestWindowEndFirst(): void
    {
        // S16a without the named date: Tue 5 (window 24 Jan) and Tue 12 (window 31 Jan).
        $b = $this->standard('2027-01-26', ['2027-01-05', '2027-01-12'])
            ->present('2027-01-18')
            ->present('2027-01-25');
        $result = $this->evaluate($b, '2027-01-26');
        $this->assertSame(WfoDayResult::STATUS_MADE_UP, $result->days['2027-01-05']->status);
        $this->assertSame('2027-01-18', $result->days['2027-01-05']->makeupDay);
        $this->assertSame(WfoDayResult::STATUS_MADE_UP, $result->days['2027-01-12']->status);
        $this->assertSame('2027-01-25', $result->days['2027-01-12']->makeupDay);
        $this->assertSame('2027-01-05', $result->days['2027-01-18']->makeupFor);
        $this->assertSame('2027-01-12', $result->days['2027-01-25']->makeupFor);
    }

    public function testCandidateAfterAWindowEndGoesToTheLaterMiss(): void
    {
        $b = $this->standard('2027-01-27', ['2027-01-05', '2027-01-14'])->present('2027-01-25');
        $result = $this->evaluate($b, '2027-01-27');
        $this->assertSame('2027-01-24', $result->days['2027-01-05']->windowEnd);
        $this->assertSame('2027-01-31', $result->days['2027-01-14']->windowEnd);
        $this->assertSame(WfoDayResult::STATUS_MADE_UP, $result->days['2027-01-14']->status);
        $this->assertSame('2027-01-25', $result->days['2027-01-14']->makeupDay);
        $this->assertSame(WfoDayResult::STATUS_VIOLATION, $result->days['2027-01-05']->status);
    }

    public function testLaterMissWithTheEarlierWindowEndIsMatchedFirst(): void
    {
        // The holiday on Wed 6 lies only in Tue 5's window: Tue 5 → Mon 25, Thu 7 → Sun 24.
        $b = $this->standard('2027-01-12', ['2027-01-05', '2027-01-07'])
            ->holiday('2027-01-06')
            ->present('2027-01-11');
        $result = $this->evaluate($b, '2027-01-12');
        $this->assertSame('2027-01-25', $result->days['2027-01-05']->windowEnd);
        $this->assertSame('2027-01-24', $result->days['2027-01-07']->windowEnd);
        $this->assertSame('2027-01-07', $result->days['2027-01-11']->makeupFor);
        $this->assertSame(WfoDayResult::STATUS_MADE_UP, $result->days['2027-01-07']->status);
        $this->assertSame(WfoDayResult::STATUS_MISSED_OPEN, $result->days['2027-01-05']->status);
    }

    public function testNoViolationWhileNoPresenceSourceCanRecordInsideTheWindow(): void
    {
        // Ruling 6: days from Thu 14 are never final, so Tue 5's window (to 24 Jan) can't close.
        $b = $this->standard('2027-01-12', ['2027-01-05'])->noPresenceSourceSince('2027-01-14');
        $miss = $this->evaluate($b, '2027-01-27')->days['2027-01-05'];
        $this->assertSame('2027-01-24', $miss->windowEnd);
        $this->assertSame(WfoDayResult::STATUS_MISSED_OPEN, $miss->status);
    }

    public function testWindowBeyondThirtyFiveDays(): void
    {
        // Ruling B: 24 Jan + 14 module-off days = 7 Feb, then + 5 work days for the holidays 25–29 Jan = Fri 12 Feb
        // (38 days after Tue 5).
        $b = $this->standard('2027-01-10', ['2027-01-05'])->moduleOff('2027-01-11', '2027-01-24');
        foreach (['2027-01-25', '2027-01-26', '2027-01-27', '2027-01-28', '2027-01-29'] as $date) {
            $b->holiday($date);
        }
        $miss = $this->evaluate($b, '2027-01-30')->days['2027-01-05'];
        $this->assertSame('2027-02-12', $miss->windowEnd);
        $this->assertSame(WfoDayResult::STATUS_MISSED_OPEN, $miss->status);
    }

    public function testTerminationInsideTheWindowIsNotEvaluated(): void
    {
        $b = $this->standard('2027-01-15', ['2027-01-05'])->terminated('2027-01-15');
        $miss = $this->evaluate($b, '2027-01-27')->days['2027-01-05'];
        $this->assertSame(WfoDayResult::STATUS_NOT_EVALUATED, $miss->status);
        $this->assertSame(WfoDayResult::REASON_TERMINATED, $miss->reason);
    }

    public function testCandidateBeforeTheMissNeverMatches(): void
    {
        $b = $this->standard('2027-01-12', ['2027-01-07'])->present('2027-01-06');
        $result = $this->evaluate($b, '2027-01-12');
        $this->assertSame(WfoDayResult::STATUS_MISSED_OPEN, $result->days['2027-01-07']->status);
        $this->assertNull($result->days['2027-01-07']->makeupDay);
        $this->assertSame(WfoDayResult::STATUS_EXTRA, $result->days['2027-01-06']->status);
        $this->assertNull($result->days['2027-01-06']->makeupFor);
    }

    /**
     * Standard scenario present on every Tue and Thu from 4 Jan to $presentUntil, except $misses.
     */
    private function standard(string $presentUntil, array $misses): EmployeeInputsBuilder
    {
        return (new EmployeeInputsBuilder())->presentOn('2027-01-04', $presentUntil, self::TUE_THU, $misses);
    }

    private function evaluate(EmployeeInputsBuilder $b, string $asOf, ?string $today = null): EvaluationResult
    {
        return (new WfoEngine())->evaluate($b->build(), $asOf, $today ?? $asOf);
    }
}
