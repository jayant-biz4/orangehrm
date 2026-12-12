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

namespace OrangeHRM\Tests\Attendance\Service;

use DateTime;
use DateTimeZone;
use OrangeHRM\Attendance\Service\AttendanceDeviceImportService;
use OrangeHRM\Config\Config;
use OrangeHRM\Core\Traits\ORM\EntityManagerHelperTrait;
use OrangeHRM\Entity\AttendanceRecord;
use OrangeHRM\Tests\Util\KernelTestCase;
use OrangeHRM\Tests\Util\TestDataService;

/**
 * @group Attendance
 * @group Service
 */
class AttendanceDeviceImportServiceTest extends KernelTestCase
{
    use EntityManagerHelperTrait;

    private const DAY_STARTS_AT = '08:00';

    private AttendanceDeviceImportService $service;
    private DateTimeZone $timezone;

    protected function setUp(): void
    {
        $this->service = new AttendanceDeviceImportService();
        $this->timezone = new DateTimeZone('Asia/Kolkata');
        TestDataService::populate(
            Config::get(Config::PLUGINS_DIR) . '/orangehrmAttendancePlugin/test/fixtures/AttendanceDeviceImportService.yaml'
        );
    }

    public function testFirstAndLastPunchBecomeOneRecord(): void
    {
        $result = $this->import([['1123', '2026-12-07T20:07:00'], ['1123', '2026-12-07T11:46:00'], ['1123', '2026-12-07T14:00:00']]);

        $this->assertSame(1, $result['created']);
        $record = $this->getDeviceRecord(1, '2026-12-07');
        $this->assertSame(AttendanceRecord::STATE_PUNCHED_OUT, $record->getState());
        $this->assertSame('2026-12-07 11:46:00', $record->getPunchInUserTime()->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-07 06:16:00', $record->getPunchInUtcTime()->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-07 20:07:00', $record->getPunchOutUserTime()->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-07 14:37:00', $record->getPunchOutUtcTime()->format('Y-m-d H:i:s'));
        $this->assertSame('5.5', $record->getPunchInTimeOffset());
        $this->assertSame('5.5', $record->getPunchOutTimeOffset());
        $this->assertSame('Asia/Kolkata', $record->getPunchInTimezoneName());
        $this->assertSame('Asia/Kolkata', $record->getPunchOutTimezoneName());
        $this->assertSame(AttendanceDeviceImportService::DEVICE_NOTE, $record->getPunchInNote());
    }

    public function testSinglePunchIsPunchedIn(): void
    {
        $this->import([['1123', '2026-12-08T09:15:00']]);

        $record = $this->getDeviceRecord(1, '2026-12-08');
        $this->assertSame(AttendanceRecord::STATE_PUNCHED_IN, $record->getState());
        $this->assertNull($record->getPunchOutUserTime());
        $this->assertNull($record->getPunchOutUtcTime());
    }

    public function testRepeatedTapIsNotAPunchOut(): void
    {
        $this->import([['1123', '2026-12-08T09:15:00'], ['1123', '2026-12-08T09:19:59']]);

        $this->assertSame(AttendanceRecord::STATE_PUNCHED_IN, $this->getDeviceRecord(1, '2026-12-08')->getState());
    }

    public function testResendingIsUnchanged(): void
    {
        $punches = [['1123', '2026-12-07T11:46:00'], ['1123', '2026-12-07T20:07:00']];
        $this->import($punches);
        $result = $this->import($punches);

        $this->assertSame(['punches' => 2, 'created' => 0, 'updated' => 0, 'unchanged' => 1, 'skipped' => 0, 'skippedDays' => [], 'unknownEmpCodes' => [], 'ambiguousEmpCodes' => []], $result);
        $this->assertSame(1, $this->countRecords(1, '2026-12-07'));
    }

    public function testLaterSyncKeepsPunchesSeenEarlier(): void
    {
        // Record 2 already has the 09:30 punch; this sync only covers the evening
        $result = $this->import([['1123', '2026-12-06T18:10:00']]);

        $this->assertSame(1, $result['updated']);
        $record = $this->getDeviceRecord(1, '2026-12-06');
        $this->assertSame(2, $record->getId());
        $this->assertSame(AttendanceRecord::STATE_PUNCHED_OUT, $record->getState());
        $this->assertSame('2026-12-06 09:30:00', $record->getPunchInUserTime()->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-06 18:10:00', $record->getPunchOutUserTime()->format('Y-m-d H:i:s'));
    }

    public function testEarlierPunchMovesPunchInAndKeepsPunchOut(): void
    {
        $this->import([['1123', '2026-12-06T18:10:00']]);
        $this->import([['1123', '2026-12-06T08:55:00']]);

        $record = $this->getDeviceRecord(1, '2026-12-06');
        $this->assertSame('2026-12-06 08:55:00', $record->getPunchInUserTime()->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-06 18:10:00', $record->getPunchOutUserTime()->format('Y-m-d H:i:s'));
    }

    public function testDayWithAWebRecordIsSkipped(): void
    {
        // The 03:00 punch belongs to the 7th's work day too
        $result = $this->import([['1053', '2026-12-07T10:00:00'], ['1053', '2026-12-07T19:00:00'], ['1053', '2026-12-08T03:00:00']]);

        $this->assertSame(['created' => 0, 'skipped' => 1, 'skippedDays' => ['1053 2026-12-07']], ['created' => $result['created'], 'skipped' => $result['skipped'], 'skippedDays' => $result['skippedDays']]);
        $this->assertSame(1, $this->countRecords(2, '2026-12-07'));
        $this->assertSame(0, $this->countRecords(2, '2026-12-08'));
        $web = $this->getEntityManager()->find(AttendanceRecord::class, 1);
        $this->assertSame('web', $web->getPunchInNote());
        $this->assertSame('2026-12-07 09:00:00', $web->getPunchInUserTime()->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-07 18:00:00', $web->getPunchOutUserTime()->format('Y-m-d H:i:s'));
    }

    public function testOpenWebPunchInGetsItsPunchOutFromTheDevice(): void
    {
        // Web punch in at 09:00; the 08:55 device punch is the walk in and must not move it
        $result = $this->import([['1300', '2026-12-08T08:55:00'], ['1300', '2026-12-08T13:00:00']]);

        $this->assertSame(['created' => 0, 'updated' => 1], ['created' => $result['created'], 'updated' => $result['updated']]);
        $this->assertSame(1, $this->countRecords(7, '2026-12-08'));
        $web = $this->getEntityManager()->find(AttendanceRecord::class, 5);
        $this->assertNull($web->getPunchInNote());
        $this->assertSame('2026-12-08 09:00:00', $web->getPunchInUserTime()->format('Y-m-d H:i:s'));
        $this->assertSame(AttendanceRecord::STATE_PUNCHED_OUT, $web->getState());
        $this->assertSame('2026-12-08 13:00:00', $web->getPunchOutUserTime()->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-08 07:30:00', $web->getPunchOutUtcTime()->format('Y-m-d H:i:s'));
        $this->assertSame('5.5', $web->getPunchOutTimeOffset());
        $this->assertSame('Asia/Kolkata', $web->getPunchOutTimezoneName());
        $this->assertSame(AttendanceDeviceImportService::DEVICE_NOTE, $web->getPunchOutNote());
    }

    public function testDevicePunchOutOnAWebRecordMovesLaterWithLaterSyncs(): void
    {
        $this->import([['1300', '2026-12-08T13:00:00']]);
        $this->import([['1300', '2026-12-08T19:30:00']]);
        $result = $this->import([['1300', '2026-12-08T13:00:00'], ['1300', '2026-12-08T19:30:00']]);

        $this->assertSame(1, $result['unchanged']);
        $web = $this->getEntityManager()->find(AttendanceRecord::class, 5);
        $this->assertSame('2026-12-08 09:00:00', $web->getPunchInUserTime()->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-08 19:30:00', $web->getPunchOutUserTime()->format('Y-m-d H:i:s'));
    }

    public function testDeviceRecordKeepsPunchesUntilALaterWebRecordStarts(): void
    {
        // Device 09:20-13:00, then a bot punch in at 14:00: 13:45 extends the device record, 19:10 closes the bot record
        $result = $this->import([['1400', '2026-12-09T13:45:00'], ['1400', '2026-12-09T19:10:00']]);

        $this->assertSame(['created' => 0, 'updated' => 1, 'skipped' => 0], ['created' => $result['created'], 'updated' => $result['updated'], 'skipped' => $result['skipped']]);
        $this->assertSame(2, $this->countRecords(8, '2026-12-09'));
        $device = $this->getEntityManager()->find(AttendanceRecord::class, 6);
        $this->assertSame('2026-12-09 09:20:00', $device->getPunchInUserTime()->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-09 13:45:00', $device->getPunchOutUserTime()->format('Y-m-d H:i:s'));
        $bot = $this->getEntityManager()->find(AttendanceRecord::class, 7);
        $this->assertSame('2026-12-09 14:00:00', $bot->getPunchInUserTime()->format('Y-m-d H:i:s'));
        $this->assertSame(AttendanceRecord::STATE_PUNCHED_OUT, $bot->getState());
        $this->assertSame('2026-12-09 19:10:00', $bot->getPunchOutUserTime()->format('Y-m-d H:i:s'));
        $this->assertSame(AttendanceDeviceImportService::DEVICE_NOTE, $bot->getPunchOutNote());
    }

    public function testEarlierPunchMovesADeviceRecordThatHasALaterWebRecord(): void
    {
        $this->import([['1400', '2026-12-09T09:05:00']]);

        $this->assertSame('2026-12-09 09:05:00', $this->getEntityManager()->find(AttendanceRecord::class, 6)->getPunchInUserTime()->format('Y-m-d H:i:s'));
        $this->assertSame(AttendanceRecord::STATE_PUNCHED_IN, $this->getEntityManager()->find(AttendanceRecord::class, 7)->getState());
    }

    public function testDevicePunchesBeforeTheWebPunchInDoNotPunchOut(): void
    {
        $result = $this->import([['1300', '2026-12-08T08:55:00']]);

        $this->assertSame(1, $result['unchanged']);
        $web = $this->getEntityManager()->find(AttendanceRecord::class, 5);
        $this->assertSame(AttendanceRecord::STATE_PUNCHED_IN, $web->getState());
        $this->assertNull($web->getPunchOutUserTime());
    }

    public function testPunchesAfterAWebPunchOutAreSkipped(): void
    {
        // Web record 14:00-15:00 after the device record: the 19:00 punch is in its period, and its punch out is the web's
        $result = $this->import([['1200', '2026-12-06T19:00:00']]);

        $this->assertSame(['updated' => 0, 'skipped' => 1], ['updated' => $result['updated'], 'skipped' => $result['skipped']]);
        $device = $this->getEntityManager()->find(AttendanceRecord::class, 3);
        $this->assertSame(AttendanceRecord::STATE_PUNCHED_IN, $device->getState());
        $this->assertNull($device->getPunchOutUserTime());
    }

    public function testEachDayGetsItsOwnRecord(): void
    {
        $result = $this->import([['1123', '2026-12-08T09:00:00'], ['1123', '2026-12-09T09:00:00'], ['1053', '2026-12-08T09:00:00']]);

        $this->assertSame(3, $result['created']);
    }

    public function testUnknownPurgedAndSharedCodesAreReportedNotImported(): void
    {
        $result = $this->import([['7777', '2026-12-08T09:00:00'], ['9999', '2026-12-08T09:00:00'], ['DUP', '2026-12-08T09:00:00'], ['1123', '2026-12-08T09:00:00']]);

        $this->assertSame(['7777', '9999'], $result['unknownEmpCodes']);
        $this->assertSame(['DUP'], $result['ambiguousEmpCodes']);
        $this->assertSame(1, $result['created']);
        $this->assertSame(0, $this->countRecords(3, '2026-12-08') + $this->countRecords(4, '2026-12-08') + $this->countRecords(5, '2026-12-08'));
    }

    public function testPunchesInBetweenAreIgnored(): void
    {
        // In, out for lunch, back, out for an errand, back, leaving
        $this->import([['1123', '2026-12-08T10:00:00'], ['1123', '2026-12-08T13:00:00'], ['1123', '2026-12-08T13:45:00'],
            ['1123', '2026-12-08T16:00:00'], ['1123', '2026-12-08T16:20:00'], ['1123', '2026-12-08T19:30:00']]);

        $record = $this->getDeviceRecord(1, '2026-12-08');
        $this->assertSame('2026-12-08 10:00:00', $record->getPunchInUserTime()->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-08 19:30:00', $record->getPunchOutUserTime()->format('Y-m-d H:i:s'));
        $this->assertSame(1, $this->countRecords(1, '2026-12-08'));
    }

    public function testLeavingAfterMidnightClosesTheDayBefore(): void
    {
        $result = $this->import([['1123', '2026-12-08T10:00:00'], ['1123', '2026-12-09T04:00:00']]);

        $this->assertSame(1, $result['created']);
        $record = $this->getDeviceRecord(1, '2026-12-08');
        $this->assertSame(AttendanceRecord::STATE_PUNCHED_OUT, $record->getState());
        $this->assertSame('2026-12-09 04:00:00', $record->getPunchOutUserTime()->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-08 22:30:00', $record->getPunchOutUtcTime()->format('Y-m-d H:i:s'));
    }

    public function testLeavingAfterMidnightInALaterSync(): void
    {
        $this->import([['1123', '2026-12-08T10:00:00'], ['1123', '2026-12-08T21:00:00']]);
        $result = $this->import([['1123', '2026-12-09T01:30:00']]);

        $this->assertSame(['created' => 0, 'updated' => 1], ['created' => $result['created'], 'updated' => $result['updated']]);
        $this->assertSame('2026-12-09 01:30:00', $this->getDeviceRecord(1, '2026-12-08')->getPunchOutUserTime()->format('Y-m-d H:i:s'));
    }

    public function testForgottenPunchOutDoesNotTakeTheNextDaysPunchIn(): void
    {
        $this->import([['1123', '2026-12-08T10:00:00']]);
        $this->import([['1123', '2026-12-09T09:30:00'], ['1123', '2026-12-09T19:00:00']]);

        $forgotten = $this->getDeviceRecord(1, '2026-12-08');
        $this->assertSame(AttendanceRecord::STATE_PUNCHED_IN, $forgotten->getState());
        $this->assertNull($forgotten->getPunchOutUserTime());
        $nextDay = $this->getDeviceRecord(1, '2026-12-09');
        $this->assertSame('2026-12-09 09:30:00', $nextDay->getPunchInUserTime()->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-09 19:00:00', $nextDay->getPunchOutUserTime()->format('Y-m-d H:i:s'));
    }

    public function testDayStartsAtIsTheBoundary(): void
    {
        $this->import([['1123', '2026-12-08T10:00:00'], ['1123', '2026-12-09T07:59:59'], ['1123', '2026-12-09T08:00:00']]);

        $this->assertSame('2026-12-09 07:59:59', $this->getDeviceRecord(1, '2026-12-08')->getPunchOutUserTime()->format('Y-m-d H:i:s'));
        $nextDay = $this->getDeviceRecord(1, '2026-12-09');
        $this->assertSame('2026-12-09 08:00:00', $nextDay->getPunchInUserTime()->format('Y-m-d H:i:s'));
        $this->assertSame(AttendanceRecord::STATE_PUNCHED_IN, $nextDay->getState());
    }

    public function testFirstPunchBeforeDayStartsWithNoDayBeforeOpensTheDayBefore(): void
    {
        // Known limitation: an arrival before dayStartsAt belongs to the work day before
        $this->import([['1123', '2026-12-09T07:30:00'], ['1123', '2026-12-09T18:00:00']]);

        $this->assertSame('2026-12-09 07:30:00', $this->getDeviceRecord(1, '2026-12-08')->getPunchInUserTime()->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-09 18:00:00', $this->getDeviceRecord(1, '2026-12-09')->getPunchInUserTime()->format('Y-m-d H:i:s'));
    }

    /**
     * @param array<array{0: string, 1: string}> $punches [empCode, timestamp]
     * @return array
     */
    private function import(array $punches): array
    {
        $result = $this->service->import(
            array_map(fn (array $punch) => ['empCode' => $punch[0], 'timestamp' => $punch[1]], $punches),
            $this->timezone,
            self::DAY_STARTS_AT
        );
        $this->getEntityManager()->clear();
        return $result;
    }

    private function getDeviceRecord(int $empNumber, string $workDate): AttendanceRecord
    {
        $records = $this->service->getAttendanceDao()->getAttendanceRecordsInWorkDay(
            $empNumber,
            "$workDate 08:00:00",
            (new DateTime($workDate))->modify('+1 day')->format('Y-m-d') . ' 08:00:00'
        );
        $this->assertCount(1, $records);
        $this->assertSame(AttendanceDeviceImportService::DEVICE_NOTE, $records[0]->getPunchInNote());
        return $records[0];
    }

    private function countRecords(int $empNumber, string $date): int
    {
        return (int)$this->getEntityManager()->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM ohrm_attendance_record WHERE employee_id = ? AND DATE(punch_in_user_time) = ?',
            [$empNumber, $date]
        );
    }
}
