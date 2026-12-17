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

namespace OrangeHRM\Wfo\Dao;

use DateInterval;
use DateTime;
use Doctrine\DBAL\Connection;
use OrangeHRM\Attendance\Service\AttendanceQueryService;
use OrangeHRM\Attendance\Service\AttendanceSourceService;
use OrangeHRM\Core\Dao\BaseDao;
use OrangeHRM\Entity\Employee;
use OrangeHRM\Entity\Holiday;
use OrangeHRM\Entity\Leave;
use OrangeHRM\Entity\WfoException;
use OrangeHRM\Wfo\Evaluation\EmployeeInputs;

/**
 * Fork patch (WFO): what the evaluation reads besides the WFO setup, for a batch of employees, one query each.
 * Dates are 'Y-m-d' strings.
 */
class WfoInputDao extends BaseDao
{
    private ?AttendanceQueryService $attendanceQueryService = null;
    private ?AttendanceSourceService $attendanceSourceService = null;
    /**
     * @var array<string, DateInterval> by source key
     */
    private array $dayStarts = [];

    public function getAttendanceQueryService(): AttendanceQueryService
    {
        return $this->attendanceQueryService ??= new AttendanceQueryService();
    }

    public function getAttendanceSourceService(): AttendanceSourceService
    {
        return $this->attendanceSourceService ??= new AttendanceSourceService();
    }

    public function setAttendanceSourceService(AttendanceSourceService $attendanceSourceService): void
    {
        $this->attendanceSourceService = $attendanceSourceService;
        $this->dayStarts = [];
    }

    /**
     * Holidays of the location, as HolidayDao::getHolidayForLocationByDate() finds them: org-wide ones plus the
     * location's own, recurring ones on their month-day of every year. Full wins when two fall on one date
     * @param int|null $locationId null: org-wide holidays only
     * @return array<string, int> date => 0 (full) | 4 (half), ascending
     */
    public function getHolidays(?int $locationId, string $from, string $to): array
    {
        return array_map(
            fn (array $holiday) => $holiday['length'],
            $this->getHolidaysWithNames($locationId, $from, $to)
        );
    }

    /**
     * The same holidays as getHolidays() with their names (the first of two on one date wins a tie in length)
     * @param int|null $locationId null: org-wide holidays only
     * @return array<string, array{length: int, name: string}> date => holiday, ascending
     */
    public function getHolidaysWithNames(?int $locationId, string $from, string $to): array
    {
        $rows = $this->getConnection()->fetchAllAssociative(
            'SELECT date, recurring, length, description FROM ohrm_holiday
             WHERE length IN (:lengths)
               AND (location_id IS NULL' . ($locationId === null ? '' : ' OR location_id = :locationId') . ')
               AND (recurring = 1 OR date BETWEEN :from AND :to)
             ORDER BY id',
            [
                'lengths' => [Holiday::HOLIDAY_FULL_DAY_LENGTH, Holiday::HOLIDAY_HALF_DAY_LENGTH],
                'locationId' => $locationId,
                'from' => $from,
                'to' => $to,
            ],
            ['lengths' => Connection::PARAM_INT_ARRAY]
        );
        $holidays = [];
        foreach ($rows as $row) {
            $dates = [$row['date']];
            if ((int)$row['recurring'] === 1) {
                $dates = [];
                [, $month, $day] = explode('-', $row['date']);
                for ($year = (int)substr($from, 0, 4); $year <= (int)substr($to, 0, 4); $year++) {
                    if (checkdate((int)$month, (int)$day, $year)) {
                        $dates[] = sprintf('%04d-%s-%s', $year, $month, $day);
                    }
                }
            }
            foreach ($dates as $date) {
                $length = (int)$row['length'];
                if ($date >= $from && $date <= $to && $length < ($holidays[$date]['length'] ?? PHP_INT_MAX)) {
                    $holidays[$date] = ['length' => $length, 'name' => (string)$row['description']];
                }
            }
        }
        ksort($holidays);
        return $holidays;
    }

    /**
     * Names of the optional holidays in the range that are effective for the location: org-wide plus its own
     * @param int|null $locationId null: org-wide only
     * @return array<string, string> date => name
     */
    public function getOptionalHolidayNames(?int $locationId, string $from, string $to): array
    {
        $rows = $this->getConnection()->fetchAllAssociative(
            'SELECT date, name FROM ohrm_optional_holiday WHERE date BETWEEN :from AND :to
               AND (location_id IS NULL' . ($locationId === null ? '' : ' OR location_id = :locationId') . ')
             ORDER BY date, id',
            ['from' => $from, 'to' => $to, 'locationId' => $locationId]
        );
        return array_column($rows, 'name', 'date');
    }

    /**
     * Leave per day (spec 5.1): full if an approved or taken row is a full day or they add up to a day; half if
     * approved or taken rows exist otherwise; pending if only pending rows exist. Other statuses are ignored
     * @param int[] $empNumbers
     * @return array<int, array<string, string>> empNumber => date => EmployeeInputs::LEAVE_*
     */
    public function getLeave(array $empNumbers, string $from, string $to): array
    {
        if ($empNumbers === []) {
            return [];
        }
        $rows = $this->getConnection()->fetchAllAssociative(
            'SELECT emp_number, date, status, duration_type, length_days FROM ohrm_leave
             WHERE emp_number IN (:empNumbers) AND date BETWEEN :from AND :to AND status IN (:statuses)
             ORDER BY emp_number, date',
            [
                'empNumbers' => array_values($empNumbers),
                'from' => $from,
                'to' => $to,
                'statuses' => [
                    Leave::LEAVE_STATUS_LEAVE_PENDING_APPROVAL,
                    Leave::LEAVE_STATUS_LEAVE_APPROVED,
                    Leave::LEAVE_STATUS_LEAVE_TAKEN,
                ],
            ],
            ['empNumbers' => Connection::PARAM_INT_ARRAY, 'statuses' => Connection::PARAM_INT_ARRAY]
        );
        $days = [];
        foreach ($rows as $row) {
            $day = &$days[(int)$row['emp_number']][$row['date']];
            $day ??= ['full' => false, 'days' => 0.0, 'excused' => false];
            if ((int)$row['status'] === Leave::LEAVE_STATUS_LEAVE_PENDING_APPROVAL) {
                continue;
            }
            $day['excused'] = true;
            $day['days'] += (float)$row['length_days'];
            $day['full'] = $day['full'] || (int)$row['duration_type'] === Leave::DURATION_TYPE_FULL_DAY;
        }
        unset($day);
        $leave = [];
        foreach ($days as $empNumber => $dates) {
            foreach ($dates as $date => $day) {
                if ($day['full'] || round($day['days'], 4) >= 1) {
                    $leave[$empNumber][$date] = EmployeeInputs::LEAVE_FULL;
                } elseif ($day['excused']) {
                    $leave[$empNumber][$date] = EmployeeInputs::LEAVE_HALF;
                } else {
                    $leave[$empNumber][$date] = EmployeeInputs::LEAVE_PENDING;
                }
            }
        }
        return $leave;
    }

    /**
     * The organisation's work week (the row without an operational country)
     * @return array<int, int> ISO weekday 1..7 => 0 (full) | 4 (half) | 8 (non-working)
     */
    public function getWorkWeek(): array
    {
        $row = $this->getConnection()->fetchNumeric(
            'SELECT mon, tue, wed, thu, fri, sat, sun FROM ohrm_work_week
             WHERE operational_country_id IS NULL ORDER BY id LIMIT 1'
        );
        return array_combine(range(1, 7), array_map('intval', $row));
    }

    /**
     * Location by the rule of HolidayService::getEmployeeLocationId() (the decorator's first location row)
     * @param int[] $empNumbers
     * @return array<int, array{joined: ?string, locationId: ?int, subunitId: ?int, jobTitleId: ?int,
     *     terminatedOn: ?string}> by empNumber
     */
    public function getEmployeeFacts(array $empNumbers): array
    {
        if ($empNumbers === []) {
            return [];
        }
        $q = $this->createQueryBuilder(Employee::class, 'employee')
            ->leftJoin('employee.locations', 'location')
            ->addSelect('location')
            ->leftJoin('employee.employeeTerminationRecord', 'termination')
            ->addSelect('termination');
        $q->andWhere($q->expr()->in('employee.empNumber', ':empNumbers'))
            ->setParameter('empNumbers', array_values($empNumbers))
            ->addOrderBy('employee.empNumber', 'ASC');

        $facts = [];
        /** @var Employee $employee */
        foreach ($q->getQuery()->execute() as $employee) {
            $facts[$employee->getEmpNumber()] = [
                'joined' => $employee->getJoinedDate()?->format('Y-m-d'),
                'locationId' => $employee->getDecorator()->getLocation()?->getId(),
                'subunitId' => $employee->getSubDivision()?->getId(),
                'jobTitleId' => $employee->getJobTitle()?->getId(),
                'terminatedOn' => $employee->getEmployeeTerminationRecord()?->getDate()->format('Y-m-d'),
            ];
        }
        return $facts;
    }

    /**
     * @return list<array{changedAt: string, on: bool}> UTC 'Y-m-d H:i:s', oldest first
     */
    public function getModuleSwitches(): array
    {
        $rows = $this->getConnection()->fetchAllAssociative(
            'SELECT status, changed_at FROM ohrm_wfo_module_log ORDER BY changed_at, id'
        );
        return array_map(fn (array $row) => ['changedAt' => $row['changed_at'], 'on' => $row['status'] === '1'], $rows);
    }

    /**
     * @param int[] $empNumbers
     * @return array<int, list<array{from: string, to: ?string}>> empNumber => gaps by terminated_on
     */
    public function getGaps(array $empNumbers): array
    {
        if ($empNumbers === []) {
            return [];
        }
        $rows = $this->getConnection()->fetchAllAssociative(
            'SELECT emp_number, terminated_on, reactivated_on FROM ohrm_wfo_employment_gap
             WHERE emp_number IN (:empNumbers) ORDER BY emp_number, terminated_on, id',
            ['empNumbers' => array_values($empNumbers)],
            ['empNumbers' => Connection::PARAM_INT_ARRAY]
        );
        $gaps = [];
        foreach ($rows as $row) {
            $gaps[(int)$row['emp_number']][] = ['from' => $row['terminated_on'], 'to' => $row['reactivated_on']];
        }
        return $gaps;
    }

    /**
     * @param int[] $empNumbers
     * @return array<int, array<string, bool>> empNumber => date => present, ascending
     */
    public function getCorrections(array $empNumbers, string $from, string $to): array
    {
        if ($empNumbers === []) {
            return [];
        }
        $rows = $this->getConnection()->fetchAllAssociative(
            'SELECT emp_number, date, present FROM ohrm_wfo_correction
             WHERE emp_number IN (:empNumbers) AND date BETWEEN :from AND :to ORDER BY emp_number, date',
            ['empNumbers' => array_values($empNumbers), 'from' => $from, 'to' => $to],
            ['empNumbers' => Connection::PARAM_INT_ARRAY]
        );
        $corrections = [];
        foreach ($rows as $row) {
            $corrections[(int)$row['emp_number']][$row['date']] = (bool)$row['present'];
        }
        return $corrections;
    }

    /**
     * Active exceptions (PENDING / APPROVED_*): at most one per employee and date
     * @param int[] $empNumbers
     * @return array<int, array<string, array{status: string, makeupDate: ?string, decidedAt: ?string}>>
     *     empNumber => date => exception, ascending; decidedAt is UTC 'Y-m-d H:i:s'
     */
    public function getActiveExceptions(array $empNumbers, string $from, string $to): array
    {
        if ($empNumbers === []) {
            return [];
        }
        $rows = $this->getConnection()->fetchAllAssociative(
            'SELECT emp_number, date, makeup_date, status, decided_at FROM ohrm_wfo_exception
             WHERE emp_number IN (:empNumbers) AND date BETWEEN :from AND :to AND status IN (:statuses)
             ORDER BY emp_number, date',
            [
                'empNumbers' => array_values($empNumbers),
                'from' => $from,
                'to' => $to,
                'statuses' => WfoException::ACTIVE_STATUSES,
            ],
            ['empNumbers' => Connection::PARAM_INT_ARRAY, 'statuses' => Connection::PARAM_STR_ARRAY]
        );
        $exceptions = [];
        foreach ($rows as $row) {
            $exceptions[(int)$row['emp_number']][$row['date']] = [
                'status' => $row['status'],
                'makeupDate' => $row['makeup_date'],
                'decidedAt' => $row['decided_at'],
            ];
        }
        return $exceptions;
    }

    /**
     * Presence per work day (plan ruling 11), from records of any source. A record belongs to the work day
     * DATE(punch-in user time - day start); the day start is the punch-in source's if it is a presence source,
     * else the punch-out source's. 'in'/'out' are the earliest and latest presence-source punch times of the day
     * ('out' null with one such punch); 'webOnly' when the day has records but none from a presence source
     * @param int[] $empNumbers
     * @param string[] $presenceKeys
     * @return array<int, array<string, array{in: ?string, out: ?string, webOnly: bool}>> empNumber => work day
     *     (from..to) => presence, ascending
     */
    public function getPresence(array $empNumbers, string $from, string $to, array $presenceKeys): array
    {
        if ($empNumbers === []) {
            return [];
        }
        // a work day starts at most a day after its date: read punch-ins up to the end of the day after $to
        $records = $this->getAttendanceQueryService()->getRecordsFromSources(
            $presenceKeys,
            $empNumbers,
            $from . ' 00:00:00',
            (new DateTime($to))->modify('+2 days')->format('Y-m-d') . ' 00:00:00'
        );
        $isPresence = array_flip($presenceKeys);
        $punches = [];
        foreach ($records as $record) {
            $in = $record->getInSource();
            $out = $record->getOutSource();
            $dayKey = isset($isPresence[$in]) || $out === null ? $in : $out;
            $date = $record->getPunchInUserTime()->sub($this->getDayStart($dayKey))->format('Y-m-d');
            if ($date < $from || $date > $to) {
                continue;
            }
            $day = &$punches[$record->getEmpNumber()][$date];
            $day ??= [];
            if (isset($isPresence[$in])) {
                $day[] = $record->getPunchInUserTime()->format('Y-m-d H:i:s');
            }
            if ($out !== null && isset($isPresence[$out])) {
                $day[] = $record->getPunchOutUserTime()->format('Y-m-d H:i:s');
            }
        }
        unset($day);

        $presence = [];
        foreach ($punches as $empNumber => $days) {
            ksort($days);
            foreach ($days as $date => $times) {
                sort($times);
                $presence[$empNumber][$date] = [
                    'in' => $times === [] ? null : substr($times[0], 11),
                    'out' => count($times) > 1 ? substr(end($times), 11) : null,
                    'webOnly' => $times === [],
                ];
            }
        }
        return $presence;
    }

    private function getDayStart(string $sourceKey): DateInterval
    {
        if (!isset($this->dayStarts[$sourceKey])) {
            [$hours, $minutes] = explode(':', $this->getAttendanceSourceService()->getDayStart($sourceKey));
            $this->dayStarts[$sourceKey] = new DateInterval(sprintf('PT%dH%dM', $hours, $minutes));
        }
        return $this->dayStarts[$sourceKey];
    }

    private function getConnection(): Connection
    {
        return $this->getEntityManager()->getConnection();
    }
}
