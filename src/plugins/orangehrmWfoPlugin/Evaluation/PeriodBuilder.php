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

namespace OrangeHRM\Wfo\Evaluation;

use OrangeHRM\Entity\WfoDayResult;
use OrangeHRM\Entity\WfoPeriodResult;
use OrangeHRM\Entity\WfoPolicyVersion;
use OrangeHRM\Entity\WorkWeek;

/**
 * Fork patch (WFO)
 *
 * Technical spec §5.2 step 9 for FIXED versions: one period per week (Monday to Sunday) with a Monday on or before
 * `asOf`. A week gets a period when it has a FIXED work day on which the employee is employed, the module is on and
 * there's no client posting. Exempt, posted and FLEX/BLOCK weeks get none (ruling 9).
 */
final class PeriodBuilder
{
    /**
     * @param array<string, array> $calendar WfoEngine's calendar for the evaluation range
     * @param array<string, DayResult> $days date => row
     * @param callable(string): bool $isFinal whether a date is final (ruling 2)
     * @return array<string, PeriodResult> periodStart => period, ascending
     */
    public function build(array $calendar, array $days, string $asOf, callable $isFinal): array
    {
        $weeks = [];
        foreach ($calendar as $date => $day) {
            $monday = EngineSupport::addDays($date, 1 - EngineSupport::isoWeekday($date));
            if ($monday <= $asOf) {
                $weeks[$monday][$date] = $day;
            }
        }
        $periods = [];
        foreach ($weeks as $monday => $week) {
            $period = $this->buildWeek($monday, $week, $days, $asOf, $isFinal);
            if ($period !== null) {
                $periods[$monday] = $period;
            }
        }
        return $periods;
    }

    /**
     * @param array<string, array> $week the week's calendar days inside the range
     */
    private function buildWeek(string $monday, array $week, array $days, string $asOf, callable $isFinal): ?PeriodResult
    {
        $obliged = array_filter($week, fn (array $day) => $this->isObligedFixedWorkDay($day));
        if ($obliged === []) {
            return null;
        }
        $first = reset($obliged);
        $period = new PeriodResult();
        $period->periodStart = $monday;
        $period->periodEnd = EngineSupport::addDays($monday, 6);
        $period->policyVersionId = (int)$first['version']['id'];

        $allFinal = $period->periodEnd <= $asOf && $isFinal($period->periodEnd);
        $settled = true;
        $terminated = 0;
        $expected = 0;
        foreach ($week as $date => $day) {
            $row = $days[$date] ?? null;
            if ($row === null) {
                continue;
            }
            $allFinal = $allFinal && $row->isFinal;
            $expected += $row->expected !== WfoDayResult::EXPECTED_NONE ? 1 : 0;
            switch ($row->status) {
                case WfoDayResult::STATUS_ATTENDED:
                case WfoDayResult::STATUS_ATTENDED_MANUAL:
                    $period->achieved++;
                    break;
                case WfoDayResult::STATUS_MADE_UP:
                    $period->achieved++;
                    $period->madeUp++;
                    $period->noApprovalFlags += $row->flagNoApproval ? 1 : 0;
                    break;
                case WfoDayResult::STATUS_EXCUSED:
                    $period->excused++;
                    break;
                case WfoDayResult::STATUS_EXCUSED_PENDING:
                    // Ruling N: the leave can still be rejected.
                    $period->excused++;
                    $settled = false;
                    break;
                case WfoDayResult::STATUS_VIOLATION:
                    $period->violations++;
                    $period->noApprovalFlags += $row->flagNoApproval ? 1 : 0;
                    break;
                case WfoDayResult::STATUS_MISSED_OPEN:
                    $period->openMisses++;
                    $period->noApprovalFlags += $row->flagNoApproval ? 1 : 0;
                    $settled = false;
                    break;
                case WfoDayResult::STATUS_NOT_EVALUATED:
                    $terminated += $row->reason === WfoDayResult::REASON_TERMINATED ? 1 : 0;
                    $settled = false;
                    break;
                case WfoDayResult::STATUS_NOT_YET:
                    $settled = false;
                    break;
            }
        }
        $period->required = $expected - $period->excused;
        $period->isFinal = $allFinal;

        if (array_filter($obliged, fn (array $day) => $day['invalidSchedule']) !== []) {
            // Ruling 3: no valid schedule, no day rows.
            $period->status = WfoPeriodResult::STATUS_NOT_EVALUATED;
        } elseif ($period->violations > 0) {
            $period->status = WfoPeriodResult::STATUS_VIOLATION;
        } elseif ($allFinal && $terminated > 0) {
            // Ruling O: a make-up window cut short by termination.
            $period->status = WfoPeriodResult::STATUS_NOT_EVALUATED;
        } elseif ($allFinal && $settled) {
            $period->status = WfoPeriodResult::STATUS_COMPLIANT;
        } else {
            $period->status = WfoPeriodResult::STATUS_IN_PROGRESS;
        }
        return $period;
    }

    /**
     * Spec §5.2 step 9 `total`: a work-week day, employed, module on, no client posting; here under a FIXED version.
     */
    private function isObligedFixedWorkDay(array $day): bool
    {
        return $day['employed'] && $day['moduleOn'] && !$day['posting']
            && $day['workWeek'] !== WorkWeek::WORKWEEK_LENGTH_NON_WORKING_DAY
            && $day['version'] !== null
            && $day['version']['scheduleType'] === WfoPolicyVersion::SCHEDULE_TYPE_FIXED;
    }
}
