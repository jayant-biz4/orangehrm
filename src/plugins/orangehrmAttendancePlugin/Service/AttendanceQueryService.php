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

namespace OrangeHRM\Attendance\Service;

use DateInterval;
use DateTime;
use Doctrine\DBAL\Connection;
use OrangeHRM\Attendance\Dto\AttendanceRecordView;
use OrangeHRM\Core\Traits\ORM\EntityManagerHelperTrait;
use OrangeHRM\Entity\AttendanceRecord;

/**
 * Fork patch (attendance sources): how other plugins read attendance, with the source of each punch.
 * See docs/fork-attendance-sources.md
 */
class AttendanceQueryService
{
    use EntityManagerHelperTrait;

    private ?AttendanceService $attendanceService = null;
    private ?AttendanceSourceService $attendanceSourceService = null;
    /**
     * @var array<string, DateInterval> by source key
     */
    private array $dayStarts = [];

    public function getAttendanceService(): AttendanceService
    {
        return $this->attendanceService ??= new AttendanceService();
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
     * Employees with a record punched in or out from one of the sources, or a device presence row of one of them,
     * whatever the sources' module status (existing records stay evidence)
     * @param string[] $sourceKeys
     * @return int[]
     */
    public function getEmpNumbersWithRecordsFromSources(array $sourceKeys): array
    {
        $empNumbers = $this->getAttendanceService()->getAttendanceRecordSourceDao()->getEmpNumbersWithSources($sourceKeys);
        if ($sourceKeys === []) {
            return $empNumbers;
        }
        // Fork patch (device presence): a day whose record belongs to another source was still seen by the device
        $withPresence = $this->getEntityManager()->getConnection()->fetchFirstColumn(
            'SELECT DISTINCT presence.emp_number FROM ohrm_attendance_device_presence presence
             JOIN ohrm_attendance_source source ON source.id = presence.source_id
             WHERE source.source_key IN (:sourceKeys)',
            ['sourceKeys' => array_values($sourceKeys)],
            ['sourceKeys' => Connection::PARAM_STR_ARRAY]
        );
        return array_values(array_unique(array_merge($empNumbers, array_map('intval', $withPresence))));
    }

    /**
     * Fork patch (device presence): office presence per employee and local work date, from records of any source and from the device presence
     * rows of $sourceKeys. A record belongs to the work day DATE(punch-in user time - day start); the day start is
     * the punch-in source's if it is one of $sourceKeys, else the punch-out source's. A record counts its punch in
     * and punch out when that punch's source is in $sourceKeys; a presence row counts its first and last punch.
     * A day with records but no such punch is listed with no times (seen only by other sources).
     * @param string[] $sourceKeys the sources whose punches prove presence
     * @param int[] $empNumbers
     * @param string $fromDate Y-m-d, the first work date
     * @param string $toDate Y-m-d, the last work date (inclusive)
     * @return array<int, array<string, string[]>> empNumber => work date => distinct punch times
     *     (Y-m-d H:i:s, ascending); dates ascending
     */
    public function getPresencePunches(array $sourceKeys, array $empNumbers, string $fromDate, string $toDate): array
    {
        if ($empNumbers === []) {
            return [];
        }
        // a work day starts at most a day after its date: read punch-ins up to the end of the day after $toDate
        $records = $this->getRecordsFromSources(
            $sourceKeys,
            $empNumbers,
            $fromDate . ' 00:00:00',
            (new DateTime($toDate))->modify('+2 days')->format('Y-m-d') . ' 00:00:00'
        );
        $isPresence = array_flip($sourceKeys);
        $punches = [];
        foreach ($records as $record) {
            $in = $record->getInSource();
            $out = $record->getOutSource();
            $dayKey = isset($isPresence[$in]) || $out === null ? $in : $out;
            $date = $record->getPunchInUserTime()->sub($this->getDayStart($dayKey))->format('Y-m-d');
            if ($date < $fromDate || $date > $toDate) {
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

        if ($sourceKeys !== []) {
            $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
                'SELECT presence.emp_number, presence.work_date, presence.first_user_time, presence.last_user_time
                 FROM ohrm_attendance_device_presence presence
                 JOIN ohrm_attendance_source source ON source.id = presence.source_id
                 WHERE source.source_key IN (:sourceKeys) AND presence.emp_number IN (:empNumbers)
                   AND presence.work_date BETWEEN :fromDate AND :toDate',
                [
                    'sourceKeys' => array_values($sourceKeys),
                    'empNumbers' => array_values($empNumbers),
                    'fromDate' => $fromDate,
                    'toDate' => $toDate,
                ],
                ['sourceKeys' => Connection::PARAM_STR_ARRAY, 'empNumbers' => Connection::PARAM_INT_ARRAY]
            );
            foreach ($rows as $row) {
                $day = &$punches[(int)$row['emp_number']][$row['work_date']];
                $day ??= [];
                $day[] = $row['first_user_time'];
                $day[] = $row['last_user_time'];
            }
            unset($day);
        }

        foreach ($punches as &$days) {
            ksort($days);
            foreach ($days as &$times) {
                // a device record's punches are also the presence row's first and last
                $times = array_values(array_unique($times));
                sort($times);
            }
            unset($times);
        }
        unset($days);
        return $punches;
    }

    private function getDayStart(string $sourceKey): DateInterval
    {
        if (!isset($this->dayStarts[$sourceKey])) {
            [$hours, $minutes] = explode(':', $this->getAttendanceSourceService()->getDayStart($sourceKey));
            $this->dayStarts[$sourceKey] = new DateInterval(sprintf('PT%dH%dM', $hours, $minutes));
        }
        return $this->dayStarts[$sourceKey];
    }

    /**
     * The employee's records, of any source, punched in from $fromUserTime (inclusive) to $toUserTime (exclusive),
     * compared as wall-clock time of each punch's timezone; by id
     * @param string $fromUserTime Y-m-d H:i:s
     * @param string $toUserTime Y-m-d H:i:s
     * @return AttendanceRecordView[]
     */
    public function getRecordsInWorkDay(int $empNumber, string $fromUserTime, string $toUserTime): array
    {
        return $this->toViews(
            $this->getAttendanceService()->getAttendanceDao()
                ->getAttendanceRecordsInWorkDay($empNumber, $fromUserTime, $toUserTime)
        );
    }

    /**
     * Records of the employees punched in from $fromUserTime (inclusive) to $toUserTime (exclusive), compared as
     * wall-clock time; by id. Records of **any** source are returned, so the caller can also tell days seen only by
     * other sources: it filters by $sourceKeys itself, through each record's inSource/outSource
     * @param string[] $sourceKeys the sources the caller is after (see the spec's method name); not used as a filter
     * @param int[] $empNumbers
     * @param string $fromUserTime Y-m-d H:i:s
     * @param string $toUserTime Y-m-d H:i:s
     * @return AttendanceRecordView[]
     */
    public function getRecordsFromSources(
        array $sourceKeys,
        array $empNumbers,
        string $fromUserTime,
        string $toUserTime
    ): array {
        return $this->toViews(
            $this->getAttendanceService()->getAttendanceDao()
                ->getAttendanceRecordsOfEmployeesInRange($empNumbers, $fromUserTime, $toUserTime)
        );
    }

    /**
     * @param AttendanceRecord[] $records
     * @return AttendanceRecordView[]
     */
    private function toViews(array $records): array
    {
        $ids = array_map(fn ($record) => $record->getId(), $records);
        $sourceDao = $this->getAttendanceService()->getAttendanceRecordSourceDao();
        $sources = $sourceDao->getSourceKeys($ids);
        $editedAt = $sourceDao->getEditedAt($ids);

        $views = [];
        foreach ($records as $record) {
            $id = $record->getId();
            $views[] = new AttendanceRecordView(
                $id,
                $record->getEmployee()->getEmpNumber(),
                $record->getState(),
                $record->getPunchInUserTime(),
                $record->getPunchInUtcTime(),
                $record->getPunchInTimezoneName(),
                $record->getPunchInNote(),
                $record->getPunchOutUserTime(),
                $record->getPunchOutUtcTime(),
                $record->getPunchOutNote(),
                $sources[$id]['punchIn'],
                $sources[$id]['punchOut'],
                $editedAt[$id]['punchIn'] ?? null,
                $editedAt[$id]['punchOut'] ?? null
            );
        }
        return $views;
    }
}
