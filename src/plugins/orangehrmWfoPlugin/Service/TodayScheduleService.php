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

use OrangeHRM\Entity\WfoSchedule;
use OrangeHRM\Wfo\Dao\WfoEmployeeSetupDao;
use OrangeHRM\Wfo\Evaluation\EngineSupport;
use OrangeHRM\Wfo\Evaluation\WfoEngine;
use OrangeHRM\Wfo\Evaluation\WfoInputLoader;
use OrangeHRM\Wfo\Traits\Service\WfoClockTrait;

/**
 * Fork patch (WFO)
 * Today's Schedule: the current employees due in the office today, by WfoEngine::dueOn() over inputs of today only.
 * Nothing is stored; the number of queries does not grow over the year.
 */
class TodayScheduleService
{
    use WfoClockTrait;

    public const WHY_SCHEDULE = 'SCHEDULE';
    public const WHY_LEAVE_PENDING = 'LEAVE_PENDING';
    public const WHY_MAKEUP = 'MAKEUP';
    public const WHY_POSTING = 'POSTING';

    private ?WfoEmployeeSetupDao $wfoEmployeeSetupDao = null;
    private ?ScheduleBulkService $scheduleBulkService = null;
    private ?WfoInputLoader $wfoInputLoader = null;
    private ?WfoEngine $wfoEngine = null;

    public function getWfoEmployeeSetupDao(): WfoEmployeeSetupDao
    {
        return $this->wfoEmployeeSetupDao ??= new WfoEmployeeSetupDao();
    }

    public function getScheduleBulkService(): ScheduleBulkService
    {
        return $this->scheduleBulkService ??= new ScheduleBulkService();
    }

    public function getWfoInputLoader(): WfoInputLoader
    {
        return $this->wfoInputLoader ??= new WfoInputLoader();
    }

    public function getWfoEngine(): WfoEngine
    {
        return $this->wfoEngine ??= new WfoEngine();
    }

    /**
     * @param array{locationId?: int|null, subunitId?: int|null, jobTitleId?: int|null, empNumber?: int|null} $filters
     * @return array{date: string, rows: array[], counts: array{dueInOffice: int, makeup: int, atClient: int}}
     *     rows by Employee Id (natural order), see WfoScheduleTodayAPI
     */
    public function getToday(array $filters): array
    {
        $today = $this->getWfoClock()->today()->format('Y-m-d');
        $dao = $this->getWfoEmployeeSetupDao();
        $employees = $dao->getScheduleEmployeeRows($this->getScheduleBulkService()->getMatchingEmpNumbers($filters));
        $inputs = $this->getWfoInputLoader()->load(array_column($employees, 'empNumber'), $today, $today, $today);

        $rows = [];
        foreach ($employees as $employee) {
            $in = $inputs[$employee['empNumber']] ?? null;
            $due = $in === null ? null : $this->getWfoEngine()->dueOn($in, $today);
            if ($due === null) {
                continue;
            }
            $schedule = EngineSupport::lastFrom($in->schedules, $today);
            $rows[] = [
                'empNumber' => $employee['empNumber'],
                'employeeId' => $employee['employeeId'],
                'name' => trim($employee['firstName'] . ' ' . $employee['lastName']),
                'jobTitle' => $employee['jobTitle'],
                'subunit' => $employee['subunit'],
                'locations' => [],
                'why' => $due['why'] === self::WHY_SCHEDULE && $due['leavePending'] ? self::WHY_LEAVE_PENDING : $due['why'],
                'leavePending' => $due['leavePending'],
                'clientName' => $due['clientName'],
                'weekdays' => $schedule === null ? [] : $this->weekdayNames((int)$schedule['weekdays']),
            ];
        }
        $locations = $dao->getLocationNamesOf(array_column($rows, 'empNumber'));
        foreach ($rows as &$row) {
            $row['locations'] = $locations[$row['empNumber']] ?? [];
        }
        unset($row);
        usort(
            $rows,
            fn (array $a, array $b) => strnatcmp((string)$a['employeeId'], (string)$b['employeeId'])
                ?: $a['empNumber'] <=> $b['empNumber']
        );

        $whys = array_count_values(array_column($rows, 'why'));
        $makeup = $whys[self::WHY_MAKEUP] ?? 0;
        return [
            'date' => $today,
            'rows' => $rows,
            'counts' => [
                'dueInOffice' => ($whys[self::WHY_SCHEDULE] ?? 0) + ($whys[self::WHY_LEAVE_PENDING] ?? 0) + $makeup,
                'makeup' => $makeup,
                'atClient' => $whys[self::WHY_POSTING] ?? 0,
            ],
        ];
    }

    /**
     * @return string[] e.g. ['Tue', 'Thu']
     */
    private function weekdayNames(int $weekdays): array
    {
        $names = [];
        foreach (WfoSchedule::WEEKDAY_NAMES as $bit => $name) {
            if (($weekdays & (1 << $bit)) !== 0) {
                $names[] = $name;
            }
        }
        return $names;
    }
}
