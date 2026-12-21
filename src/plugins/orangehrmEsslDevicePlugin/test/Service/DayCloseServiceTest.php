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

use DateTimeZone;
use OrangeHRM\Attendance\Dao\AttendanceRecordSourceDao;
use OrangeHRM\Attendance\Dto\AttendanceRecordView;
use OrangeHRM\Attendance\Source\PunchOrigin;
use OrangeHRM\Config\Config;
use OrangeHRM\Core\Traits\ORM\EntityManagerHelperTrait;
use OrangeHRM\EsslDevice\Service\DayCloseService;
use OrangeHRM\EsslDevice\Service\DeviceImportService;
use OrangeHRM\Installer\Migration\Fork\AttendanceSources\SchemaUpdate;
use OrangeHRM\Tests\Util\KernelTestCase;
use OrangeHRM\Tests\Util\TestDataService;

/**
 * Fork patch (eSSL device)
 * @group EsslDevice
 * @group Service
 */
class DayCloseServiceTest extends KernelTestCase
{
    use EntityManagerHelperTrait;

    private DayCloseService $service;
    private DeviceImportService $importService;

    protected function setUp(): void
    {
        $this->service = new DayCloseService();
        $this->importService = new DeviceImportService();
        TestDataService::populate(
            Config::get(Config::PLUGINS_DIR) . '/orangehrmEsslDevicePlugin/test/fixtures/DeviceImportService.yaml'
        );
        $connection = $this->getEntityManager()->getConnection();
        $connection->executeStatement('DELETE FROM ohrm_attendance_device_presence');
        $connection->executeStatement("DELETE FROM hs_hr_config WHERE name LIKE 'essl_device.%'");
        SchemaUpdate::insertSource($connection, 'essl', 'essl_device', true);
        $connection->executeStatement("DELETE FROM ohrm_module WHERE name = 'essl_device'");
        $connection->insert('ohrm_module', ['name' => 'essl_device', 'status' => 1, 'display_name' => 'eSSL Device']);
        // Fixture record 6 is a device record punched out by the device; 2 and 3 are open device records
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
        $connection->executeStatement("DELETE FROM hs_hr_config WHERE name LIKE 'essl_device.%'");
    }

    /**
     * @param array<array{0: string, 1: string}> $punches [empCode, timestamp]
     */
    private function import(array $punches): void
    {
        $this->importService->import(
            array_map(fn (array $punch) => ['empCode' => $punch[0], 'timestamp' => $punch[1]], $punches),
            new DateTimeZone('Asia/Kolkata'),
            '00:00',
            new PunchOrigin('essl', 77)
        );
        $this->getEntityManager()->clear();
    }

    private function getRecords(int $empNumber, string $date): array
    {
        $records = $this->service->getAttendanceQueryService()->getRecordsInWorkDay($empNumber, "$date 00:00:00", "$date 23:59:59");
        usort($records, fn (AttendanceRecordView $a, AttendanceRecordView $b) => $a->getId() <=> $b->getId());
        return $records;
    }

    private function getOnlyRecord(int $empNumber, string $date): AttendanceRecordView
    {
        $records = $this->getRecords($empNumber, $date);
        $this->assertCount(1, $records);
        return $records[0];
    }

    private function out(AttendanceRecordView $record): ?string
    {
        return $record->getPunchOutUserTime() === null ? null : $record->getPunchOutUserTime()->format('Y-m-d H:i:s');
    }

    private function close(string $today): array
    {
        $result = $this->service->closeDays($today);
        $this->getEntityManager()->clear();
        return $result;
    }

    private function getSourceId(string $key): int
    {
        return (int)$this->getEntityManager()->getConnection()->fetchOne(
            'SELECT id FROM ohrm_attendance_source WHERE source_key = ?',
            [$key]
        );
    }

    public function testEarlyLeaverIsClosedFromPresence(): void
    {
        // Review focus 2
        $this->import([['1123', '2026-12-08T09:40:00'], ['1123', '2026-12-08T16:10:00']]);
        $this->assertNull($this->getOnlyRecord(1, '2026-12-08')->getPunchOutUserTime());

        $result = $this->close('2026-12-08');

        $this->assertSame(['days' => 1, 'closed' => 1, 'leftOpen' => 0], $result);
        $record = $this->getOnlyRecord(1, '2026-12-08');
        $this->assertSame('PUNCHED OUT', $record->getState());
        $this->assertSame('2026-12-08 16:10:00', $this->out($record));
        $this->assertSame('2026-12-08 10:40:00', $record->getPunchOutUtcTime()->format('Y-m-d H:i:s'));
        $this->assertSame('eSSL device', $record->getPunchOutNote());
        $this->assertSame('essl', $record->getOutSource());
        $this->assertSame('2026-12-08 09:40:00', $record->getPunchInUserTime()->format('Y-m-d H:i:s'));
    }

    public function testRerunChangesNothing(): void
    {
        $this->import([['1123', '2026-12-08T09:40:00'], ['1123', '2026-12-08T16:10:00']]);
        $this->close('2026-12-08');

        $this->assertSame(['days' => 1, 'closed' => 0, 'leftOpen' => 0], $this->close('2026-12-08'));
        $this->assertSame('2026-12-08 16:10:00', $this->out($this->getOnlyRecord(1, '2026-12-08')));
    }

    public function testAMissedRunIsCaughtUpWithinSevenDays(): void
    {
        // Review focus 5: the job missed two nights, the next run closes all three days
        $this->import([
            ['1123', '2026-12-08T09:40:00'], ['1123', '2026-12-08T15:00:00'],
            ['1123', '2026-12-09T09:30:00'], ['1123', '2026-12-09T16:00:00'],
            ['1123', '2026-12-10T09:20:00'], ['1123', '2026-12-10T17:00:00'],
            ['1123', '2026-12-01T09:20:00'], ['1123', '2026-12-01T17:00:00'],
        ]);

        $result = $this->close('2026-12-10');

        $this->assertSame(['days' => 3, 'closed' => 3, 'leftOpen' => 0], $result);
        $this->assertSame('2026-12-08 15:00:00', $this->out($this->getOnlyRecord(1, '2026-12-08')));
        $this->assertSame('2026-12-09 16:00:00', $this->out($this->getOnlyRecord(1, '2026-12-09')));
        $this->assertSame('2026-12-10 17:00:00', $this->out($this->getOnlyRecord(1, '2026-12-10')));
        // Older than 7 days before today: not looked at
        $this->assertNull($this->out($this->getOnlyRecord(1, '2026-12-01')));
    }

    public function testRecordsOfFutureWorkDatesAreNotLookedAt(): void
    {
        $this->import([['1123', '2026-12-11T09:40:00'], ['1123', '2026-12-11T16:10:00']]);

        $this->assertSame(['days' => 0, 'closed' => 0, 'leftOpen' => 0], $this->close('2026-12-10'));
    }

    public function testAnHrEditedRecordIsLeftAlone(): void
    {
        $this->import([['1123', '2026-12-08T09:40:00'], ['1123', '2026-12-08T16:10:00']]);
        $id = $this->getOnlyRecord(1, '2026-12-08')->getId();
        $this->getEntityManager()->getConnection()->update('ohrm_attendance_record_source', ['punch_in_edited_at' => '2026-12-09 10:00:00'], ['attendance_record_id' => $id]);

        $result = $this->close('2026-12-08');

        $this->assertSame(['days' => 1, 'closed' => 0, 'leftOpen' => 1], $result);
        $this->assertNull($this->out($this->getOnlyRecord(1, '2026-12-08')));
    }

    public function testARecordAlreadyPunchedOutIsUntouched(): void
    {
        // Device record with an evening exit; web record 1 punched out by the web at 18:00 (employee 2)
        $this->import([['1123', '2026-12-08T09:40:00'], ['1123', '2026-12-08T19:00:00'], ['1053', '2026-12-07T09:35:00'], ['1053', '2026-12-07T21:40:00']]);
        $before = $this->getOnlyRecord(2, '2026-12-07');

        $result = $this->close('2026-12-08');

        $this->assertSame(['days' => 2, 'closed' => 0, 'leftOpen' => 0], $result);
        $this->assertSame('2026-12-08 19:00:00', $this->out($this->getOnlyRecord(1, '2026-12-08')));
        $this->assertSame('2026-12-07 18:00:00', $this->out($before));
        $this->assertSame('2026-12-07 18:00:00', $this->out($this->getOnlyRecord(2, '2026-12-07')));
    }

    public function testNoPresenceLeavesTheRecordOpen(): void
    {
        // Web record 5 (employee 7, 12-08) is open and no device punch was ever seen
        $result = $this->close('2026-12-08');

        $this->assertSame(['days' => 0, 'closed' => 0, 'leftOpen' => 0], $result);
        $this->assertNull($this->out($this->getOnlyRecord(7, '2026-12-08')));
    }

    public function testASinglePunchLeavesTheRecordOpen(): void
    {
        $this->import([['1123', '2026-12-08T09:40:00']]);

        $result = $this->close('2026-12-08');

        $this->assertSame(['days' => 1, 'closed' => 0, 'leftOpen' => 1], $result);
        $this->assertNull($this->out($this->getOnlyRecord(1, '2026-12-08')));
    }

    public function testRepeatedTapWithinFiveMinutesLeavesTheRecordOpen(): void
    {
        $this->import([['1123', '2026-12-08T09:40:00'], ['1123', '2026-12-08T09:44:00']]);

        $this->assertSame(['days' => 1, 'closed' => 0, 'leftOpen' => 1], $this->close('2026-12-08'));
    }

    public function testAnOpenTeamsRecordWithDevicePresenceIsClosed(): void
    {
        // Web/Teams record 5 punched in 09:00; the device saw the employee at lunch only
        $this->import([['1300', '2026-12-08T13:05:00'], ['1300', '2026-12-08T14:02:00']]);
        $this->assertNull($this->out($this->getOnlyRecord(7, '2026-12-08')));

        $result = $this->close('2026-12-08');

        $this->assertSame(['days' => 1, 'closed' => 1, 'leftOpen' => 0], $result);
        $record = $this->getOnlyRecord(7, '2026-12-08');
        $this->assertSame('2026-12-08 14:02:00', $this->out($record));
        $this->assertSame('2026-12-08 09:00:00', $record->getPunchInUserTime()->format('Y-m-d H:i:s'));
        $this->assertSame('essl', $record->getOutSource());
        $this->assertSame(['punchIn' => 'unknown', 'punchOut' => 'essl'], (new AttendanceRecordSourceDao())->getSourceKeys([$record->getId()])[$record->getId()]);
    }

    public function testOnlyTheRecordTheLastPunchBelongsToIsClosed(): void
    {
        // Employee 8, 12-09: device record 6 (09:20 to 13:00, closed) and an open bot record 7 from 14:00
        $this->import([['1400', '2026-12-09T14:30:00']]);

        $result = $this->close('2026-12-09');

        $this->assertSame(['days' => 1, 'closed' => 1, 'leftOpen' => 0], $result);
        $records = $this->getRecords(8, '2026-12-09');
        $this->assertCount(2, $records);
        $this->assertSame('2026-12-09 13:00:00', $this->out($records[0]));
        $this->assertSame('2026-12-09 14:30:00', $this->out($records[1]));
    }
}
