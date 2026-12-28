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
use OrangeHRM\Entity\WfoPolicyVersion;
use OrangeHRM\Entity\WorkWeek;
use OrangeHRM\Wfo\Service\WfoSettingsService;

/**
 * Fork patch (WFO)
 *
 * Pure evaluation of one employee's WFO compliance (technical spec §5.2). No database access.
 * Range = max(go-live, first assignment) to today + 28. Days up to `asOf` are past (plan ruling 1).
 */
final class WfoEngine
{
    private const RANGE_DAYS_AFTER_TODAY = 28;

    private ?MakeUpMatcher $makeUpMatcher = null;
    private ?PeriodBuilder $periodBuilder = null;

    public function evaluate(EmployeeInputs $in, string $asOf, string $today): EvaluationResult
    {
        $result = new EvaluationResult();
        if ($in->assignments === []) {
            return $result;
        }
        $start = max($in->goLiveDate, $in->assignments[0]['from']);
        $end = EngineSupport::addDays($today, self::RANGE_DAYS_AFTER_TODAY);
        if ($start > $end) {
            return $result;
        }

        $calendar = $this->buildCalendar($in, $start, $end);
        $workDaysUpTo = $this->countWorkDaysUpTo($calendar);
        foreach ($calendar as $date => $day) {
            $row = $this->evaluateDay($in, $day, $asOf);
            if ($row === null) {
                continue;
            }
            $row->isFinal = $row->reason !== WfoDayResult::REASON_NO_PRESENCE_SOURCE
                && $this->isFinal($in, $date, $asOf, $workDaysUpTo);
            $result->days[$date] = $row;
        }
        $isFinal = fn (string $date) => $this->isFinal($in, $date, $asOf, $workDaysUpTo);
        // A window can't close while no presence source can record a make-up day in it (ruling 6).
        $isWindowDayFinal = fn (string $date) => ($in->noPresenceSourceSince === null || $date < $in->noPresenceSourceSince)
            && $isFinal($date);
        $this->getMakeUpMatcher()->apply($in, $calendar, $result->days, $today, $isWindowDayFinal);
        $result->periods = $this->getPeriodBuilder()->build($calendar, $result->days, $asOf, $isFinal);
        return $result;
    }

    /**
     * Step 1 and 2: the state of every date in [$start, $end].
     *
     * @return array<string, array> date => [
     *   'date', 'workWeek' (0|4|8), 'version' (?array), 'exempt', 'posting', 'employed', 'moduleOn',
     *   'invalidSchedule' (FIXED with no valid schedule, ruling 3), 'expected' (bool)
     * ]
     */
    private function buildCalendar(EmployeeInputs $in, string $start, string $end): array
    {
        $calendar = [];
        for ($date = $start; $date <= $end; $date = EngineSupport::addDays($date, 1)) {
            $assignment = EngineSupport::lastFrom($in->assignments, $date);
            $policyId = $assignment['policyId'] ?? null;
            $version = $policyId === null ? null : EngineSupport::lastFrom($in->versions[$policyId] ?? [], $date);
            $workWeek = (int)($in->workWeek[EngineSupport::isoWeekday($date)] ?? WorkWeek::WORKWEEK_LENGTH_NON_WORKING_DAY);
            $day = [
                'date' => $date,
                'workWeek' => $workWeek,
                'version' => $version,
                'exempt' => $policyId === null,
                'posting' => $this->isPosted($in, $date),
                'employed' => $this->isEmployed($in, $date),
                'moduleOn' => $this->isModuleOn($in, $date),
                'invalidSchedule' => false,
                'expected' => false,
            ];
            $obliged = $day['employed'] && $day['moduleOn'] && !$day['posting'] && $version !== null;
            // FLEX and BLOCK days are not expected in step 2a (ruling 9).
            if ($obliged && $version['scheduleType'] === WfoPolicyVersion::SCHEDULE_TYPE_FIXED) {
                $schedule = EngineSupport::lastFrom($in->schedules, $date);
                if ($schedule === null || !$this->isValidSchedule($in, (int)$schedule['weekdays'], (int)$version['requiredDays'])) {
                    $day['invalidSchedule'] = true;
                } else {
                    $bit = 1 << (EngineSupport::isoWeekday($date) - 1);
                    $day['expected'] = ((int)$schedule['weekdays'] & $bit) !== 0;
                }
            }
            $calendar[$date] = $day;
        }
        return $calendar;
    }

    /**
     * Steps 3 and 4 for one date. Null when the date gets no row.
     */
    private function evaluateDay(EmployeeInputs $in, array $day, string $asOf): ?DayResult
    {
        if (!$day['employed'] || !$day['moduleOn'] || $day['invalidSchedule']) {
            return null;
        }
        $date = $day['date'];
        $source = $this->presentSource($in, $date);

        if (!$day['expected']) {
            if ($source === null || $day['workWeek'] === WorkWeek::WORKWEEK_LENGTH_NON_WORKING_DAY) {
                return null;
            }
            $row = $this->newRow($in, $day, WfoDayResult::EXPECTED_NONE, $source);
            $row->status = WfoDayResult::STATUS_EXTRA;
            $row->makeupNamed = $this->isNamedMakeupDate($in, $date);
            return $row;
        }

        $row = $this->newRow($in, $day, WfoDayResult::EXPECTED_SCHEDULED, $source);
        if ($source !== null) {
            $row->status = $source === WfoDayResult::SOURCE_MANUAL
                ? WfoDayResult::STATUS_ATTENDED_MANUAL
                : WfoDayResult::STATUS_ATTENDED;
            return $row;
        }
        if ($date > $asOf) {
            if (EngineSupport::inHometown($in, $date)) {
                $row->status = WfoDayResult::STATUS_EXCUSED;
                $row->reason = WfoDayResult::REASON_HOMETOWN;
                return $row;
            }
            $row->status = WfoDayResult::STATUS_NOT_YET;
            return $row;
        }
        if ($this->applyExcuse($in, $row)) {
            return $row;
        }
        if ($in->noPresenceSourceSince !== null && $date >= $in->noPresenceSourceSince) {
            $row->status = WfoDayResult::STATUS_NOT_EVALUATED;
            $row->reason = WfoDayResult::REASON_NO_PRESENCE_SOURCE;
            return $row;
        }
        // MakeUpMatcher adds the window, matching and final status. An approved make-up exception clears the flag.
        $row->status = WfoDayResult::STATUS_MISSED_OPEN;
        $row->flagNoApproval = EngineSupport::approvedException($in, $date) === null;
        return $row;
    }

    /**
     * Step 4: holiday → full-day leave → approved-waived exception (ruling 4); approved home-town period; half days only with
     * `half_day_excuses`, but a half holiday plus a half leave is a whole day off (ruling I); pending leave last.
     */
    private function applyExcuse(EmployeeInputs $in, DayResult $row): bool
    {
        $date = $row->date;
        $halfExcuses = EngineSupport::setting($in, WfoSettingsService::HALF_DAY_EXCUSES, $date) === '1';
        $holiday = $in->holidays[$date] ?? null;
        $leave = $in->leave[$date] ?? null;

        if ($holiday !== null && ((int)$holiday === WorkWeek::WORKWEEK_LENGTH_FULL_DAY || $halfExcuses)) {
            $row->status = WfoDayResult::STATUS_EXCUSED;
            $row->reason = WfoDayResult::REASON_HOLIDAY;
            return true;
        }
        // A half leave on a (half) holiday: off the whole day (ruling I).
        $halfLeaveExcuses = $halfExcuses || $holiday !== null;
        if ($leave === EmployeeInputs::LEAVE_FULL || ($leave === EmployeeInputs::LEAVE_HALF && $halfLeaveExcuses)) {
            $row->status = WfoDayResult::STATUS_EXCUSED;
            $row->reason = WfoDayResult::REASON_LEAVE;
            return true;
        }
        if (($in->exceptions[$date]['status'] ?? null) === WfoException::STATUS_APPROVED_WAIVED) {
            $row->status = WfoDayResult::STATUS_EXCUSED;
            $row->reason = WfoDayResult::REASON_WAIVED;
            return true;
        }
        if (EngineSupport::inHometown($in, $date)) {
            $row->status = WfoDayResult::STATUS_EXCUSED;
            $row->reason = WfoDayResult::REASON_HOMETOWN;
            return true;
        }
        if ($leave === EmployeeInputs::LEAVE_PENDING) {
            $row->status = WfoDayResult::STATUS_EXCUSED_PENDING;
            $row->reason = WfoDayResult::REASON_LEAVE;
            return true;
        }
        return false;
    }

    /**
     * Step 2: `makeup_named` marks a date named by an approved make-up exception (display only, FR-6.2).
     */
    private function isNamedMakeupDate(EmployeeInputs $in, string $date): bool
    {
        foreach ($in->exceptions as $exception) {
            if ($exception['makeupDate'] === $date && $exception['status'] === WfoException::STATUS_APPROVED_MAKEUP) {
                return true;
            }
        }
        return false;
    }

    private function newRow(EmployeeInputs $in, array $day, string $expected, ?string $source): DayResult
    {
        $presence = $in->presence[$day['date']] ?? null;
        $row = new DayResult();
        $row->date = $day['date'];
        $row->policyVersionId = $day['version'] === null ? null : (int)$day['version']['id'];
        $row->expected = $expected;
        $row->presentSource = $source;
        $row->webPunchOnly = (bool)($presence['webOnly'] ?? false);
        $row->deviceIn = $presence['in'] ?? null;
        $row->deviceOut = $presence['out'] ?? null;
        return $row;
    }

    /**
     * Step 3: a correction wins; otherwise a presence-source record (web-only records don't count).
     */
    private function presentSource(EmployeeInputs $in, string $date): ?string
    {
        if (array_key_exists($date, $in->corrections)) {
            return $in->corrections[$date] ? WfoDayResult::SOURCE_MANUAL : null;
        }
        $presence = $in->presence[$date] ?? null;
        if ($presence !== null && !($presence['webOnly'] ?? false)) {
            return WfoDayResult::SOURCE_DEVICE;
        }
        return null;
    }

    /**
     * Ruling 2: final when the work-week working days in (date, asOf] reach `settling_work_days`.
     * The caller keeps NO_PRESENCE_SOURCE days non-final (ruling 6).
     *
     * @param array<string, int> $workDaysUpTo
     */
    private function isFinal(EmployeeInputs $in, string $date, string $asOf, array $workDaysUpTo): bool
    {
        if ($date > $asOf) {
            return false;
        }
        $settled = $workDaysUpTo[$asOf] - $workDaysUpTo[$date];
        return $settled >= (int)EngineSupport::setting($in, WfoSettingsService::SETTLING_WORK_DAYS, $date);
    }

    /**
     * @return array<string, int> date => number of work-week working days (full or half) from the range start to date
     */
    private function countWorkDaysUpTo(array $calendar): array
    {
        $count = 0;
        $counts = [];
        foreach ($calendar as $date => $day) {
            if ($day['workWeek'] !== WorkWeek::WORKWEEK_LENGTH_NON_WORKING_DAY) {
                $count++;
            }
            $counts[$date] = $count;
        }
        return $counts;
    }

    /**
     * Ruling 3: the weekday count matches the version and every chosen weekday is a full work-week day.
     */
    private function isValidSchedule(EmployeeInputs $in, int $weekdays, int $requiredDays): bool
    {
        $count = 0;
        for ($n = 1; $n <= 7; $n++) {
            if (($weekdays & (1 << ($n - 1))) === 0) {
                continue;
            }
            if ((int)($in->workWeek[$n] ?? WorkWeek::WORKWEEK_LENGTH_NON_WORKING_DAY) !== WorkWeek::WORKWEEK_LENGTH_FULL_DAY) {
                return false;
            }
            $count++;
        }
        return $count === $requiredDays;
    }

    /**
     * Ruling 4: employed from the joined date, except inside a gap (terminated_on < d < reactivated_on).
     */
    private function isEmployed(EmployeeInputs $in, string $date): bool
    {
        if ($in->joinedDate !== null && $date < $in->joinedDate) {
            return false;
        }
        foreach ($in->gaps as $gap) {
            if ($date > $gap['from'] && ($gap['to'] === null || $date < $gap['to'])) {
                return false;
            }
        }
        return true;
    }

    /**
     * Ruling 5: the last switch dated before the day decides; none → off.
     */
    private function isModuleOn(EmployeeInputs $in, string $date): bool
    {
        $on = false;
        foreach ($in->moduleSwitches as $switch) {
            if ($switch['date'] >= $date) {
                break;
            }
            $on = (bool)$switch['on'];
        }
        return $on;
    }

    private function isPosted(EmployeeInputs $in, string $date): bool
    {
        foreach ($in->postings as $posting) {
            if ($date >= $posting['from'] && ($posting['to'] === null || $date <= $posting['to'])) {
                return true;
            }
        }
        return false;
    }

    private function getMakeUpMatcher(): MakeUpMatcher
    {
        return $this->makeUpMatcher ??= new MakeUpMatcher();
    }

    private function getPeriodBuilder(): PeriodBuilder
    {
        return $this->periodBuilder ??= new PeriodBuilder();
    }
}
