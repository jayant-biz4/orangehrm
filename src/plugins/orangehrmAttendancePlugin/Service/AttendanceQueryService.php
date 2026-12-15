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

use OrangeHRM\Attendance\Dto\AttendanceRecordView;
use OrangeHRM\Entity\AttendanceRecord;

/**
 * Fork patch (attendance sources): how other plugins read attendance, with the source of each punch.
 * See docs/fork-attendance-sources.md
 */
class AttendanceQueryService
{
    private ?AttendanceService $attendanceService = null;

    public function getAttendanceService(): AttendanceService
    {
        return $this->attendanceService ??= new AttendanceService();
    }

    /**
     * Employees with a record punched in or out from one of the sources, whatever the sources' module status
     * (existing records stay evidence)
     * @param string[] $sourceKeys
     * @return int[]
     */
    public function getEmpNumbersWithRecordsFromSources(array $sourceKeys): array
    {
        return $this->getAttendanceService()->getAttendanceRecordSourceDao()->getEmpNumbersWithSources($sourceKeys);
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
