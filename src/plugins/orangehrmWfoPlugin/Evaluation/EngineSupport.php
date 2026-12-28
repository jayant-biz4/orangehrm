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

use DateTimeImmutable;
use DateTimeZone;
use OrangeHRM\Entity\WfoException;
use OrangeHRM\Entity\WorkWeek;
use OrangeHRM\Wfo\Service\WfoSettingsService;

/**
 * Fork patch (WFO)
 *
 * Helpers shared by WfoEngine and its collaborators. Dates are 'Y-m-d' strings.
 */
final class EngineSupport
{
    private const SETTING_DEFAULTS = [
        WfoSettingsService::MAKEUP_WEEKS => '2',
        WfoSettingsService::SETTLING_WORK_DAYS => '2',
        WfoSettingsService::HALF_DAY_EXCUSES => '0',
        WfoSettingsService::ALLOW_MAKEUP_BEFORE => '0',
    ];

    /**
     * The setting in force on $date.
     */
    public static function setting(EmployeeInputs $in, string $name, string $date): string
    {
        $row = self::lastFrom($in->settings[$name] ?? [], $date);
        return $row === null ? self::SETTING_DEFAULTS[$name] : (string)$row['value'];
    }

    /**
     * The date's APPROVED_MAKEUP / APPROVED_WAIVED exception, if any (PENDING changes nothing, plan ruling 4).
     *
     * @return array{status: string, makeupDate: ?string, decidedOn: ?string}|null
     */
    public static function approvedException(EmployeeInputs $in, string $date): ?array
    {
        $exception = $in->exceptions[$date] ?? null;
        return $exception !== null && in_array($exception['status'], WfoException::APPROVED_STATUSES, true)
            ? $exception
            : null;
    }

    /**
     * The date is inside an approved home-town period.
     */
    public static function inHometown(EmployeeInputs $in, string $date): bool
    {
        foreach ($in->hometown as $period) {
            if ($date >= $period['from'] && $date <= $period['to']) {
                return true;
            }
        }
        return false;
    }

    /**
     * A work-week working day (full or half).
     */
    public static function isWorkDay(EmployeeInputs $in, string $date): bool
    {
        return (int)($in->workWeek[self::isoWeekday($date)] ?? WorkWeek::WORKWEEK_LENGTH_NON_WORKING_DAY)
            !== WorkWeek::WORKWEEK_LENGTH_NON_WORKING_DAY;
    }

    /**
     * The last entry of an ascending list whose 'from' is on or before $date.
     */
    public static function lastFrom(array $rows, string $date): ?array
    {
        $found = null;
        foreach ($rows as $row) {
            if ($row['from'] > $date) {
                break;
            }
            $found = $row;
        }
        return $found;
    }

    public static function addDays(string $date, int $days): string
    {
        return (new DateTimeImmutable($date, new DateTimeZone('UTC')))
            ->modify(sprintf('%+d day', $days))
            ->format('Y-m-d');
    }

    /**
     * Working days (full or half) of the work week in from..to inclusive; the one count for a home-town period,
     * used by HometownService::preview() and WfoHometownRequestModel
     * @param array<int, int> $workWeek WfoInputDao::getWorkWeek()
     */
    public static function countWorkDays(array $workWeek, string $from, string $to): int
    {
        $workDays = 0;
        for ($day = $from; $day <= $to; $day = self::addDays($day, 1)) {
            if (($workWeek[self::isoWeekday($day)] ?? WorkWeek::WORKWEEK_LENGTH_NON_WORKING_DAY)
                !== WorkWeek::WORKWEEK_LENGTH_NON_WORKING_DAY) {
                $workDays++;
            }
        }
        return $workDays;
    }

    public static function isoWeekday(string $date): int
    {
        return (int)(new DateTimeImmutable($date, new DateTimeZone('UTC')))->format('N');
    }
}
