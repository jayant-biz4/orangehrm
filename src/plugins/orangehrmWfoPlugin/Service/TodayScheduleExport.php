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

namespace OrangeHRM\Wfo\Service;

use OrangeHRM\Wfo\Traits\Service\WfoClockTrait;

/**
 * Fork patch (WFO)
 * The Today's Schedule Excel: the rows and columns of the tab, with the same filters.
 */
class TodayScheduleExport
{
    use WfoClockTrait;

    public const HEADERS = [
        'Employee Id', 'Name', 'Job title', 'Location(s)', 'Sub-unit', 'Why today', 'Office days this week',
    ];

    private const WHY = [
        TodayScheduleService::WHY_SCHEDULE => 'Schedule',
        TodayScheduleService::WHY_LEAVE_PENDING => 'Schedule · leave pending',
        TodayScheduleService::WHY_MAKEUP => 'Make-up day',
    ];

    private ?TodayScheduleService $todayScheduleService = null;

    public function getTodayScheduleService(): TodayScheduleService
    {
        return $this->todayScheduleService ??= new TodayScheduleService();
    }

    public function getFileName(): string
    {
        return 'wfo-today-schedule-' . $this->getWfoClock()->today()->format('Y-m-d') . '.xlsx';
    }

    /**
     * @param array{locationId?: int|null, subunitId?: int|null, jobTitleId?: int|null, empNumber?: int|null} $filters
     * @return string .xlsx content
     */
    public function getContent(array $filters): string
    {
        $rows = array_map(fn (array $row) => [
            $row['employeeId'] ?? '',
            $row['name'],
            $row['jobTitle'] ?? '',
            implode(', ', $row['locations']),
            $row['subunit'] ?? '',
            $this->why($row),
            $row['why'] === TodayScheduleService::WHY_POSTING ? 'Client site' : implode(',', $row['weekdays']),
        ], $this->getTodayScheduleService()->getToday($filters)['rows']);
        return CurrentScheduleExport::toXlsx("Today's schedule", self::HEADERS, $rows);
    }

    private function why(array $row): string
    {
        if ($row['why'] === TodayScheduleService::WHY_POSTING) {
            return 'Client posting · ' . $row['clientName'];
        }
        $why = self::WHY[$row['why']];
        return $row['why'] === TodayScheduleService::WHY_MAKEUP && $row['leavePending'] ? $why . ' · leave pending' : $why;
    }
}
