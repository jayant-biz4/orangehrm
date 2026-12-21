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
use OrangeHRM\Core\Traits\ORM\EntityManagerHelperTrait;

/**
 * Fork patch (eSSL device), see docs/fork-essl-device.md.
 * The day-end job: closes the records still `PUNCHED IN` on a work day from that employee's last device punch of
 * the day (the presence row's `last_user_time`). Device punches before the cut-off never close a record, so this is
 * what closes the early leavers' records.
 */
class DayCloseService
{
    use EntityManagerHelperTrait;

    /** Work dates from today minus this many days to today: catches up after missed runs */
    public const LOOKBACK_DAYS = 7;

    private ?AttendanceQueryService $attendanceQueryService = null;
    private ?AttendancePunchService $attendancePunchService = null;
    private ?EsslDeviceSettingsService $esslDeviceSettingsService = null;

    public function getAttendanceQueryService(): AttendanceQueryService
    {
        return $this->attendanceQueryService ??= new AttendanceQueryService();
    }

    public function getAttendancePunchService(): AttendancePunchService
    {
        return $this->attendancePunchService ??= new AttendancePunchService();
    }

    public function getEsslDeviceSettingsService(): EsslDeviceSettingsService
    {
        return $this->esslDeviceSettingsService ??= new EsslDeviceSettingsService();
    }

    /**
     * @param string $today Y-m-d, the current work date
     * @return array{days: int, closed: int, leftOpen: int}
     *     days: (employee, work date) presence rows looked at; closed: records given a punch out;
     *     leftOpen: open records of those days that stay open (HR-edited, or no punch 5 minutes after the punch in)
     */
    public function closeDays(string $today): array
    {
        $dayStart = $this->getEsslDeviceSettingsService()->getDayStart();
        $from = (new DateTime($today))->modify('-' . self::LOOKBACK_DAYS . ' days')->format('Y-m-d');
        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            'SELECT presence.emp_number, presence.work_date, presence.last_utc, presence.last_user_time, presence.timezone_name
             FROM ohrm_attendance_device_presence presence
             JOIN ohrm_attendance_source source ON source.id = presence.source_id
             WHERE source.source_key = ? AND presence.work_date BETWEEN ? AND ?
             ORDER BY presence.work_date, presence.emp_number',
            [DeviceImportService::SOURCE_KEY, $from, $today]
        );
        $result = ['days' => count($rows), 'closed' => 0, 'leftOpen' => 0];
        foreach ($rows as $row) {
            $outcome = $this->closeDay((int)$row['emp_number'], $row, $dayStart);
            if ($outcome !== null) {
                $result[$outcome]++;
            }
        }
        return $result;
    }

    /**
     * Only the record the day's last punch belongs to (the latest punched in at or before it) can be closed by it
     * @param array{work_date: string, last_utc: string, last_user_time: string, timezone_name: string} $presence
     * @return string|null 'closed', 'leftOpen', or null when that record is not open
     */
    private function closeDay(int $empNumber, array $presence, string $dayStart): ?string
    {
        $date = $presence['work_date'];
        $records = $this->getAttendanceQueryService()->getRecordsInWorkDay(
            $empNumber,
            "$date $dayStart:00",
            (new DateTime($date))->modify('+1 day')->format('Y-m-d') . " $dayStart:00"
        );
        $last = new DateTime($presence['last_utc'], new DateTimeZone('UTC'));
        $owner = null;
        foreach ($records as $record) {
            $punchIn = $this->getPunchInUtc($record);
            if ($punchIn <= $last->getTimestamp()
                && ($owner === null || $punchIn > $this->getPunchInUtc($owner))) {
                $owner = $record;
            }
        }
        if (!$owner instanceof AttendanceRecordView || $owner->getPunchOutUserTime() !== null) {
            return null;
        }
        if ($owner->getInEditedAt() instanceof DateTime
            || $owner->getOutEditedAt() instanceof DateTime
            || $last->getTimestamp() - $this->getPunchInUtc($owner) < DeviceImportService::MIN_WORK_SECONDS) {
            return 'leftOpen';
        }
        $timezone = new DateTimeZone($presence['timezone_name']);
        $this->getAttendancePunchService()->setPunchOut(
            $owner->getId(),
            new PunchData($empNumber, new DateTime($presence['last_user_time'], $timezone), $timezone, DeviceImportService::DEVICE_NOTE),
            new PunchOrigin(DeviceImportService::SOURCE_KEY)
        );
        return 'closed';
    }

    private function getPunchInUtc(AttendanceRecordView $record): int
    {
        return (new DateTime($record->getPunchInUtcTime()->format('Y-m-d H:i:s'), new DateTimeZone('UTC')))->getTimestamp();
    }
}
