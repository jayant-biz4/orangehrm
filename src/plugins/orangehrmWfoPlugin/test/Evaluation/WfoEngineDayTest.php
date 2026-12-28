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
use OrangeHRM\Wfo\Evaluation\DayResult;
use OrangeHRM\Wfo\Evaluation\EvaluationResult;
use OrangeHRM\Wfo\Evaluation\WfoEngine;
use PHPUnit\Framework\TestCase;

/**
 * Fork patch (WFO)
 *
 * Spec §5.2 steps 1–4 with the requirement scenarios (January 2027, Mondays 4, 11, 18, 25).
 * Ruling A: only the stated days are missed; every other expected day of the asserted weeks is present.
 *
 * @group Wfo
 * @group Evaluation
 */
class WfoEngineDayTest extends TestCase
{
    private const TUE_THU = EmployeeInputsBuilder::TUE | EmployeeInputsBuilder::THU;

    public function testS1PresentDaysAreAttended(): void
    {
        $b = $this->presentOn(new EmployeeInputsBuilder(), '2027-01-04', '2027-01-12', self::TUE_THU);
        $result = $this->evaluate($b, '2027-01-12');
        $this->assertDay($result, '2027-01-05', WfoDayResult::STATUS_ATTENDED, null, WfoDayResult::EXPECTED_SCHEDULED, WfoDayResult::SOURCE_DEVICE);
        $this->assertDay($result, '2027-01-07', WfoDayResult::STATUS_ATTENDED, null, WfoDayResult::EXPECTED_SCHEDULED, WfoDayResult::SOURCE_DEVICE);
        $day = $result->days['2027-01-05'];
        $this->assertSame(10, $day->policyVersionId);
        $this->assertSame('09:00:00', $day->deviceIn);
        $this->assertSame('18:00:00', $day->deviceOut);
        $this->assertTrue($day->isFinal);
    }

    public function testS6HolidayIsExcused(): void
    {
        $b = $this->presentOn(new EmployeeInputsBuilder(), '2027-01-04', '2027-01-12', self::TUE_THU, ['2027-01-05'])
            ->holiday('2027-01-05');
        $result = $this->evaluate($b, '2027-01-12');
        $this->assertDay($result, '2027-01-05', WfoDayResult::STATUS_EXCUSED, WfoDayResult::REASON_HOLIDAY, WfoDayResult::EXPECTED_SCHEDULED, null);
    }

    public function testS7FullLeaveIsExcused(): void
    {
        $b = $this->presentOn(new EmployeeInputsBuilder(), '2027-01-04', '2027-01-12', self::TUE_THU, ['2027-01-07'])
            ->leave('2027-01-07', 'FULL');
        $result = $this->evaluate($b, '2027-01-12');
        $this->assertDay($result, '2027-01-07', WfoDayResult::STATUS_EXCUSED, WfoDayResult::REASON_LEAVE, WfoDayResult::EXPECTED_SCHEDULED, null);
    }

    public function testPendingLeaveIsExcusedPending(): void
    {
        $b = $this->presentOn(new EmployeeInputsBuilder(), '2027-01-04', '2027-01-12', self::TUE_THU, ['2027-01-07'])
            ->leave('2027-01-07', 'PENDING');
        $result = $this->evaluate($b, '2027-01-12');
        $this->assertDay($result, '2027-01-07', WfoDayResult::STATUS_EXCUSED_PENDING, WfoDayResult::REASON_LEAVE, WfoDayResult::EXPECTED_SCHEDULED, null);
    }

    public function testS8HalfDayLeaveIsAMissByDefault(): void
    {
        $b = $this->presentOn(new EmployeeInputsBuilder(), '2027-01-04', '2027-01-12', self::TUE_THU, ['2027-01-07'])
            ->leave('2027-01-07', 'HALF');
        $result = $this->evaluate($b, '2027-01-12');
        $this->assertDay($result, '2027-01-07', WfoDayResult::STATUS_MISSED_OPEN, null, WfoDayResult::EXPECTED_SCHEDULED, null);
        $this->assertSame('2027-01-24', $result->days['2027-01-07']->windowEnd);
        $this->assertTrue($result->days['2027-01-07']->flagNoApproval);
    }

    public function testS8HalfDayLeaveExcusesWhenSettingOn(): void
    {
        $b = $this->presentOn(new EmployeeInputsBuilder(), '2027-01-04', '2027-01-12', self::TUE_THU, ['2027-01-07'])
            ->leave('2027-01-07', 'HALF')
            ->setting('half_day_excuses', '1');
        $result = $this->evaluate($b, '2027-01-12');
        $this->assertDay($result, '2027-01-07', WfoDayResult::STATUS_EXCUSED, WfoDayResult::REASON_LEAVE, WfoDayResult::EXPECTED_SCHEDULED, null);
    }

    public function testHalfDayHolidayIsAMissByDefault(): void
    {
        $b = $this->presentOn(new EmployeeInputsBuilder(), '2027-01-04', '2027-01-12', self::TUE_THU, ['2027-01-07'])
            ->holiday('2027-01-07', true);
        $result = $this->evaluate($b, '2027-01-12');
        $this->assertDay($result, '2027-01-07', WfoDayResult::STATUS_MISSED_OPEN, null, WfoDayResult::EXPECTED_SCHEDULED, null);
    }

    public function testHalfDayHolidayExcusesWhenSettingOn(): void
    {
        $b = $this->presentOn(new EmployeeInputsBuilder(), '2027-01-04', '2027-01-12', self::TUE_THU, ['2027-01-07'])
            ->holiday('2027-01-07', true)
            ->setting('half_day_excuses', '1');
        $result = $this->evaluate($b, '2027-01-12');
        $this->assertDay($result, '2027-01-07', WfoDayResult::STATUS_EXCUSED, WfoDayResult::REASON_HOLIDAY, WfoDayResult::EXPECTED_SCHEDULED, null);
    }

    public function testS10CorrectionMakesTheDayAttendedManual(): void
    {
        $b = $this->presentOn(new EmployeeInputsBuilder(), '2027-01-04', '2027-01-12', self::TUE_THU, ['2027-01-05'])
            ->correction('2027-01-05', true);
        $result = $this->evaluate($b, '2027-01-12');
        $this->assertDay($result, '2027-01-05', WfoDayResult::STATUS_ATTENDED_MANUAL, null, WfoDayResult::EXPECTED_SCHEDULED, WfoDayResult::SOURCE_MANUAL);
    }

    public function testCorrectionAbsentOverridesDevicePresence(): void
    {
        $b = $this->presentOn(new EmployeeInputsBuilder(), '2027-01-04', '2027-01-12', self::TUE_THU)
            ->correction('2027-01-05', false);
        $result = $this->evaluate($b, '2027-01-12');
        $this->assertDay($result, '2027-01-05', WfoDayResult::STATUS_MISSED_OPEN, null, WfoDayResult::EXPECTED_SCHEDULED, null);
    }

    public function testS14JoinedMidWeek(): void
    {
        $b = $this->presentOn(new EmployeeInputsBuilder(), '2027-01-04', '2027-01-12', self::TUE_THU)
            ->joined('2027-01-06');
        $result = $this->evaluate($b, '2027-01-12');
        $this->assertArrayNotHasKey('2027-01-05', $result->days);
        $this->assertDay($result, '2027-01-07', WfoDayResult::STATUS_ATTENDED, null, WfoDayResult::EXPECTED_SCHEDULED, WfoDayResult::SOURCE_DEVICE);
    }

    public function testS18PolicyChangeUsesTheNewScheduleFromItsDate(): void
    {
        $mwf = EmployeeInputsBuilder::MON | EmployeeInputsBuilder::WED | EmployeeInputsBuilder::FRI;
        $b = new EmployeeInputsBuilder();
        $this->presentOn($b, '2027-01-04', '2027-01-17', self::TUE_THU);
        $this->presentOn($b, '2027-01-18', '2027-01-24', $mwf);
        $b->policyFrom('2027-01-18', 2, 20, 3, $mwf);
        $result = $this->evaluate($b, '2027-01-24');

        $this->assertSame(
            ['2027-01-05', '2027-01-07', '2027-01-12', '2027-01-14', '2027-01-18', '2027-01-20', '2027-01-22'],
            $this->expectedDates($result, '2027-01-04', '2027-01-24')
        );
        $this->assertArrayNotHasKey('2027-01-21', $result->days);
        $this->assertSame(10, $result->days['2027-01-14']->policyVersionId);
        $this->assertSame(20, $result->days['2027-01-18']->policyVersionId);
    }

    public function testS24ClientPostingRemovesExpectedDays(): void
    {
        $b = $this->presentOn(new EmployeeInputsBuilder(), '2027-01-04', '2027-01-10', self::TUE_THU)
            ->posting('2027-01-11');
        $result = $this->evaluate($b, '2027-01-20');
        $this->assertSame(['2027-01-05', '2027-01-07'], $this->expectedDates($result, '2027-01-04', '2027-02-17'));
    }

    public function testExemptRemovesExpectedDays(): void
    {
        $b = $this->presentOn(new EmployeeInputsBuilder(), '2027-01-04', '2027-01-17', self::TUE_THU)
            ->exempt('2027-01-18');
        $result = $this->evaluate($b, '2027-01-20');
        $this->assertSame(
            ['2027-01-05', '2027-01-07', '2027-01-12', '2027-01-14'],
            $this->expectedDates($result, '2027-01-04', '2027-02-17')
        );
    }

    public function testS15ModuleOffWritesNoRows(): void
    {
        $b = $this->presentOn(new EmployeeInputsBuilder(), '2027-01-04', '2027-01-24', self::TUE_THU)
            ->present('2027-01-13')
            ->moduleOff('2027-01-11', '2027-01-17');
        $result = $this->evaluate($b, '2027-01-24');
        foreach (array_keys($result->days) as $date) {
            $this->assertFalse($date >= '2027-01-11' && $date <= '2027-01-17', "row on $date");
        }
        $this->assertDay($result, '2027-01-07', WfoDayResult::STATUS_ATTENDED, null, WfoDayResult::EXPECTED_SCHEDULED, WfoDayResult::SOURCE_DEVICE);
        $this->assertDay($result, '2027-01-19', WfoDayResult::STATUS_ATTENDED, null, WfoDayResult::EXPECTED_SCHEDULED, WfoDayResult::SOURCE_DEVICE);
    }

    public function testNoRowsAfterTermination(): void
    {
        $b = $this->presentOn(new EmployeeInputsBuilder(), '2027-01-04', '2027-01-24', self::TUE_THU)
            ->present('2027-01-13')
            ->terminated('2027-01-08');
        $result = $this->evaluate($b, '2027-01-24');
        $this->assertNotEmpty($result->days);
        $this->assertLessThanOrEqual('2027-01-08', max(array_keys($result->days)));
        $this->assertDay($result, '2027-01-07', WfoDayResult::STATUS_ATTENDED, null, WfoDayResult::EXPECTED_SCHEDULED, WfoDayResult::SOURCE_DEVICE);
    }

    public function testPresentOnAnUnscheduledWorkDayIsExtra(): void
    {
        $b = $this->presentOn(new EmployeeInputsBuilder(), '2027-01-04', '2027-01-12', self::TUE_THU)
            ->present('2027-01-06');
        $result = $this->evaluate($b, '2027-01-12');
        $this->assertDay($result, '2027-01-06', WfoDayResult::STATUS_EXTRA, null, WfoDayResult::EXPECTED_NONE, WfoDayResult::SOURCE_DEVICE);
        $this->assertNull($result->days['2027-01-06']->makeupFor);
    }

    public function testWebOnlyIsNotPresence(): void
    {
        $b = (new EmployeeInputsBuilder())->present('2027-01-07')->webOnly('2027-01-05')->webOnly('2027-01-06');
        $result = $this->evaluate($b, '2027-01-08');
        $this->assertDay($result, '2027-01-05', WfoDayResult::STATUS_MISSED_OPEN, null, WfoDayResult::EXPECTED_SCHEDULED, null);
        $this->assertTrue($result->days['2027-01-05']->webPunchOnly);
        $this->assertArrayNotHasKey('2027-01-06', $result->days);
    }

    public function testFutureExpectedDaysAreNotYetUpToTodayPlus28(): void
    {
        $b = (new EmployeeInputsBuilder())->present('2027-01-05');
        $result = $this->evaluate($b, '2027-01-06', '2027-01-06');
        $this->assertDay($result, '2027-01-05', WfoDayResult::STATUS_ATTENDED, null, WfoDayResult::EXPECTED_SCHEDULED, WfoDayResult::SOURCE_DEVICE);
        $this->assertFalse($result->days['2027-01-05']->isFinal);
        $this->assertDay($result, '2027-01-07', WfoDayResult::STATUS_NOT_YET, null, WfoDayResult::EXPECTED_SCHEDULED, null);
        $this->assertDay($result, '2027-02-02', WfoDayResult::STATUS_NOT_YET, null, WfoDayResult::EXPECTED_SCHEDULED, null);
        $this->assertArrayNotHasKey('2027-02-04', $result->days);
        $this->assertSame('2027-02-02', max(array_keys($result->days)));
        $this->assertFalse($result->days['2027-01-07']->isFinal);
    }

    public function testExpectedFutureDayWithPresenceIsAttended(): void
    {
        $b = (new EmployeeInputsBuilder())->present('2027-01-05')->present('2027-01-07');
        $result = $this->evaluate($b, '2027-01-06', '2027-01-07');
        $this->assertDay($result, '2027-01-07', WfoDayResult::STATUS_ATTENDED, null, WfoDayResult::EXPECTED_SCHEDULED, WfoDayResult::SOURCE_DEVICE);
    }

    public function testS19FinalityCountsSettlingWorkDays(): void
    {
        $b = $this->presentOn(new EmployeeInputsBuilder(), '2027-01-04', '2027-01-11', self::TUE_THU);
        $this->assertFalse($this->evaluate($b, '2027-01-08')->days['2027-01-07']->isFinal);
        $this->assertTrue($this->evaluate($b, '2027-01-11')->days['2027-01-07']->isFinal);
    }

    public function testNoPresenceSourceLeavesMissesNotEvaluated(): void
    {
        $b = $this->presentOn(new EmployeeInputsBuilder(), '2027-01-04', '2027-01-10', self::TUE_THU)
            ->holiday('2027-01-14')
            ->noPresenceSourceSince('2027-01-11');
        $result = $this->evaluate($b, '2027-01-20');
        $this->assertDay($result, '2027-01-12', WfoDayResult::STATUS_NOT_EVALUATED, WfoDayResult::REASON_NO_PRESENCE_SOURCE, WfoDayResult::EXPECTED_SCHEDULED, null);
        $this->assertFalse($result->days['2027-01-12']->isFinal);
        $this->assertDay($result, '2027-01-14', WfoDayResult::STATUS_EXCUSED, WfoDayResult::REASON_HOLIDAY, WfoDayResult::EXPECTED_SCHEDULED, null);
        $this->assertDay($result, '2027-01-07', WfoDayResult::STATUS_ATTENDED, null, WfoDayResult::EXPECTED_SCHEDULED, WfoDayResult::SOURCE_DEVICE);
    }

    public function testNoScheduleWritesNoDayRows(): void
    {
        $b = $this->presentOn(new EmployeeInputsBuilder(), '2027-01-04', '2027-01-12', self::TUE_THU)
            ->present('2027-01-06')
            ->noSchedule();
        $this->assertSame([], $this->evaluate($b, '2027-01-12')->days);
    }

    public function testWrongDayCountWritesNoDayRows(): void
    {
        $b = $this->presentOn(new EmployeeInputsBuilder(), '2027-01-04', '2027-01-12', self::TUE_THU)
            ->schedule('2027-01-04', EmployeeInputsBuilder::MON | self::TUE_THU);
        $this->assertSame([], $this->evaluate($b, '2027-01-12')->days);
    }

    public function testExemptFromGoLiveWritesNothing(): void
    {
        $b = (new EmployeeInputsBuilder())->exempt('2027-01-04');
        $result = $this->evaluate($b, '2027-01-12');
        $this->assertSame([], $result->days);
        $this->assertSame([], $result->periods);
    }

    public function testHalfHolidayPlusHalfLeaveExcusesTheDay(): void
    {
        // Ruling I: off the whole day, whatever half_day_excuses says.
        $b = $this->presentOn(new EmployeeInputsBuilder(), '2027-01-04', '2027-01-12', self::TUE_THU, ['2027-01-07'])
            ->holiday('2027-01-07', true)
            ->leave('2027-01-07', 'HALF');
        $result = $this->evaluate($b, '2027-01-12');
        $this->assertDay($result, '2027-01-07', WfoDayResult::STATUS_EXCUSED, WfoDayResult::REASON_LEAVE, WfoDayResult::EXPECTED_SCHEDULED, null);
    }

    public function testModuleSwitchCountsFromTheNextDay(): void
    {
        // Switched off on Tue 12 and on again on Wed 20.
        $b = $this->presentOn(new EmployeeInputsBuilder(), '2027-01-04', '2027-01-24', self::TUE_THU)
            ->moduleOff('2027-01-13', '2027-01-20');
        $result = $this->evaluate($b, '2027-01-24');
        $this->assertDay($result, '2027-01-12', WfoDayResult::STATUS_ATTENDED, null, WfoDayResult::EXPECTED_SCHEDULED, WfoDayResult::SOURCE_DEVICE);
        $this->assertArrayNotHasKey('2027-01-14', $result->days);
        $this->assertArrayNotHasKey('2027-01-19', $result->days);
        $this->assertDay($result, '2027-01-21', WfoDayResult::STATUS_ATTENDED, null, WfoDayResult::EXPECTED_SCHEDULED, WfoDayResult::SOURCE_DEVICE);
    }

    public function testTerminationDayIsStillEmployed(): void
    {
        $b = $this->presentOn(new EmployeeInputsBuilder(), '2027-01-04', '2027-01-12', self::TUE_THU)
            ->present('2027-01-08')
            ->terminated('2027-01-08');
        $result = $this->evaluate($b, '2027-01-12');
        $this->assertDay($result, '2027-01-08', WfoDayResult::STATUS_EXTRA, null, WfoDayResult::EXPECTED_NONE, WfoDayResult::SOURCE_DEVICE);
    }

    public function testJoinedDayIsEmployed(): void
    {
        $b = $this->presentOn(new EmployeeInputsBuilder(), '2027-01-04', '2027-01-12', self::TUE_THU)
            ->joined('2027-01-07');
        $result = $this->evaluate($b, '2027-01-12');
        $this->assertArrayNotHasKey('2027-01-05', $result->days);
        $this->assertDay($result, '2027-01-07', WfoDayResult::STATUS_ATTENDED, null, WfoDayResult::EXPECTED_SCHEDULED, WfoDayResult::SOURCE_DEVICE);
    }

    public function testNoPresenceSourceCountsFromItsOwnDate(): void
    {
        $b = (new EmployeeInputsBuilder())->noPresenceSourceSince('2027-01-07');
        $result = $this->evaluate($b, '2027-01-12');
        $this->assertDay($result, '2027-01-05', WfoDayResult::STATUS_MISSED_OPEN, null, WfoDayResult::EXPECTED_SCHEDULED, null);
        $this->assertDay($result, '2027-01-07', WfoDayResult::STATUS_NOT_EVALUATED, WfoDayResult::REASON_NO_PRESENCE_SOURCE, WfoDayResult::EXPECTED_SCHEDULED, null);
    }

    public function testPostingDatesAreInclusive(): void
    {
        $b = $this->presentOn(new EmployeeInputsBuilder(), '2027-01-04', '2027-01-20', self::TUE_THU)
            ->posting('2027-01-12', '2027-01-14');
        $result = $this->evaluate($b, '2027-01-20');
        $this->assertSame(
            ['2027-01-05', '2027-01-07', '2027-01-19'],
            $this->expectedDates($result, '2027-01-04', '2027-01-20')
        );
    }

    public function testRangeStartsAtTheFirstAssignmentAfterGoLive(): void
    {
        $b = $this->presentOn(new EmployeeInputsBuilder(), '2027-01-04', '2027-01-12', self::TUE_THU)
            ->present('2027-01-06')
            ->assignedFrom('2027-01-07');
        $result = $this->evaluate($b, '2027-01-12');
        $this->assertSame('2027-01-07', min(array_keys($result->days)));
        $this->assertDay($result, '2027-01-07', WfoDayResult::STATUS_ATTENDED, null, WfoDayResult::EXPECTED_SCHEDULED, WfoDayResult::SOURCE_DEVICE);
    }

    private function evaluate(EmployeeInputsBuilder $b, string $asOf, ?string $today = null): EvaluationResult
    {
        return (new WfoEngine())->evaluate($b->build(), $asOf, $today ?? $asOf);
    }

    /**
     * Marks every date in [$from, $to] whose weekday is in $weekdays present, except $except.
     */
    private function presentOn(EmployeeInputsBuilder $b, string $from, string $to, int $weekdays, array $except = []): EmployeeInputsBuilder
    {
        return $b->presentOn($from, $to, $weekdays, $except);
    }

    private function expectedDates(EvaluationResult $result, string $from, string $to): array
    {
        $dates = [];
        foreach ($result->days as $date => $day) {
            if ($date >= $from && $date <= $to && $day->expected !== WfoDayResult::EXPECTED_NONE) {
                $dates[] = $date;
            }
        }
        sort($dates);
        return $dates;
    }

    private function assertDay(
        EvaluationResult $result,
        string $date,
        string $status,
        ?string $reason,
        string $expected,
        ?string $presentSource
    ): void {
        $this->assertArrayHasKey($date, $result->days, "no row for $date");
        $day = $result->days[$date];
        $this->assertInstanceOf(DayResult::class, $day);
        $this->assertSame($date, $day->date);
        $this->assertSame($status, $day->status, "status on $date");
        $this->assertSame($reason, $day->reason, "reason on $date");
        $this->assertSame($expected, $day->expected, "expected on $date");
        $this->assertSame($presentSource, $day->presentSource, "presentSource on $date");
    }
}
