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

use DateTime;
use DateTimeZone;
use OrangeHRM\Attendance\Dao\AttendanceDao;
use OrangeHRM\Entity\AttendanceRecord;

/**
 * Fork patch (eSSL device import), see docs/fork-attendance-device-import.md.
 *
 * Turns raw device punches into one attendance record per employee per work day: punch in at the
 * first punch, punch out at the last, whatever is in between (staff also punch when stepping out).
 * A work day starts at `dayStartsAt` and ends at the same time the next morning, so a punch at 02:00
 * closes the evening before rather than opening a new day. Device records are marked by their
 * punch-in note; records without that note (punched on the web) are never read or changed.
 */
class AttendanceDeviceImportService
{
    public const DEVICE_NOTE = 'eSSL device';
    /** A last punch closer than this to the first is a repeated tap, not a punch out */
    public const MIN_WORK_SECONDS = 300;
    public const TIMESTAMP_FORMAT = 'Y-m-d\TH:i:s';

    private const OUTCOME_CREATED = 'created';
    private const OUTCOME_UPDATED = 'updated';
    private const OUTCOME_UNCHANGED = 'unchanged';
    private const OUTCOME_SKIPPED = 'skipped';

    private ?AttendanceDao $attendanceDao = null;

    /**
     * @return AttendanceDao
     */
    public function getAttendanceDao(): AttendanceDao
    {
        return $this->attendanceDao ??= new AttendanceDao();
    }

    /**
     * @param array<array{empCode: string, timestamp: string}> $punches timestamps in TIMESTAMP_FORMAT, in $timezone
     * @param DateTimeZone $timezone the device's timezone
     * @param string $dayStartsAt H:i, when a work day starts; earlier punches belong to the day before
     * @return array{punches: int, created: int, updated: int, unchanged: int, skipped: int, skippedDays: string[], unknownEmpCodes: string[], ambiguousEmpCodes: string[]}
     *     skippedDays: "<empCode> <work date>" for each day left alone because of records not made by the device
     */
    public function import(array $punches, DateTimeZone $timezone, string $dayStartsAt): array
    {
        // empCode => work date => punch times. PHP turns numeric-string keys into ints, hence the casts below.
        $punchesByEmpCode = [];
        foreach ($punches as $punch) {
            $time = DateTime::createFromFormat('!' . self::TIMESTAMP_FORMAT, $punch['timestamp'], $timezone);
            $punchesByEmpCode[$punch['empCode']][$this->getWorkDate($time, $dayStartsAt)][] = $time;
        }
        $empNumbersByEmpCode = $this->getAttendanceDao()->getEmpNumbersByEmployeeIds(
            array_map('strval', array_keys($punchesByEmpCode))
        );

        $result = [
            'punches' => count($punches),
            self::OUTCOME_CREATED => 0,
            self::OUTCOME_UPDATED => 0,
            self::OUTCOME_UNCHANGED => 0,
            self::OUTCOME_SKIPPED => 0,
            'skippedDays' => [],
            'unknownEmpCodes' => [],
            'ambiguousEmpCodes' => [],
        ];
        foreach ($punchesByEmpCode as $empCode => $punchesByDate) {
            $empCode = (string)$empCode;
            $empNumbers = $empNumbersByEmpCode[$empCode] ?? [];
            if (count($empNumbers) === 0) {
                $result['unknownEmpCodes'][] = $empCode;
                continue;
            }
            if (count($empNumbers) > 1) {
                $result['ambiguousEmpCodes'][] = $empCode;
                continue;
            }
            foreach ($punchesByDate as $date => $times) {
                $outcome = $this->importDay($empNumbers[0], (string)$date, $dayStartsAt, $times, $timezone);
                $result[$outcome]++;
                if ($outcome === self::OUTCOME_SKIPPED) {
                    $result['skippedDays'][] = "$empCode $date";
                }
            }
        }
        return $result;
    }

    /**
     * @param DateTime $time
     * @param string $dayStartsAt H:i
     * @return string Y-m-d of the work day the punch belongs to
     */
    private function getWorkDate(DateTime $time, string $dayStartsAt): string
    {
        $date = $time->format('Y-m-d');
        return $time->format('H:i:s') < $dayStartsAt . ':00'
            ? (new DateTime($date))->modify('-1 day')->format('Y-m-d')
            : $date;
    }

    /**
     * @param int $empNumber
     * @param string $date Y-m-d, the work date
     * @param string $dayStartsAt H:i
     * @param DateTime[] $times
     * @param DateTimeZone $timezone
     * @return string one of the OUTCOME_* constants
     */
    private function importDay(
        int $empNumber,
        string $date,
        string $dayStartsAt,
        array $times,
        DateTimeZone $timezone
    ): string {
        $records = $this->getAttendanceDao()->getAttendanceRecordsInWorkDay(
            $empNumber,
            "$date $dayStartsAt:00",
            (new DateTime($date))->modify('+1 day')->format('Y-m-d') . " $dayStartsAt:00"
        );
        $webRecords = array_values(array_filter(
            $records,
            fn (AttendanceRecord $record) => $record->getPunchInNote() !== self::DEVICE_NOTE
        ));
        if (count($webRecords) > 0) {
            // The day keeps a single record: a lone web record may get its punch out from the device,
            // anything else is left for HR
            return count($records) === 1
                ? $this->fillWebPunchOut($webRecords[0], $times, $timezone)
                : self::OUTCOME_SKIPPED;
        }

        $record = $records[0] ?? null;
        if ($record instanceof AttendanceRecord) {
            // Punches seen by earlier syncs may fall outside this request's window: keep them
            $times[] = $this->inTimezone($record->getPunchInUserTime(), $timezone);
            if ($record->getPunchOutUserTime() instanceof DateTime) {
                $times[] = $this->inTimezone($record->getPunchOutUserTime(), $timezone);
            }
        }
        $punchIn = min($times);
        $last = max($times);
        $punchOut = $last->getTimestamp() - $punchIn->getTimestamp() >= self::MIN_WORK_SECONDS ? $last : null;

        if ($record instanceof AttendanceRecord && $this->isUnchanged($record, $punchIn, $punchOut)) {
            return self::OUTCOME_UNCHANGED;
        }
        $outcome = $record instanceof AttendanceRecord ? self::OUTCOME_UPDATED : self::OUTCOME_CREATED;
        if (!$record instanceof AttendanceRecord) {
            $record = new AttendanceRecord();
            $record->getDecorator()->setEmployeeByEmpNumber($empNumber);
            $record->setPunchInNote(self::DEVICE_NOTE);
        }

        $record->setPunchInUserTime($punchIn);
        $record->setPunchInUtcTime($this->inUtc($punchIn));
        $record->setPunchInTimeOffset($this->getOffset($punchIn));
        $record->setPunchInTimezoneName($timezone->getName());
        if ($punchOut === null) {
            $record->setState(AttendanceRecord::STATE_PUNCHED_IN);
            $record->setPunchOutUserTime(null);
            $record->setPunchOutUtcTime(null);
            $record->setPunchOutTimeOffset(null);
            $record->setPunchOutTimezoneName(null);
        } else {
            $record->setState(AttendanceRecord::STATE_PUNCHED_OUT);
            $record->setPunchOutUserTime($punchOut);
            $record->setPunchOutUtcTime($this->inUtc($punchOut));
            $record->setPunchOutTimeOffset($this->getOffset($punchOut));
            $record->setPunchOutTimezoneName($timezone->getName());
        }
        $this->getAttendanceDao()->savePunchRecord($record);
        return $outcome;
    }

    /**
     * A record punched in on the web (or added by hand): its punch in is never touched. Its punch out is
     * filled from the device's last punch, and marked with the device note so that later syncs can move
     * it later as the day goes on. A punch out made on the web is never touched.
     * @param AttendanceRecord $record
     * @param DateTime[] $times
     * @param DateTimeZone $timezone
     * @return string one of the OUTCOME_* constants
     */
    private function fillWebPunchOut(AttendanceRecord $record, array $times, DateTimeZone $timezone): string
    {
        $punchOut = $record->getPunchOutUserTime();
        if ($punchOut instanceof DateTime) {
            if ($record->getPunchOutNote() !== self::DEVICE_NOTE) {
                return self::OUTCOME_SKIPPED;
            }
            $times[] = $this->inTimezone($punchOut, $timezone);
        }
        $last = max($times);
        // The web punch in may be in another timezone: compare in UTC
        $punchIn = new DateTime($record->getPunchInUtcTime()->format('Y-m-d H:i:s'), new DateTimeZone('UTC'));
        if ($last->getTimestamp() - $punchIn->getTimestamp() < self::MIN_WORK_SECONDS) {
            return self::OUTCOME_UNCHANGED;
        }
        if ($punchOut instanceof DateTime && $punchOut->format('Y-m-d H:i:s') === $last->format('Y-m-d H:i:s')) {
            return self::OUTCOME_UNCHANGED;
        }

        $record->setState(AttendanceRecord::STATE_PUNCHED_OUT);
        $record->setPunchOutUserTime($last);
        $record->setPunchOutUtcTime($this->inUtc($last));
        $record->setPunchOutTimeOffset($this->getOffset($last));
        $record->setPunchOutTimezoneName($timezone->getName());
        $record->setPunchOutNote(self::DEVICE_NOTE);
        $this->getAttendanceDao()->savePunchRecord($record);
        return self::OUTCOME_UPDATED;
    }

    /**
     * @param AttendanceRecord $record
     * @param DateTime $punchIn
     * @param DateTime|null $punchOut
     * @return bool
     */
    private function isUnchanged(AttendanceRecord $record, DateTime $punchIn, ?DateTime $punchOut): bool
    {
        $format = 'Y-m-d H:i:s';
        $recordPunchOut = $record->getPunchOutUserTime();
        return $record->getPunchInUserTime()->format($format) === $punchIn->format($format)
            && ($recordPunchOut === null ? null : $recordPunchOut->format($format))
                === ($punchOut === null ? null : $punchOut->format($format));
    }

    /**
     * User times are stored without a timezone: read the wall-clock time as being in $timezone
     * @param DateTime $userTime
     * @param DateTimeZone $timezone
     * @return DateTime
     */
    private function inTimezone(DateTime $userTime, DateTimeZone $timezone): DateTime
    {
        return new DateTime($userTime->format('Y-m-d H:i:s'), $timezone);
    }

    /**
     * @param DateTime $time
     * @return DateTime
     */
    private function inUtc(DateTime $time): DateTime
    {
        return (clone $time)->setTimezone(new DateTimeZone('UTC'));
    }

    /**
     * @param DateTime $time
     * @return string hours from UTC, as the web punch stores it, e.g. "5.5"
     */
    private function getOffset(DateTime $time): string
    {
        return (string)($time->getOffset() / 3600);
    }
}
