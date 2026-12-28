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
use OrangeHRM\Entity\WfoException;
use OrangeHRM\Entity\WorkWeek;
use OrangeHRM\Wfo\Service\WfoSettingsService;

/**
 * Fork patch (WFO)
 *
 * Technical spec §5.2 steps 5–7: make-up windows, matching by earliest window end, and the final status of
 * every miss. Works on the MISSED_OPEN and EXTRA rows WfoEngine built.
 */
final class MakeUpMatcher
{
    /**
     * @param array<string, DayResult> $days date => row, ascending
     * @param array<string, array> $calendar WfoEngine's calendar for the evaluation range
     * @param callable(string): bool $isFinal whether a date is final (ruling 2)
     */
    public function apply(EmployeeInputs $in, array $calendar, array $days, string $today, callable $isFinal): void
    {
        $rangeEnd = array_key_last($calendar);
        $misses = [];
        foreach ($days as $date => $row) {
            if ($row->status === WfoDayResult::STATUS_MISSED_OPEN) {
                $row->windowEnd = $this->windowEnd($in, $calendar, $date, $rangeEnd);
                $misses[$date] = $row;
            }
        }
        $this->match($in, $days, $misses);
        foreach ($misses as $date => $row) {
            if ($row->makeupDay !== null) {
                continue;
            }
            if ($this->isCutByTermination($in, $date, $row->windowEnd)) {
                $row->status = WfoDayResult::STATUS_NOT_EVALUATED;
                $row->reason = WfoDayResult::REASON_TERMINATED;
            } elseif ($row->windowEnd < $today && $this->isFinalUpTo($date, $row->windowEnd, $isFinal)) {
                $row->status = WfoDayResult::STATUS_VIOLATION;
            }
        }
    }

    /**
     * Step 5 (FR-5.4, FR-1.6): Sunday of the miss's week + makeup_weeks, then, until stable, + 1 calendar day
     * per module-off day and + 1 work day per excused, home-town or posted work day inside (miss, end]. Ruling 7: stops
     * once the end passes the range end.
     */
    private function windowEnd(EmployeeInputs $in, array $calendar, string $miss, string $rangeEnd): string
    {
        $weeks = (int)EngineSupport::setting($in, WfoSettingsService::MAKEUP_WEEKS, $miss);
        $end = EngineSupport::addDays($miss, 7 - EngineSupport::isoWeekday($miss) + 7 * $weeks);
        $counted = [];
        while ($end <= $rangeEnd) {
            $offDays = 0;
            $workDays = 0;
            for ($date = EngineSupport::addDays($miss, 1); $date <= $end; $date = EngineSupport::addDays($date, 1)) {
                if (isset($counted[$date])) {
                    continue;
                }
                $day = $calendar[$date];
                if (!$day['moduleOn']) {
                    $offDays++;
                } elseif ($day['workWeek'] !== WorkWeek::WORKWEEK_LENGTH_NON_WORKING_DAY
                    && ($day['posting'] || $this->isWholeDayOff($in, $date) || EngineSupport::inHometown($in, $date))) {
                    $workDays++;
                } else {
                    continue;
                }
                $counted[$date] = true;
            }
            if ($offDays === 0 && $workDays === 0) {
                break;
            }
            $end = $this->addWorkDays($in, EngineSupport::addDays($end, $offDays), $workDays);
        }
        return $end;
    }

    /**
     * Step 6 (FR-5.2, T-R14). First, an EXTRA row (ruling J) on an approved make-up exception's named date goes
     * to that exception's miss (S16, ruling 4). Then every other EXTRA row, in date order, goes to the eligible
     * unmatched miss whose window ends soonest. Each candidate is used once.
     *
     * @param array<string, DayResult> $days
     * @param array<string, DayResult> $misses
     */
    private function match(EmployeeInputs $in, array $days, array $misses): void
    {
        $candidates = array_filter($days, fn (DayResult $row) => $row->status === WfoDayResult::STATUS_EXTRA);
        foreach ($misses as $missDate => $miss) {
            $exception = $in->exceptions[$missDate] ?? null;
            $named = $exception['makeupDate'] ?? null;
            if ($named !== null && $exception['status'] === WfoException::STATUS_APPROVED_MAKEUP
                && isset($candidates[$named]) && $this->isEligible($in, $miss, $named)) {
                $this->pair($miss, $candidates[$named]);
                unset($candidates[$named]);
            }
        }
        foreach ($candidates as $date => $candidate) {
            $best = null;
            foreach ($misses as $miss) {
                if ($miss->makeupDay === null && $this->isEligible($in, $miss, $date)
                    && ($best === null || $miss->windowEnd < $best->windowEnd)) {
                    $best = $miss;
                }
            }
            if ($best !== null) {
                $this->pair($best, $candidate);
            }
        }
    }

    /**
     * After the miss and inside its window; or before it when `allow_makeup_before` is on on the miss date and
     * the miss's exception was approved strictly before the candidate date (FR-5.2: in advance; ruling 4).
     */
    private function isEligible(EmployeeInputs $in, DayResult $miss, string $candidate): bool
    {
        if ($candidate > $miss->date) {
            return $candidate <= $miss->windowEnd;
        }
        if ($candidate === $miss->date) {
            return false;
        }
        $decidedOn = EngineSupport::approvedException($in, $miss->date)['decidedOn'] ?? null;
        return $decidedOn !== null && $decidedOn < $candidate
            && EngineSupport::setting($in, WfoSettingsService::ALLOW_MAKEUP_BEFORE, $miss->date) === '1';
    }

    private function pair(DayResult $miss, DayResult $candidate): void
    {
        $miss->status = WfoDayResult::STATUS_MADE_UP;
        $miss->makeupDay = $candidate->date;
        $candidate->makeupFor = $miss->date;
    }

    /**
     * A full-day holiday or leave, or half of each on the same day (ruling I).
     */
    private function isWholeDayOff(EmployeeInputs $in, string $date): bool
    {
        $holiday = $in->holidays[$date] ?? null;
        $leave = $in->leave[$date] ?? null;
        return ($holiday !== null && (int)$holiday === WorkWeek::WORKWEEK_LENGTH_FULL_DAY)
            || $leave === EmployeeInputs::LEAVE_FULL
            || ($holiday !== null && $leave === EmployeeInputs::LEAVE_HALF);
    }

    /**
     * T-R21: the employee left (ruling 4: not employed from the day after `terminated_on`) inside the window.
     */
    private function isCutByTermination(EmployeeInputs $in, string $miss, string $windowEnd): bool
    {
        foreach ($in->gaps as $gap) {
            if ($gap['from'] >= $miss && $gap['from'] < $windowEnd) {
                return true;
            }
        }
        return false;
    }

    /**
     * Step 7: the miss and every day up to its window end are final.
     */
    private function isFinalUpTo(string $from, string $to, callable $isFinal): bool
    {
        for ($date = $from; $date <= $to; $date = EngineSupport::addDays($date, 1)) {
            if (!$isFinal($date)) {
                return false;
            }
        }
        return true;
    }

    private function addWorkDays(EmployeeInputs $in, string $date, int $count): string
    {
        while ($count > 0) {
            $date = EngineSupport::addDays($date, 1);
            if (EngineSupport::isWorkDay($in, $date)) {
                $count--;
            }
        }
        return $date;
    }
}
