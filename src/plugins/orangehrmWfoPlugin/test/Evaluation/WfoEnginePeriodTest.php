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

use OrangeHRM\Entity\WfoPeriodResult;
use OrangeHRM\Wfo\Evaluation\EvaluationResult;
use OrangeHRM\Wfo\Evaluation\PeriodResult;
use OrangeHRM\Wfo\Evaluation\WfoEngine;
use PHPUnit\Framework\TestCase;

/**
 * Fork patch (WFO)
 *
 * Spec §5.2 step 9, FIXED weekly periods (Monday to Sunday). Standard scenario, January 2027.
 * Ruling A: only the stated days are missed.
 *
 * @group Wfo
 * @group Evaluation
 */
class WfoEnginePeriodTest extends TestCase
{
    private const TUE_THU = EmployeeInputsBuilder::TUE | EmployeeInputsBuilder::THU;

    public function testS1EndedWeekIsCompliant(): void
    {
        $period = $this->period($this->standard('2027-01-12'), '2027-01-12', '2027-01-04');
        $this->assertSame('2027-01-10', $period->periodEnd);
        $this->assertSame(10, $period->policyVersionId);
        $this->assertSame(2, $period->required);
        $this->assertSame(2, $period->achieved);
        $this->assertSame(0, $period->excused);
        $this->assertSame(WfoPeriodResult::STATUS_COMPLIANT, $period->status);
        $this->assertTrue($period->isFinal);
        $this->assertNull($period->pace);
        $this->assertNull($period->coverage);
    }

    public function testCurrentWeekIsInProgress(): void
    {
        $result = $this->evaluate($this->standard('2027-01-12'), '2027-01-12');
        $this->assertSame(['2027-01-04', '2027-01-11'], array_keys($result->periods));
        $period = $result->periods['2027-01-11'];
        $this->assertSame('2027-01-17', $period->periodEnd);
        $this->assertSame(WfoPeriodResult::STATUS_IN_PROGRESS, $period->status);
        $this->assertSame(2, $period->required);
        $this->assertSame(1, $period->achieved);
        $this->assertFalse($period->isFinal);
    }

    public function testS14JoinedMidWeek(): void
    {
        $period = $this->period($this->standard('2027-01-12')->joined('2027-01-06'), '2027-01-12', '2027-01-04');
        $this->assertSame(1, $period->required);
        $this->assertSame(1, $period->achieved);
        $this->assertSame(WfoPeriodResult::STATUS_COMPLIANT, $period->status);
    }

    public function testS7FullLeaveIsExcused(): void
    {
        $b = $this->standard('2027-01-12', ['2027-01-07'])->leave('2027-01-07', 'FULL');
        $period = $this->period($b, '2027-01-12', '2027-01-04');
        $this->assertSame(1, $period->required);
        $this->assertSame(1, $period->excused);
        $this->assertSame(1, $period->achieved);
        $this->assertSame(WfoPeriodResult::STATUS_COMPLIANT, $period->status);
    }

    public function testS2MadeUpWeek(): void
    {
        // Ruling C: the period's own days decide. On Fri 8 the make-up day (Mon 11) hasn't happened yet.
        $running = $this->period($this->standard('2027-01-08', ['2027-01-05']), '2027-01-08', '2027-01-04');
        $this->assertSame(WfoPeriodResult::STATUS_IN_PROGRESS, $running->status);
        $this->assertSame(1, $running->openMisses);
        $this->assertFalse($running->isFinal);

        $b = $this->standard('2027-01-12', ['2027-01-05'])->present('2027-01-11');
        $period = $this->period($b, '2027-01-12', '2027-01-04');
        $this->assertSame(WfoPeriodResult::STATUS_COMPLIANT, $period->status);
        $this->assertSame(2, $period->required);
        $this->assertSame(2, $period->achieved);
        $this->assertSame(1, $period->madeUp);
        $this->assertSame(0, $period->openMisses);
        $this->assertSame(1, $period->noApprovalFlags);
        $this->assertTrue($period->isFinal);
    }

    public function testViolation(): void
    {
        $period = $this->period($this->standard('2027-01-26', ['2027-01-05']), '2027-01-26', '2027-01-04');
        $this->assertSame(WfoPeriodResult::STATUS_VIOLATION, $period->status);
        $this->assertSame(1, $period->violations);
        $this->assertSame(1, $period->achieved);
        $this->assertSame(1, $period->noApprovalFlags);
    }

    public function testNoValidScheduleIsNotEvaluated(): void
    {
        foreach ([
            $this->standard('2027-01-12')->noSchedule(),
            $this->standard('2027-01-12')->schedule('2027-01-04', EmployeeInputsBuilder::MON | self::TUE_THU),
        ] as $b) {
            $result = $this->evaluate($b, '2027-01-12');
            $this->assertSame(['2027-01-04', '2027-01-11'], array_keys($result->periods));
            foreach ($result->periods as $period) {
                $this->assertSame(WfoPeriodResult::STATUS_NOT_EVALUATED, $period->status);
                $this->assertSame(0, $period->required);
                $this->assertSame(0, $period->achieved);
                $this->assertSame(10, $period->policyVersionId);
            }
        }
    }

    public function testS18EachWeekHasItsOwnVersion(): void
    {
        $mwf = EmployeeInputsBuilder::MON | EmployeeInputsBuilder::WED | EmployeeInputsBuilder::FRI;
        $b = $this->standard('2027-01-17')->presentOn('2027-01-18', '2027-01-24', $mwf);
        $b->policyFrom('2027-01-18', 2, 20, 3, $mwf);
        $result = $this->evaluate($b, '2027-01-27');

        $this->assertSame(2, $result->periods['2027-01-11']->required);
        $this->assertSame(10, $result->periods['2027-01-11']->policyVersionId);
        $this->assertSame(3, $result->periods['2027-01-18']->required);
        $this->assertSame(3, $result->periods['2027-01-18']->achieved);
        $this->assertSame(20, $result->periods['2027-01-18']->policyVersionId);
        $this->assertSame(WfoPeriodResult::STATUS_COMPLIANT, $result->periods['2027-01-18']->status);
    }

    public function testNoPeriodsForExemptPostingOrFlexWeeks(): void
    {
        $exempt = $this->standard('2027-01-17')->exempt('2027-01-18');
        $this->assertSame(['2027-01-04', '2027-01-11'], array_keys($this->evaluate($exempt, '2027-01-27')->periods));

        $posting = $this->standard('2027-01-10')->posting('2027-01-11', '2027-01-17');
        $this->assertSame(['2027-01-04', '2027-01-18'], array_keys($this->evaluate($posting, '2027-01-18')->periods));

        $flex = $this->standard('2027-01-17')->policyFrom('2027-01-18', 3, 30, 2, 0, 'FLEX');
        $this->assertSame(['2027-01-04', '2027-01-11'], array_keys($this->evaluate($flex, '2027-01-27')->periods));
    }

    public function testPendingLeaveKeepsTheWeekInProgress(): void
    {
        // Ruling N: pending leave can still be rejected.
        $b = $this->standard('2027-01-12', ['2027-01-07'])->leave('2027-01-07', 'PENDING');
        $period = $this->period($b, '2027-01-12', '2027-01-04');
        $this->assertSame(1, $period->excused);
        $this->assertSame(1, $period->required);
        $this->assertTrue($period->isFinal);
        $this->assertSame(WfoPeriodResult::STATUS_IN_PROGRESS, $period->status);
    }

    public function testTerminationInsideAWindowMakesTheEndedWeekNotEvaluated(): void
    {
        // Ruling O; ruling Q: the TERMINATED miss's flag isn't counted.
        $b = $this->standard('2027-01-15', ['2027-01-05'])->terminated('2027-01-15');
        $period = $this->period($b, '2027-01-27', '2027-01-04');
        $this->assertTrue($period->isFinal);
        $this->assertSame(WfoPeriodResult::STATUS_NOT_EVALUATED, $period->status);
        $this->assertSame(0, $period->violations);
        $this->assertSame(0, $period->noApprovalFlags);
    }

    public function testWeekWithEveryScheduledDayPostedIsCompliantWithNothingRequired(): void
    {
        // Ruling P: Mon 11 and Fri 15 are still obliged work days.
        $b = $this->standard('2027-01-19')->posting('2027-01-12', '2027-01-14');
        $period = $this->period($b, '2027-01-19', '2027-01-11');
        $this->assertSame(0, $period->required);
        $this->assertSame(0, $period->achieved);
        $this->assertSame(WfoPeriodResult::STATUS_COMPLIANT, $period->status);
    }

    private function standard(string $presentUntil, array $misses = []): EmployeeInputsBuilder
    {
        return (new EmployeeInputsBuilder())->presentOn('2027-01-04', $presentUntil, self::TUE_THU, $misses);
    }

    private function period(EmployeeInputsBuilder $b, string $asOf, string $monday): PeriodResult
    {
        $periods = $this->evaluate($b, $asOf)->periods;
        $this->assertArrayHasKey($monday, $periods, "no period for $monday");
        $this->assertSame($monday, $periods[$monday]->periodStart);
        return $periods[$monday];
    }

    private function evaluate(EmployeeInputsBuilder $b, string $asOf): EvaluationResult
    {
        return (new WfoEngine())->evaluate($b->build(), $asOf, $asOf);
    }
}
