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

use OrangeHRM\Attendance\Dto\PunchData;
use OrangeHRM\Attendance\Source\PunchOrigin;
use OrangeHRM\Attendance\Source\SourceChange;
use OrangeHRM\Core\Exception\DaoException;
use OrangeHRM\Entity\AttendanceRecord;

/**
 * Fork patch (attendance sources): how source plugins write attendance. Every write records its source; the
 * caller holds the transaction. See docs/fork-attendance-sources.md
 */
class AttendancePunchService
{
    private ?AttendanceService $attendanceService = null;

    public function getAttendanceService(): AttendanceService
    {
        return $this->attendanceService ??= new AttendanceService();
    }

    /**
     * @return int the new record's id
     */
    public function createRecord(PunchData $in, ?PunchData $out, PunchOrigin $origin): int
    {
        $record = new AttendanceRecord();
        $record->getDecorator()->setEmployeeByEmpNumber($in->getEmpNumber());
        $record->setPunchInNote($in->getNote());
        $this->setPunchIn($record, $in);
        $this->setOrClearPunchOut($record, $out);
        $record = $this->getAttendanceService()
            ->savePunchRecord($record, new SourceChange($origin, $out === null ? null : $origin));
        return $record->getId();
    }

    /**
     * Sets both punches of a record and its state. A null note keeps the current note; a null $out clears the
     * punch out; a null $outOrigin keeps the punch-out source. The punch-in source never changes.
     */
    public function replacePunches(int $recordId, PunchData $in, ?PunchData $out, ?PunchOrigin $outOrigin): void
    {
        $record = $this->getRecord($recordId);
        if ($in->getNote() !== null) {
            $record->setPunchInNote($in->getNote());
        }
        $this->setPunchIn($record, $in);
        $this->setOrClearPunchOut($record, $out);
        $this->getAttendanceService()->savePunchRecord($record, new SourceChange(null, $out === null ? null : $outOrigin));
    }

    /**
     * Punches the record out. A null note keeps the current note.
     */
    public function setPunchOut(int $recordId, PunchData $out, PunchOrigin $origin): void
    {
        $record = $this->getRecord($recordId);
        $this->setOrClearPunchOut($record, $out);
        $this->getAttendanceService()->savePunchRecord($record, new SourceChange(null, $origin));
    }

    private function getRecord(int $recordId): AttendanceRecord
    {
        $record = $this->getAttendanceService()->getAttendanceDao()->getAttendanceRecordById($recordId);
        if (!$record instanceof AttendanceRecord) {
            throw new DaoException("Attendance record $recordId not found");
        }
        return $record;
    }

    private function setPunchIn(AttendanceRecord $record, PunchData $in): void
    {
        $record->setPunchInUserTime($in->getUserTime());
        $record->setPunchInUtcTime($in->getUtcTime());
        $record->setPunchInTimeOffset($in->getTimezoneOffset());
        $record->setPunchInTimezoneName($in->getTimezoneName());
    }

    private function setOrClearPunchOut(AttendanceRecord $record, ?PunchData $out): void
    {
        if ($out === null) {
            $record->setState(AttendanceRecord::STATE_PUNCHED_IN);
            $record->setPunchOutUserTime(null);
            $record->setPunchOutUtcTime(null);
            $record->setPunchOutTimeOffset(null);
            $record->setPunchOutTimezoneName(null);
            return;
        }
        $record->setState(AttendanceRecord::STATE_PUNCHED_OUT);
        $record->setPunchOutUserTime($out->getUserTime());
        $record->setPunchOutUtcTime($out->getUtcTime());
        $record->setPunchOutTimeOffset($out->getTimezoneOffset());
        $record->setPunchOutTimezoneName($out->getTimezoneName());
        if ($out->getNote() !== null) {
            $record->setPunchOutNote($out->getNote());
        }
    }
}
