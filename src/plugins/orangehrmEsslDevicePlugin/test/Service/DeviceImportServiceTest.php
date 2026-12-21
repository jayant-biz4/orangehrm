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

namespace OrangeHRM\Tests\EsslDevice\Service;

use DateTime;
use DateTimeZone;
use OrangeHRM\Attendance\Dao\AttendanceRecordSourceDao;
use OrangeHRM\Attendance\Dto\AttendanceRecordView;
use OrangeHRM\Attendance\Source\PunchOrigin;
use OrangeHRM\Config\Config;
use OrangeHRM\Core\Traits\ORM\EntityManagerHelperTrait;
use OrangeHRM\EsslDevice\Service\DeviceImportService;
use OrangeHRM\Installer\Migration\Fork\AttendanceSources\SchemaUpdate;
use OrangeHRM\Tests\Util\KernelTestCase;
use OrangeHRM\Tests\Util\TestDataService;

/**
 * Fork patch (eSSL device)
 * @group EsslDevice
 * @group Service
 */
class DeviceImportServiceTest extends KernelTestCase
{
    use EntityManagerHelperTrait;

    private const DAY_STARTS_AT = '08:00';
    private const PUNCHED_IN = 'PUNCHED IN';
    private const PUNCHED_OUT = 'PUNCHED OUT';

    private DeviceImportService $service;
    private DateTimeZone $timezone;

    protected function setUp(): void
    {
        $this->service = new DeviceImportService();
        $this->timezone = new DateTimeZone('Asia/Kolkata');
        TestDataService::populate(
            Config::get(Config::PLUGINS_DIR) . '/orangehrmEsslDevicePlugin/test/fixtures/DeviceImportService.yaml'
        );
        $connection = $this->getEntityManager()->getConnection();
        $connection->executeStatement('DELETE FROM ohrm_attendance_device_presence');
        $connection->executeStatement("DELETE FROM hs_hr_config WHERE name = 'essl_device.punch_out_from'");
        SchemaUpdate::insertSource($connection, 'essl', 'essl_device', true);
        $connection->executeStatement("DELETE FROM ohrm_module WHERE name = 'essl_device'");
        $connection->insert('ohrm_module', ['name' => 'essl_device', 'status' => 1, 'display_name' => 'eSSL Device']);
        // Device records of the fixture: punch in from the device (record 6 also its punch out)
        foreach ([2 => null, 3 => null, 6 => 'essl'] as $recordId => $outKey) {
            $connection->insert('ohrm_attendance_record_source', [
                'attendance_record_id' => $recordId,
                'punch_in_source_id' => $this->getSourceId('essl'),
                'punch_out_source_id' => $outKey === null ? null : $this->getSourceId($outKey),
            ]);
        }
    }

    protected function tearDown(): void
    {
        $connection = $this->getEntityManager()->getConnection();
        $connection->executeStatement('DELETE FROM ohrm_attendance_device_presence');
        $connection->executeStatement('DELETE FROM ohrm_attendance_record_source');
        $connection->executeStatement("DELETE FROM ohrm_module WHERE name = 'essl_device'");
        $connection->executeStatement("DELETE FROM hs_hr_config WHERE name = 'essl_device.punch_out_from'");
    }

    public function testFirstAndLastPunchBecomeOneRecord(): void
    {
        $result = $this->import([['1123', '2026-12-07T20:07:00'], ['1123', '2026-12-07T11:46:00'], ['1123', '2026-12-07T14:00:00']]);

        $this->assertSame(1, $result['created']);
        $record = $this->getDeviceRecord(1, '2026-12-07');
        $this->assertSame(self::PUNCHED_OUT, $record->getState());
        $this->assertSame('2026-12-07 11:46:00', $record->getPunchInUserTime()->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-07 06:16:00', $record->getPunchInUtcTime()->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-07 20:07:00', $record->getPunchOutUserTime()->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-07 14:37:00', $record->getPunchOutUtcTime()->format('Y-m-d H:i:s'));
        $row = $this->getRow($record->getId());
        $this->assertSame('5.5', $row['punch_in_time_offset']);
        $this->assertSame('5.5', $row['punch_out_time_offset']);
        $this->assertSame('Asia/Kolkata', $row['punch_in_timezone_name']);
        $this->assertSame('Asia/Kolkata', $row['punch_out_timezone_name']);
        $this->assertSame(DeviceImportService::DEVICE_NOTE, $record->getPunchInNote());
    }

    public function testSinglePunchIsPunchedIn(): void
    {
        $this->import([['1123', '2026-12-08T09:15:00']]);

        $record = $this->getDeviceRecord(1, '2026-12-08');
        $this->assertSame(self::PUNCHED_IN, $record->getState());
        $this->assertNull($record->getPunchOutUserTime());
        $this->assertNull($record->getPunchOutUtcTime());
    }

    public function testRepeatedTapIsNotAPunchOut(): void
    {
        $this->import([['1123', '2026-12-08T09:15:00'], ['1123', '2026-12-08T09:19:59']]);

        $this->assertSame(self::PUNCHED_IN, $this->getDeviceRecord(1, '2026-12-08')->getState());
    }

    public function testResendingIsUnchanged(): void
    {
        $punches = [['1123', '2026-12-07T11:46:00'], ['1123', '2026-12-07T20:07:00']];
        $this->import($punches);
        $result = $this->import($punches);

        $this->assertSame(['punches' => 2, 'created' => 0, 'updated' => 0, 'unchanged' => 1, 'skipped' => 0, 'skippedDays' => [], 'unknownEmpCodes' => [], 'ambiguousEmpCodes' => [], 'presenceDays' => 0], $result);
        $this->assertSame(1, $this->countRecords(1, '2026-12-07'));
    }

    public function testLaterSyncKeepsPunchesSeenEarlier(): void
    {
        // Record 2 already has the 09:30 punch; this sync only covers the evening
        $result = $this->import([['1123', '2026-12-06T18:10:00']]);

        $this->assertSame(1, $result['updated']);
        $record = $this->getDeviceRecord(1, '2026-12-06');
        $this->assertSame(2, $record->getId());
        $this->assertSame(self::PUNCHED_OUT, $record->getState());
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
        $web = $this->findRecord(1);
        $this->assertSame('web', $web->getPunchInNote());
        $this->assertSame('2026-12-07 09:00:00', $web->getPunchInUserTime()->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-07 18:00:00', $web->getPunchOutUserTime()->format('Y-m-d H:i:s'));
    }

    public function testOpenWebPunchInGetsItsPunchOutFromTheDevice(): void
    {
        // Web punch in at 09:00; the 08:55 device punch is the walk in and must not move it
        $result = $this->import([['1300', '2026-12-08T08:55:00'], ['1300', '2026-12-08T18:40:00']]);

        $this->assertSame(['created' => 0, 'updated' => 1], ['created' => $result['created'], 'updated' => $result['updated']]);
        $this->assertSame(1, $this->countRecords(7, '2026-12-08'));
        $web = $this->findRecord(5);
        $this->assertNull($web->getPunchInNote());
        $this->assertSame('2026-12-08 09:00:00', $web->getPunchInUserTime()->format('Y-m-d H:i:s'));
        $this->assertSame(self::PUNCHED_OUT, $web->getState());
        $this->assertSame('2026-12-08 18:40:00', $web->getPunchOutUserTime()->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-08 13:10:00', $web->getPunchOutUtcTime()->format('Y-m-d H:i:s'));
        $this->assertSame('5.5', $this->getRow(5)['punch_out_time_offset']);
        $this->assertSame('Asia/Kolkata', $this->getRow(5)['punch_out_timezone_name']);
        $this->assertSame(DeviceImportService::DEVICE_NOTE, $web->getPunchOutNote());
    }

    public function testDevicePunchOutOnAWebRecordMovesLaterWithLaterSyncs(): void
    {
        $this->import([['1300', '2026-12-08T18:20:00']]);
        $this->import([['1300', '2026-12-08T19:30:00']]);
        $result = $this->import([['1300', '2026-12-08T18:20:00'], ['1300', '2026-12-08T19:30:00']]);

        $this->assertSame(1, $result['unchanged']);
        $web = $this->findRecord(5);
        $this->assertSame('2026-12-08 09:00:00', $web->getPunchInUserTime()->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-08 19:30:00', $web->getPunchOutUserTime()->format('Y-m-d H:i:s'));
    }

    public function testDeviceRecordKeepsPunchesUntilALaterWebRecordStarts(): void
    {
        // Device 09:20-13:00 (a lunch exit under the old rule), then a bot punch in at 14:00: 13:45 is no exit punch and
        // changes nothing, 19:10 closes the bot record
        $result = $this->import([['1400', '2026-12-09T13:45:00'], ['1400', '2026-12-09T19:10:00']]);

        $this->assertSame(['created' => 0, 'updated' => 1, 'skipped' => 0], ['created' => $result['created'], 'updated' => $result['updated'], 'skipped' => $result['skipped']]);
        $this->assertSame(2, $this->countRecords(8, '2026-12-09'));
        $device = $this->findRecord(6);
        $this->assertSame('2026-12-09 09:20:00', $device->getPunchInUserTime()->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-09 13:00:00', $device->getPunchOutUserTime()->format('Y-m-d H:i:s'));
        $bot = $this->findRecord(7);
        $this->assertSame('2026-12-09 14:00:00', $bot->getPunchInUserTime()->format('Y-m-d H:i:s'));
        $this->assertSame(self::PUNCHED_OUT, $bot->getState());
        $this->assertSame('2026-12-09 19:10:00', $bot->getPunchOutUserTime()->format('Y-m-d H:i:s'));
        $this->assertSame(DeviceImportService::DEVICE_NOTE, $bot->getPunchOutNote());
    }

    public function testEarlierPunchMovesADeviceRecordThatHasALaterWebRecord(): void
    {
        $this->import([['1400', '2026-12-09T09:05:00']]);

        $this->assertSame('2026-12-09 09:05:00', $this->findRecord(6)->getPunchInUserTime()->format('Y-m-d H:i:s'));
        $this->assertSame(self::PUNCHED_IN, $this->findRecord(7)->getState());
    }

    public function testDevicePunchesBeforeTheWebPunchInDoNotPunchOut(): void
    {
        $result = $this->import([['1300', '2026-12-08T08:55:00']]);

        $this->assertSame(1, $result['unchanged']);
        $web = $this->findRecord(5);
        $this->assertSame(self::PUNCHED_IN, $web->getState());
        $this->assertNull($web->getPunchOutUserTime());
    }

    public function testPunchesAfterAWebPunchOutAreSkipped(): void
    {
        // Web record 14:00-15:00 after the device record: the 19:00 punch is in its period, and its punch out is the web's
        $result = $this->import([['1200', '2026-12-06T19:00:00']]);

        $this->assertSame(['updated' => 0, 'skipped' => 1], ['updated' => $result['updated'], 'skipped' => $result['skipped']]);
        $device = $this->findRecord(3);
        $this->assertSame(self::PUNCHED_IN, $device->getState());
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

    public function testAfterMidnightPunchIsNoExitPunchEvenIfItBelongsToTheDayBefore(): void
    {
        // With a day start of 08:00 the 04:00 punch is the day before's, but it is before the cut-off: the day-end job closes the record
        $result = $this->import([['1123', '2026-12-08T10:00:00'], ['1123', '2026-12-09T04:00:00']]);

        $this->assertSame(1, $result['created']);
        $record = $this->getDeviceRecord(1, '2026-12-08');
        $this->assertSame(self::PUNCHED_IN, $record->getState());
        $this->assertNull($record->getPunchOutUserTime());
    }

    public function testAfterMidnightPunchInALaterSyncDoesNotMoveThePunchOut(): void
    {
        $this->import([['1123', '2026-12-08T10:00:00'], ['1123', '2026-12-08T21:00:00']]);
        $result = $this->import([['1123', '2026-12-09T01:30:00']]);

        $this->assertSame(['created' => 0, 'updated' => 0], ['created' => $result['created'], 'updated' => $result['updated']]);
        $this->assertSame('2026-12-08 21:00:00', $this->getDeviceRecord(1, '2026-12-08')->getPunchOutUserTime()->format('Y-m-d H:i:s'));
    }

    public function testForgottenPunchOutDoesNotTakeTheNextDaysPunchIn(): void
    {
        $this->import([['1123', '2026-12-08T10:00:00']]);
        $this->import([['1123', '2026-12-09T09:30:00'], ['1123', '2026-12-09T19:00:00']]);

        $forgotten = $this->getDeviceRecord(1, '2026-12-08');
        $this->assertSame(self::PUNCHED_IN, $forgotten->getState());
        $this->assertNull($forgotten->getPunchOutUserTime());
        $nextDay = $this->getDeviceRecord(1, '2026-12-09');
        $this->assertSame('2026-12-09 09:30:00', $nextDay->getPunchInUserTime()->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-09 19:00:00', $nextDay->getPunchOutUserTime()->format('Y-m-d H:i:s'));
    }

    public function testDayStartsAtIsTheBoundary(): void
    {
        $this->import([['1123', '2026-12-08T10:00:00'], ['1123', '2026-12-09T07:59:59'], ['1123', '2026-12-09T08:00:00']]);

        // 07:59:59 belongs to the 8th's work day (presence), but is no exit punch
        $this->assertNull($this->getDeviceRecord(1, '2026-12-08')->getPunchOutUserTime());
        $this->assertSame(['2026-12-08', '2026-12-09'], array_column($this->getPresence(1), 'work_date'));
        $this->assertSame('2026-12-09 07:59:59', $this->getPresence(1)[0]['last_user_time']);
        $nextDay = $this->getDeviceRecord(1, '2026-12-09');
        $this->assertSame('2026-12-09 08:00:00', $nextDay->getPunchInUserTime()->format('Y-m-d H:i:s'));
        $this->assertSame(self::PUNCHED_IN, $nextDay->getState());
    }

    public function testFirstPunchBeforeDayStartsWithNoDayBeforeOpensTheDayBefore(): void
    {
        // Known limitation: an arrival before dayStartsAt belongs to the work day before
        $this->import([['1123', '2026-12-09T07:30:00'], ['1123', '2026-12-09T18:00:00']]);

        $this->assertSame('2026-12-09 07:30:00', $this->getDeviceRecord(1, '2026-12-08')->getPunchInUserTime()->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-09 18:00:00', $this->getDeviceRecord(1, '2026-12-09')->getPunchInUserTime()->format('Y-m-d H:i:s'));
    }

    public function testDeviceRecordIsToldBySourceNotNote(): void
    {
        // R3: HR changed the device record's note; it is still the device record, and the merge keeps the note
        $this->getEntityManager()->getConnection()->update('ohrm_attendance_record', ['punch_in_note' => 'HR: badge forgotten'], ['id' => 2]);
        $result = $this->import([['1123', '2026-12-06T18:10:00']]);

        $this->assertSame(['created' => 0, 'updated' => 1], ['created' => $result['created'], 'updated' => $result['updated']]);
        $record = $this->getDeviceRecord(1, '2026-12-06');
        $this->assertSame(2, $record->getId());
        $this->assertSame('HR: badge forgotten', $record->getPunchInNote());
        $this->assertSame('essl', $record->getOutSource());
    }

    public function testNoteAloneDoesNotMakeADeviceRecord(): void
    {
        // A record with the device note but punched in on the web gets only its punch out from the device
        $this->getEntityManager()->getConnection()->update('ohrm_attendance_record', ['punch_in_note' => DeviceImportService::DEVICE_NOTE], ['id' => 5]);
        $this->import([['1300', '2026-12-08T08:30:00'], ['1300', '2026-12-08T18:00:00']]);

        $record = $this->findRecord(5);
        $this->assertSame('2026-12-08 09:00:00', $record->getPunchInUserTime()->format('Y-m-d H:i:s'));
        $this->assertSame(['punchIn' => 'unknown', 'punchOut' => 'essl'], $this->getSourceKeys(5));
    }

    public function testFilledPunchOutRecordsTheClient(): void
    {
        $this->import([['1300', '2026-12-08T18:30:00']]);

        $this->assertSame(['punchIn' => 'unknown', 'punchOut' => 'essl'], $this->getSourceKeys(5));
        $this->assertEquals(77, $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT punch_out_client_id FROM ohrm_attendance_record_source WHERE attendance_record_id = 5'
        ));
    }

    public function testMergeKeepsAnOtherPunchOutSource(): void
    {
        // R4: device record 2 was punched out on the web at 17:00
        $connection = $this->getEntityManager()->getConnection();
        $connection->update('ohrm_attendance_record', [
            'punch_out_utc_time' => '2026-12-06 11:30:00', 'punch_out_user_time' => '2026-12-06 17:00:00',
            'punch_out_time_offset' => '5.5', 'punch_out_timezone_name' => 'Asia/Kolkata', 'state' => self::PUNCHED_OUT,
        ], ['id' => 2]);
        $connection->update('ohrm_attendance_record_source', ['punch_out_source_id' => $this->getSourceId('web')], ['attendance_record_id' => 2]);

        $this->import([['1123', '2026-12-06T09:00:00']]);
        $this->assertSame(['punchIn' => 'essl', 'punchOut' => 'web'], $this->getSourceKeys(2));

        // I-1: a later exit punch never replaces a punch out made elsewhere
        $this->import([['1123', '2026-12-06T18:10:00']]);
        $this->assertSame(['punchIn' => 'essl', 'punchOut' => 'web'], $this->getSourceKeys(2));
        $this->assertSame('2026-12-06 17:00:00', $this->findRecord(2)->getPunchOutUserTime()->format('Y-m-d H:i:s'));
    }

    public function testEarlierPunchMovesPunchInOfAnOpenDeviceRecordAndDoesNotPunchOut(): void
    {
        // Record 2 is punched in at 09:30 with no punch out; another location's PC sends an earlier tap. The old
        // punch in is no exit punch (before the cut-off): the record stays open
        $this->import([['1123', '2026-12-06T08:30:00']]);

        $record = $this->findRecord(2);
        $this->assertSame('2026-12-06 08:30:00', $record->getPunchInUserTime()->format('Y-m-d H:i:s'));
        $this->assertNull($record->getPunchOutUserTime());
        $this->assertSame(self::PUNCHED_IN, $record->getState());
        $this->assertSame(['punchIn' => 'essl', 'punchOut' => null], $this->getSourceKeys(2));
    }

    public function testCreatedRecordIsFromTheDevice(): void
    {
        $this->import([['1123', '2026-12-08T09:15:00']]);

        $record = $this->getDeviceRecord(1, '2026-12-08');
        $this->assertSame(['punchIn' => 'essl', 'punchOut' => null], $this->getSourceKeys($record->getId()));
    }

    public function testPresenceRecordedOnASkippedDay(): void
    {
        // Employee 2's web record 09:00-18:00 stays as it is; the device punches still prove presence
        $result = $this->import([['1053', '2026-12-07T09:35:00'], ['1053', '2026-12-07T18:40:00']]);

        $this->assertSame(1, $result['skipped']);
        $this->assertSame(1, $result['presenceDays']);
        $this->assertSame('2026-12-07 18:00:00', $this->findRecord(1)->getPunchOutUserTime()->format('Y-m-d H:i:s'));
        $this->assertEquals([[
            'emp_number' => 2, 'work_date' => '2026-12-07', 'source' => 'essl',
            'first_utc' => '2026-12-07 04:05:00', 'last_utc' => '2026-12-07 13:10:00',
            'first_user_time' => '2026-12-07 09:35:00', 'last_user_time' => '2026-12-07 18:40:00',
            'timezone_offset' => '5.5', 'timezone_name' => 'Asia/Kolkata',
        ]], $this->getPresence(2));
    }

    public function testPresenceRecordedOnCreatedAndUpdatedDays(): void
    {
        // 12-07 creates a record; 12-06 updates device record 2; 12-08 is a single punch
        $result = $this->import([
            ['1123', '2026-12-07T11:46:00'], ['1123', '2026-12-07T20:07:00'],
            ['1123', '2026-12-06T18:10:00'], ['1123', '2026-12-08T09:15:00'],
        ]);

        $this->assertSame(['created' => 2, 'updated' => 1, 'presenceDays' => 3], ['created' => $result['created'], 'updated' => $result['updated'], 'presenceDays' => $result['presenceDays']]);
        $presence = array_column($this->getPresence(1), null, 'work_date');
        $this->assertSame(['2026-12-06', '2026-12-07', '2026-12-08'], array_keys($presence));
        $this->assertSame('2026-12-07 11:46:00', $presence['2026-12-07']['first_user_time']);
        $this->assertSame('2026-12-07 20:07:00', $presence['2026-12-07']['last_user_time']);
        $this->assertSame('2026-12-07 06:16:00', $presence['2026-12-07']['first_utc']);
        $this->assertSame('2026-12-08 09:15:00', $presence['2026-12-08']['first_user_time']);
        $this->assertSame('2026-12-08 09:15:00', $presence['2026-12-08']['last_user_time']);
    }

    public function testPresenceWorkDateFollowsDayStart(): void
    {
        $this->import([['1123', '2026-12-09T07:30:00']]);

        $this->assertSame(['2026-12-08'], array_column($this->getPresence(1), 'work_date'));
    }

    public function testPresenceUpsertIsIdempotent(): void
    {
        $punches = [['1123', '2026-12-07T11:46:00'], ['1123', '2026-12-07T20:07:00']];
        $this->assertSame(1, $this->import($punches)['presenceDays']);
        $before = $this->getPresence(1);

        $this->assertSame(0, $this->import($punches)['presenceDays']);
        $this->assertEquals($before, $this->getPresence(1));
        // A narrower later send does not shrink the day; a wider one widens it
        $this->assertSame(0, $this->import([['1123', '2026-12-07T12:00:00']])['presenceDays']);
        $this->assertSame(1, $this->import([['1123', '2026-12-07T21:00:00']])['presenceDays']);
        $rows = $this->getPresence(1);
        $this->assertCount(1, $rows);
        $this->assertSame('2026-12-07 11:46:00', $rows[0]['first_user_time']);
        $this->assertSame('2026-12-07 21:00:00', $rows[0]['last_user_time']);
    }

    public function testPresenceOnlyWritesRowsAndTouchesNoRecord(): void
    {
        // HR edited device record 2; web record 5 is open; web record 1 is closed; 1123 has no record on the 7th
        $this->getEntityManager()->getConnection()->update('ohrm_attendance_record', ['punch_in_note' => 'HR: badge forgotten'], ['id' => 2]);
        $before = $this->snapshotRecords();

        $result = $this->import([
            ['1123', '2026-12-06T08:30:00'], ['1123', '2026-12-06T18:10:00'], ['1123', '2026-12-07T11:46:00'],
            ['1300', '2026-12-08T08:55:00'], ['1300', '2026-12-08T13:00:00'], ['1053', '2026-12-07T09:35:00'],
            ['7777', '2026-12-07T09:35:00'],
        ], true);

        $this->assertSame(
            ['punches' => 7, 'created' => 0, 'updated' => 0, 'unchanged' => 0, 'skipped' => 0, 'skippedDays' => [], 'unknownEmpCodes' => ['7777'], 'ambiguousEmpCodes' => [], 'presenceDays' => 4],
            $result
        );
        $this->assertSame($before, $this->snapshotRecords());
        $this->assertSame(2, count($this->getPresence(1)));
        $this->assertSame('2026-12-06 08:30:00', $this->getPresence(1)[0]['first_user_time']);
        $this->assertSame('2026-12-06 18:10:00', $this->getPresence(1)[0]['last_user_time']);
        $this->assertSame(1, count($this->getPresence(7)));
        $this->assertSame(1, count($this->getPresence(2)));
    }

    public function testPresenceOnlyFalseBehavesAsBefore(): void
    {
        $result = $this->import([['1123', '2026-12-07T11:46:00']], false);

        $this->assertSame(['created' => 1, 'presenceDays' => 1], ['created' => $result['created'], 'presenceDays' => $result['presenceDays']]);
    }

    public function testLunchExitOnATeamsRecordLeavesItOpenThenTheEveningClosesIt(): void
    {
        // Review focus 1: web/Teams punch in 09:00 (record 5); the device sees the lunch exit and return
        $result = $this->import([['1300', '2026-12-08T13:05:00'], ['1300', '2026-12-08T14:02:00']]);

        $this->assertSame(['updated' => 0, 'unchanged' => 1], ['updated' => $result['updated'], 'unchanged' => $result['unchanged']]);
        $record = $this->findRecord(5);
        $this->assertSame(self::PUNCHED_IN, $record->getState());
        $this->assertNull($record->getPunchOutUserTime());
        $this->assertSame(1, $this->countRecords(7, '2026-12-08'));

        $this->import([['1300', '2026-12-08T18:40:00']]);
        $record = $this->findRecord(5);
        $this->assertSame(self::PUNCHED_OUT, $record->getState());
        $this->assertSame('2026-12-08 18:40:00', $record->getPunchOutUserTime()->format('Y-m-d H:i:s'));
        $this->assertSame(1, $this->countRecords(7, '2026-12-08'));
    }

    public function testLunchPunchesStillCountAsPresence(): void
    {
        $result = $this->import([['1300', '2026-12-08T13:05:00'], ['1300', '2026-12-08T14:02:00']]);

        $this->assertSame(1, $result['presenceDays']);
        $this->assertSame('2026-12-08 13:05:00', $this->getPresence(7)[0]['first_user_time']);
        $this->assertSame('2026-12-08 14:02:00', $this->getPresence(7)[0]['last_user_time']);
    }

    public function testEarlyLeaverDeviceRecordStaysOpen(): void
    {
        // Review focus 2: device-only, 09:40 and 16:10; the day-end job closes it
        $result = $this->import([['1123', '2026-12-08T09:40:00'], ['1123', '2026-12-08T16:10:00']]);

        $this->assertSame(1, $result['created']);
        $record = $this->getDeviceRecord(1, '2026-12-08');
        $this->assertSame(self::PUNCHED_IN, $record->getState());
        $this->assertSame('2026-12-08 09:40:00', $record->getPunchInUserTime()->format('Y-m-d H:i:s'));
        $this->assertNull($record->getPunchOutUserTime());
        $this->assertSame('2026-12-08 16:10:00', $this->getPresence(1)[0]['last_user_time']);
    }

    public function testDeviceRecordPunchOutIsTheLatestExitPunch(): void
    {
        $this->import([['1123', '2026-12-08T09:40:00'], ['1123', '2026-12-08T18:00:00'], ['1123', '2026-12-08T13:00:00'], ['1123', '2026-12-08T19:15:00']]);

        $this->assertSame('2026-12-08 19:15:00', $this->getDeviceRecord(1, '2026-12-08')->getPunchOutUserTime()->format('Y-m-d H:i:s'));
    }

    public function testExitPunchAtTheCutOffCounts(): void
    {
        $this->assertTrue($this->service->isExitPunch(new DateTime('2026-12-08 18:00:00')));
        $this->assertFalse($this->service->isExitPunch(new DateTime('2026-12-08 17:59:59')));
        $this->assertTrue($this->service->isExitPunch(new DateTime('2026-12-08 23:59:59')));
    }

    public function testCutOffComesFromTheSetting(): void
    {
        $this->getEntityManager()->getConnection()->executeStatement("DELETE FROM hs_hr_config WHERE name = 'essl_device.punch_out_from'");
        $this->getEntityManager()->getConnection()->insert('hs_hr_config', ['name' => 'essl_device.punch_out_from', 'value' => '16:00']);

        $this->import([['1123', '2026-12-08T09:40:00'], ['1123', '2026-12-08T16:10:00']]);

        $this->assertSame('2026-12-08 16:10:00', $this->getDeviceRecord(1, '2026-12-08')->getPunchOutUserTime()->format('Y-m-d H:i:s'));
    }

    public function testRepeatedTapAfterTheCutOffIsNotAPunchOut(): void
    {
        // Within 5 minutes of the punch in
        $this->import([['1123', '2026-12-08T18:10:00'], ['1123', '2026-12-08T18:13:00']]);

        $this->assertSame(self::PUNCHED_IN, $this->getDeviceRecord(1, '2026-12-08')->getState());
    }

    public function testRepeatedTapAfterTheCutOffOnAnOpenWebRecordIsNotAPunchOut(): void
    {
        $this->getEntityManager()->getConnection()->update('ohrm_attendance_record', [
            'punch_in_utc_time' => '2026-12-08 12:40:00', 'punch_in_user_time' => '2026-12-08 18:10:00',
        ], ['id' => 5]);

        $this->import([['1300', '2026-12-08T18:13:00']]);

        $this->assertSame(self::PUNCHED_IN, $this->findRecord(5)->getState());
    }

    public function testRecordWithATeamsPunchOutIsSkippedEvenForAnExitPunch(): void
    {
        $connection = $this->getEntityManager()->getConnection();
        $connection->update('ohrm_attendance_record', [
            'punch_out_utc_time' => '2026-12-08 08:30:00', 'punch_out_user_time' => '2026-12-08 14:00:00',
            'punch_out_time_offset' => '5.5', 'punch_out_timezone_name' => 'Asia/Kolkata', 'state' => self::PUNCHED_OUT,
        ], ['id' => 5]);
        $connection->insert('ohrm_attendance_record_source', [
            'attendance_record_id' => 5, 'punch_in_source_id' => $this->getSourceId('unknown'),
            'punch_out_source_id' => $this->getSourceId('web'),
        ]);

        $result = $this->import([['1300', '2026-12-08T19:30:00']]);

        $this->assertSame(['updated' => 0, 'skipped' => 1], ['updated' => $result['updated'], 'skipped' => $result['skipped']]);
        $this->assertSame('2026-12-08 14:00:00', $this->findRecord(5)->getPunchOutUserTime()->format('Y-m-d H:i:s'));
    }

    public function testHrEditedPunchOutOfADeviceRecordIsKept(): void
    {
        // Review focus 3
        $this->import([['1123', '2026-12-08T09:40:00'], ['1123', '2026-12-08T18:20:00']]);
        $id = $this->getDeviceRecord(1, '2026-12-08')->getId();
        $connection = $this->getEntityManager()->getConnection();
        $connection->update('ohrm_attendance_record', ['punch_out_user_time' => '2026-12-08 19:00:00', 'punch_out_utc_time' => '2026-12-08 13:30:00'], ['id' => $id]);
        $connection->update('ohrm_attendance_record_source', ['punch_out_edited_at' => '2026-12-09 10:00:00'], ['attendance_record_id' => $id]);

        $result = $this->import([['1123', '2026-12-08T19:30:00']]);

        $this->assertSame(['updated' => 0, 'unchanged' => 1], ['updated' => $result['updated'], 'unchanged' => $result['unchanged']]);
        $this->assertSame('2026-12-08 19:00:00', $this->getDeviceRecord(1, '2026-12-08')->getPunchOutUserTime()->format('Y-m-d H:i:s'));
    }

    public function testHrEditedPunchOutOnAWebRecordFilledByTheDeviceIsKept(): void
    {
        $this->import([['1300', '2026-12-08T18:20:00']]);
        $connection = $this->getEntityManager()->getConnection();
        $connection->update('ohrm_attendance_record', ['punch_out_user_time' => '2026-12-08 19:00:00', 'punch_out_utc_time' => '2026-12-08 13:30:00'], ['id' => 5]);
        $connection->update('ohrm_attendance_record_source', ['punch_out_edited_at' => '2026-12-09 10:00:00'], ['attendance_record_id' => 5]);

        $this->import([['1300', '2026-12-08T20:30:00']]);

        $this->assertSame('2026-12-08 19:00:00', $this->findRecord(5)->getPunchOutUserTime()->format('Y-m-d H:i:s'));
    }

    public function testDevicePunchOutMovesOnlyLater(): void
    {
        $this->import([['1123', '2026-12-08T09:40:00'], ['1123', '2026-12-08T19:30:00']]);

        $this->import([['1123', '2026-12-08T18:10:00']]);
        $this->assertSame('2026-12-08 19:30:00', $this->getDeviceRecord(1, '2026-12-08')->getPunchOutUserTime()->format('Y-m-d H:i:s'));

        $this->import([['1123', '2026-12-08T20:05:00']]);
        $this->assertSame('2026-12-08 20:05:00', $this->getDeviceRecord(1, '2026-12-08')->getPunchOutUserTime()->format('Y-m-d H:i:s'));
    }

    public function testPunchOutBeforeTheCutOffFromTheOldRulesIsLeftAlone(): void
    {
        // Record 6: punched out at 13:00 by the old rule; a later non-exit punch changes nothing
        $this->import([['1400', '2026-12-09T13:20:00']]);

        $this->assertSame('2026-12-09 13:00:00', $this->findRecord(6)->getPunchOutUserTime()->format('Y-m-d H:i:s'));
    }

    public function testDayStartFromTheSettingKeepsAnEarlyPunchOnItsOwnDay(): void
    {
        // Review focus 4: with a day start of 00:00 a 07:45 punch is on its own calendar day
        $this->import([['1123', '2026-12-09T07:45:00'], ['1123', '2026-12-09T18:30:00']], false, '00:00');

        $record = $this->getDeviceRecordWithDayStart(1, '2026-12-09', '00:00');
        $this->assertSame('2026-12-09 07:45:00', $record->getPunchInUserTime()->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-09 18:30:00', $record->getPunchOutUserTime()->format('Y-m-d H:i:s'));
        $this->assertSame(['2026-12-09'], array_column($this->getPresence(1), 'work_date'));
    }

    private function snapshotRecords(): array
    {
        $connection = $this->getEntityManager()->getConnection();
        return [
            $connection->fetchAllAssociative('SELECT * FROM ohrm_attendance_record ORDER BY id'),
            $connection->fetchAllAssociative('SELECT * FROM ohrm_attendance_record_source ORDER BY attendance_record_id'),
        ];
    }

    public function testNoPresenceForUnknownCodes(): void
    {
        $result = $this->import([['7777', '2026-12-08T09:00:00'], ['9999', '2026-12-08T09:00:00'], ['DUP', '2026-12-08T09:00:00']]);

        $this->assertSame(0, $result['presenceDays']);
        $this->assertSame(0, (int)$this->getEntityManager()->getConnection()->fetchOne('SELECT COUNT(*) FROM ohrm_attendance_device_presence'));
    }

    public function testResponseHasPresenceDays(): void
    {
        $result = $this->import([['1123', '2026-12-08T09:00:00'], ['1053', '2026-12-08T09:00:00']]);

        $this->assertSame(2, $result['presenceDays']);
    }

    /**
     * @param array<array{0: string, 1: string}> $punches [empCode, timestamp]
     * @return array
     */
    private function import(array $punches, bool $presenceOnly = false, string $dayStartsAt = self::DAY_STARTS_AT): array
    {
        $result = $this->service->import(
            array_map(fn (array $punch) => ['empCode' => $punch[0], 'timestamp' => $punch[1]], $punches),
            $this->timezone,
            $dayStartsAt,
            new PunchOrigin('essl', 77),
            $presenceOnly
        );
        $this->getEntityManager()->clear();
        return $result;
    }

    private function getDeviceRecord(int $empNumber, string $workDate): AttendanceRecordView
    {
        return $this->getDeviceRecordWithDayStart($empNumber, $workDate, self::DAY_STARTS_AT);
    }

    private function getDeviceRecordWithDayStart(int $empNumber, string $workDate, string $dayStart): AttendanceRecordView
    {
        $records = $this->service->getAttendanceQueryService()->getRecordsInWorkDay(
            $empNumber,
            "$workDate $dayStart:00",
            (new DateTime($workDate))->modify('+1 day')->format('Y-m-d') . " $dayStart:00"
        );
        $this->assertCount(1, $records);
        $this->assertSame('essl', $records[0]->getInSource());
        return $records[0];
    }

    private function findRecord(int $id): AttendanceRecordView
    {
        $empNumber = (int)$this->getEntityManager()->getConnection()->fetchOne(
            'SELECT employee_id FROM ohrm_attendance_record WHERE id = ?',
            [$id]
        );
        foreach ($this->service->getAttendanceQueryService()->getRecordsInWorkDay($empNumber, '2000-01-01 00:00:00', '2100-01-01 00:00:00') as $record) {
            if ($record->getId() === $id) {
                return $record;
            }
        }
        $this->fail("No record $id");
    }

    private function getPresence(int $empNumber): array
    {
        return $this->getEntityManager()->getConnection()->fetchAllAssociative(
            'SELECT presence.emp_number, presence.work_date, source.source_key AS source, presence.first_utc, presence.last_utc,
                    presence.first_user_time, presence.last_user_time, presence.timezone_offset, presence.timezone_name
             FROM ohrm_attendance_device_presence presence
             JOIN ohrm_attendance_source source ON source.id = presence.source_id
             WHERE presence.emp_number = ? ORDER BY presence.work_date',
            [$empNumber]
        );
    }

    private function getRow(int $id): array
    {
        return $this->getEntityManager()->getConnection()->fetchAssociative(
            'SELECT * FROM ohrm_attendance_record WHERE id = ?',
            [$id]
        );
    }

    private function getSourceId(string $key): int
    {
        return (int)$this->getEntityManager()->getConnection()->fetchOne(
            'SELECT id FROM ohrm_attendance_source WHERE source_key = ?',
            [$key]
        );
    }

    /**
     * @return array{punchIn: string, punchOut: string|null}
     */
    private function getSourceKeys(int $recordId): array
    {
        return (new AttendanceRecordSourceDao())->getSourceKeys([$recordId])[$recordId];
    }

    private function countRecords(int $empNumber, string $date): int
    {
        return (int)$this->getEntityManager()->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM ohrm_attendance_record WHERE employee_id = ? AND DATE(punch_in_user_time) = ?',
            [$empNumber, $date]
        );
    }
}
