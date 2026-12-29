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

/**
 * Fork patch (WFO)
 *
 * Everything the engine reads for one employee. All dates are local 'Y-m-d' strings; lists are ascending.
 */
final class EmployeeInputs
{
    public const LEAVE_FULL = 'FULL';
    public const LEAVE_HALF = 'HALF';
    public const LEAVE_PENDING = 'PENDING';

    /**
     * @param array $gaps [['from' => terminatedOn, 'to' => ?reactivatedOn]]
     * @param array $moduleSwitches [['date' => local date of change, 'on' => bool]]
     * @param array $assignments [['from' => date, 'policyId' => ?int]], null = Exempt
     * @param array $versions policyId => [['from', 'id', 'period', 'scheduleType', 'requiredDays']]
     * @param array $schedules [['from' => date, 'weekdays' => int bitmask, bit 0 = Mon]]
     * @param array $postings [['from' => date, 'to' => ?date, 'clientName' => string]]
     * @param array $workWeek ISO weekday 1..7 => 0 (full) | 4 (half) | 8 (non-working)
     * @param array $holidays date => 0 (full) | 4 (half), recurring already expanded
     * @param array $leave date => self::LEAVE_FULL | self::LEAVE_HALF | self::LEAVE_PENDING
     * @param array $presence date => ['in' => ?'H:i:s', 'out' => ?'H:i:s', 'webOnly' => bool]
     * @param array $corrections date => bool present
     * @param array $exceptions date => ['status' => WfoException status, 'makeupDate' => ?date,
     *     'decidedOn' => ?local date of the decision]; active ones only (PENDING / APPROVED_*), one per date
     * @param array $hometown approved home-town periods [['from' => date, 'to' => date]]
     * @param array $settings name => [['from' => date, 'value' => string]]
     */
    public function __construct(
        public readonly int $empNumber,
        public readonly ?string $joinedDate,
        public readonly string $goLiveDate,
        public readonly array $gaps,
        public readonly array $moduleSwitches,
        public readonly array $assignments,
        public readonly array $versions,
        public readonly array $schedules,
        public readonly array $postings,
        public readonly array $workWeek,
        public readonly array $holidays,
        public readonly array $leave,
        public readonly array $presence,
        public readonly array $corrections,
        public readonly array $exceptions,
        public readonly array $settings,
        public readonly ?string $noPresenceSourceSince,
        public readonly array $hometown = [],
    ) {
    }
}
