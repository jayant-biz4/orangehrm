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

namespace OrangeHRM\EsslDevice\Service;

use DateTime;
use DateTimeZone;
use OrangeHRM\Attendance\Dto\AttendanceRecordView;
use OrangeHRM\Attendance\Dto\PunchData;
use OrangeHRM\Attendance\Service\AttendancePunchService;
use OrangeHRM\Attendance\Service\AttendanceQueryService;
use OrangeHRM\Attendance\Source\PunchOrigin;
use OrangeHRM\EsslDevice\Dao\DevicePresenceDao;
use OrangeHRM\Pim\Service\EmployeeService;

/**
 * Fork patch (eSSL device), see docs/fork-essl-device.md.
 *
 * Turns raw device punches into one attendance record per employee per work day: punch in at the
 * first punch, punch out at the last, whatever is in between (staff also punch when stepping out).
 * A work day starts at `dayStartsAt` and ends at the same time the next morning, so a punch at 02:00
 * closes the evening before rather than opening a new day. A device record is one whose punch in came
 * from the `essl` source; other records (web, app, bot) never have their punch in changed.
 */
class DeviceImportService
{
    public const SOURCE_KEY = 'essl';
    public const DEVICE_NOTE = 'eSSL device';
    /** A last punch closer than this to the first is a repeated tap, not a punch out */
    public const MIN_WORK_SECONDS = 300;
    public const TIMESTAMP_FORMAT = 'Y-m-d\TH:i:s';

    private const OUTCOME_CREATED = 'created';
    private const OUTCOME_UPDATED = 'updated';
    private const OUTCOME_UNCHANGED = 'unchanged';
    private const OUTCOME_SKIPPED = 'skipped';

    private ?AttendanceQueryService $attendanceQueryService = null;
    private ?AttendancePunchService $attendancePunchService = null;
    private ?EmployeeService $employeeService = null;
    private ?DevicePresenceDao $devicePresenceDao = null;
    private ?EsslDeviceSettingsService $esslDeviceSettingsService = null;
    /** H:i, read once per import: a device punch at or after it is a punch out */
    private ?string $punchOutFrom = null;

    public function getAttendanceQueryService(): AttendanceQueryService
    {
        return $this->attendanceQueryService ??= new AttendanceQueryService();
    }

    public function getAttendancePunchService(): AttendancePunchService
    {
        return $this->attendancePunchService ??= new AttendancePunchService();
    }

    public function getDevicePresenceDao(): DevicePresenceDao
    {
        return $this->devicePresenceDao ??= new DevicePresenceDao();
    }

    public function getEsslDeviceSettingsService(): EsslDeviceSettingsService
    {
        return $this->esslDeviceSettingsService ??= new EsslDeviceSettingsService();
    }

    public function getEmployeeService(): EmployeeService
    {
        return $this->employeeService ??= new EmployeeService();
    }

    /**
     * @param array<array{empCode: string, timestamp: string}> $punches timestamps in TIMESTAMP_FORMAT, in $timezone
     * @param DateTimeZone $timezone the device's timezone
     * @param string $dayStartsAt H:i, when a work day starts; earlier punches belong to the day before
     * @param PunchOrigin $origin the `essl` source and the client that sent the punches
     * @param bool $presenceOnly write device presence only (a back-fill): no attendance record is read or changed
     * @return array{punches: int, created: int, updated: int, unchanged: int, skipped: int, skippedDays: string[], unknownEmpCodes: string[], ambiguousEmpCodes: string[], presenceDays: int}
     *     skippedDays: "<empCode> <work date>" for each day whose punches fell in a record punched out elsewhere;
     *     presenceDays: (employee, work date) rows of device presence inserted or widened by this call
     */
    public function import(
        array $punches,
        DateTimeZone $timezone,
        string $dayStartsAt,
        PunchOrigin $origin,
        bool $presenceOnly = false
    ): array {
        $this->punchOutFrom = $this->getEsslDeviceSettingsService()->getPunchOutFrom();
        // empCode => work date => punch times. PHP turns numeric-string keys into ints, hence the casts below.
        $punchesByEmpCode = [];
        foreach ($punches as $punch) {
            $time = DateTime::createFromFormat('!' . self::TIMESTAMP_FORMAT, $punch['timestamp'], $timezone);
            $punchesByEmpCode[$punch['empCode']][$this->getWorkDate($time, $dayStartsAt)][] = $time;
        }
        $empNumbersByEmpCode = $this->getEmployeeService()->getEmpNumbersByEmployeeIds(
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
            'presenceDays' => 0,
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
                // Whatever R7 does with the day's record, the punches prove the employee was in the office
                if ($this->getDevicePresenceDao()->widen($empNumbers[0], $origin->getSourceKey(), (string)$date, $times, $timezone)) {
                    $result['presenceDays']++;
                }
                if ($presenceOnly) {
                    continue;
                }
                $outcome = $this->importDay($empNumbers[0], (string)$date, $dayStartsAt, $times, $timezone, $origin);
                $result[$outcome]++;
                if ($outcome === self::OUTCOME_SKIPPED) {
                    $result['skippedDays'][] = "$empCode $date";
                }
            }
        }
        return $result;
    }

    /**
     * Whether a device punch is a punch out. Today by time of day: at or after the cut-off setting. This is the
     * only place that decides it: once the device logs carry the In/Out direction, only this test changes.
     * @param DateTime $local wall-clock time of the punch
     */
    public function isExitPunch(DateTime $local): bool
    {
        $this->punchOutFrom ??= $this->getEsslDeviceSettingsService()->getPunchOutFrom();
        return $local->format('H:i') >= $this->punchOutFrom;
    }

    /**
     * @param DateTime[] $times
     * @return DateTime|null the latest exit punch
     */
    private function getLatestExitPunch(array $times): ?DateTime
    {
        $exits = array_filter($times, fn (DateTime $time) => $this->isExitPunch($time));
        return count($exits) === 0 ? null : max($exits);
    }

    /**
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
     * @param DateTime[] $times
     * @return string one of the OUTCOME_* constants
     */
    private function importDay(
        int $empNumber,
        string $date,
        string $dayStartsAt,
        array $times,
        DateTimeZone $timezone,
        PunchOrigin $origin
    ): string {
        $records = $this->getAttendanceQueryService()->getRecordsInWorkDay(
            $empNumber,
            "$date $dayStartsAt:00",
            (new DateTime($date))->modify('+1 day')->format('Y-m-d') . " $dayStartsAt:00"
        );
        if (count($records) === 0) {
            return $this->saveDeviceRecord(null, $empNumber, $times, $timezone, $origin);
        }

        // Each punch belongs to the latest record punched in at or before it: a device record keeps the
        // punches until the next other record starts, another record gets the ones after its punch in
        usort(
            $records,
            fn (AttendanceRecordView $a, AttendanceRecordView $b) => $this->getPunchInTimestamp($a) <=> $this->getPunchInTimestamp($b)
        );
        $timesByRecord = [];
        foreach ($times as $time) {
            $owner = null;
            foreach ($records as $index => $record) {
                if ($this->getPunchInTimestamp($record) <= $time->getTimestamp()) {
                    $owner = $index;
                }
            }
            if ($owner === null) {
                // Before the day's first record: a device record may start earlier, another punch in is kept
                if (!$this->isDeviceRecord($records[0])) {
                    continue;
                }
                $owner = 0;
            }
            $timesByRecord[$owner][] = $time;
        }

        $outcome = self::OUTCOME_UNCHANGED;
        foreach ($timesByRecord as $index => $recordTimes) {
            $record = $records[$index];
            $recordOutcome = $this->isDeviceRecord($record)
                ? $this->saveDeviceRecord($record, $empNumber, $recordTimes, $timezone, $origin)
                : $this->fillPunchOut($record, $empNumber, $recordTimes, $timezone, $origin);
            if ($recordOutcome === self::OUTCOME_UPDATED
                || ($recordOutcome === self::OUTCOME_SKIPPED && $outcome === self::OUTCOME_UNCHANGED)) {
                $outcome = $recordOutcome;
            }
        }
        return $outcome;
    }

    /**
     * R3: a device record is one punched in by the device, whatever its note says now
     */
    private function isDeviceRecord(AttendanceRecordView $record): bool
    {
        return $record->getInSource() === self::SOURCE_KEY;
    }

    /**
     * Creates the day's device record, or merges the punches into it. The punch in is the earliest punch. The punch
     * out is the latest exit punch (at least MIN_WORK_SECONDS after the punch in); punches before the cut-off only
     * prove presence. A punch out already on the record stays when HR edited it, and otherwise moves only later. A
     * merge keeps the notes, and the punch-out source changes to the device only when the punch out changes (R4).
     * @param DateTime[] $times
     * @return string one of the OUTCOME_* constants
     */
    private function saveDeviceRecord(
        ?AttendanceRecordView $record,
        int $empNumber,
        array $times,
        DateTimeZone $timezone,
        PunchOrigin $origin
    ): string {
        $recordPunchOut = null;
        if ($record instanceof AttendanceRecordView) {
            // Punches seen by earlier syncs may fall outside this request's window: keep them
            $times[] = $this->inTimezone($record->getPunchInUserTime(), $timezone);
            if ($record->getPunchOutUserTime() instanceof DateTime) {
                $recordPunchOut = $this->inTimezone($record->getPunchOutUserTime(), $timezone);
            }
        }
        $punchIn = min($times);
        if ($record instanceof AttendanceRecordView && $record->getInEditedAt() instanceof DateTime) {
            $punchIn = $this->inTimezone($record->getPunchInUserTime(), $timezone);
        }
        $exit = $this->getLatestExitPunch($times);
        if ($exit !== null && $exit->getTimestamp() - $punchIn->getTimestamp() < self::MIN_WORK_SECONDS) {
            $exit = null;
        }
        if ($recordPunchOut instanceof DateTime) {
            // The record's own punch out stays: when HR edited it, and when it is no later than the newest exit punch
            // A punch out made elsewhere (Teams, web) is never replaced, even on a device record
            $keep = $record->getOutEditedAt() instanceof DateTime
                || $record->getOutSource() !== self::SOURCE_KEY
                || $exit === null
                || $exit->getTimestamp() <= $recordPunchOut->getTimestamp();
            $punchOut = $keep ? $recordPunchOut : $exit;
        } else {
            $punchOut = $exit;
        }

        if (!$record instanceof AttendanceRecordView) {
            $this->getAttendancePunchService()->createRecord(
                new PunchData($empNumber, $punchIn, $timezone, self::DEVICE_NOTE),
                $punchOut === null ? null : new PunchData($empNumber, $punchOut, $timezone),
                $origin
            );
            return self::OUTCOME_CREATED;
        }
        if ($this->isUnchanged($record, $punchIn, $punchOut)) {
            return self::OUTCOME_UNCHANGED;
        }
        // Any punch out other than the record's own is a device punch
        $outFromDevice = $punchOut !== null
            && ($recordPunchOut === null || $recordPunchOut->getTimestamp() !== $punchOut->getTimestamp());
        $this->getAttendancePunchService()->replacePunches(
            $record->getId(),
            new PunchData($empNumber, $punchIn, $timezone),
            $punchOut === null ? null : new PunchData($empNumber, $punchOut, $timezone),
            $outFromDevice ? $origin : null
        );
        return self::OUTCOME_UPDATED;
    }

    /**
     * A record punched in elsewhere (web, app, bot, or added by hand): its punch in is never touched. Its punch out
     * is filled from the device's latest exit punch, so that later syncs can move it later as the evening goes on.
     * A punch out from another source, or one HR edited, is never touched.
     * @param DateTime[] $times
     * @return string one of the OUTCOME_* constants
     */
    private function fillPunchOut(
        AttendanceRecordView $record,
        int $empNumber,
        array $times,
        DateTimeZone $timezone,
        PunchOrigin $origin
    ): string {
        $punchOut = $record->getPunchOutUserTime();
        if ($punchOut instanceof DateTime && ($record->getOutSource() !== self::SOURCE_KEY || $record->getOutEditedAt() instanceof DateTime)) {
            return $record->getOutSource() !== self::SOURCE_KEY ? self::OUTCOME_SKIPPED : self::OUTCOME_UNCHANGED;
        }
        $exit = $this->getLatestExitPunch($times);
        if ($exit === null || $exit->getTimestamp() - $this->getPunchInTimestamp($record) < self::MIN_WORK_SECONDS) {
            return self::OUTCOME_UNCHANGED;
        }
        if ($punchOut instanceof DateTime
            && $exit->getTimestamp() <= $this->inTimezone($punchOut, $timezone)->getTimestamp()) {
            return self::OUTCOME_UNCHANGED;
        }
        $this->getAttendancePunchService()->setPunchOut(
            $record->getId(),
            new PunchData($empNumber, $exit, $timezone, self::DEVICE_NOTE),
            $origin
        );
        return self::OUTCOME_UPDATED;
    }

    /**
     * Records may be in other timezones: compare their punch in as UTC
     */
    private function getPunchInTimestamp(AttendanceRecordView $record): int
    {
        return (new DateTime($record->getPunchInUtcTime()->format('Y-m-d H:i:s'), new DateTimeZone('UTC')))
            ->getTimestamp();
    }

    private function isUnchanged(AttendanceRecordView $record, DateTime $punchIn, ?DateTime $punchOut): bool
    {
        $format = 'Y-m-d H:i:s';
        $recordPunchOut = $record->getPunchOutUserTime();
        return $record->getPunchInUserTime()->format($format) === $punchIn->format($format)
            && ($recordPunchOut === null ? null : $recordPunchOut->format($format))
                === ($punchOut === null ? null : $punchOut->format($format));
    }

    /**
     * User times are stored without a timezone: read the wall-clock time as being in $timezone
     */
    private function inTimezone(DateTime $userTime, DateTimeZone $timezone): DateTime
    {
        return new DateTime($userTime->format('Y-m-d H:i:s'), $timezone);
    }
}
