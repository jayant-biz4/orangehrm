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

    public static function isoWeekday(string $date): int
    {
        return (int)(new DateTimeImmutable($date, new DateTimeZone('UTC')))->format('N');
    }
}
