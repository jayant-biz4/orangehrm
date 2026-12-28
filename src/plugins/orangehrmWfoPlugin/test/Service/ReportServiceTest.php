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

namespace OrangeHRM\Tests\Wfo\Service;

use DateTime;
use Doctrine\DBAL\Connection;
use OrangeHRM\Core\Api\V2\Exception\InvalidParamException;
use OrangeHRM\Entity\WfoCorrection;
use OrangeHRM\Entity\WfoHistory;
use OrangeHRM\Tests\Util\KernelTestCase;
use OrangeHRM\Tests\Util\TestDataService;
use OrangeHRM\Wfo\Dto\WfoDailyReportSearchFilterParams;
use OrangeHRM\Wfo\Service\CorrectionService;
use OrangeHRM\Wfo\Service\ReportService;

/**
 * Fixture WfoEvaluation.yaml, day rows inserted by each test. Now is Tue 2027-01-12 13:30 in India: today is
 * 2027-01-12, asOf 2027-01-11. eSSL records (09:00): employee 1 on Thu 7, Mon 11 and Tue 12; 2 on Tue 5 and Thu 7.
 * Names by last, first: Absent Cid (3), Absent Dev (4), Absent Esha (5), Present Ben (2), Two Asha (1).
 * @group Wfo
 * @group Service
 */
class ReportServiceTest extends KernelTestCase
{
    public const NOW_UTC = '2027-01-12 08:00:00';
    public const TODAY = '2027-01-12';

    protected function setUp(): void
    {
        EvaluationServiceTest::populate($this->connection());
        TestDataService::truncateSpecificTables([WfoHistory::class]);
        EvaluationServiceTest::mockNow($this, self::NOW_UTC);
    }

    protected function tearDown(): void
    {
        EvaluationServiceTest::cleanUp($this->connection());
        TestDataService::truncateSpecificTables([WfoCorrection::class, WfoHistory::class]);
        parent::tearDown();
    }

    private function connection(): Connection
    {
        return $this->getEntityManager()->getConnection();
    }

    /**
     * A stored day row: scheduled, NOT_YET, Standard (version 10), not final, no snapshots unless given
     */
    public static function insertDay(Connection $connection, int $empNumber, string $date, array $changes = []): void
    {
        $connection->insert('ohrm_wfo_day_result', array_merge([
            'emp_number' => $empNumber,
            'date' => $date,
            'policy_version_id' => 10,
            'expected' => 'SCHEDULED',
            'makeup_named' => 0,
            'status' => 'NOT_YET',
            'reason' => null,
            'present_source' => null,
            'web_punch_only' => 0,
            'device_in' => null,
            'device_out' => null,
            'flag_no_approval' => 0,
            'is_final' => 0,
            'location_id' => null,
            'subunit_id' => null,
            'job_title_id' => null,
            'evaluated_at' => '2027-01-11 18:00:00',
        ], $changes));
    }

    public static function insertCorrection(Connection $connection, int $empNumber, string $date, bool $present): int
    {
        $connection->insert('ohrm_wfo_correction', [
            'emp_number' => $empNumber,
            'date' => $date,
            'present' => $present ? 1 : 0,
            'reason' => 'Device down',
            'created_at' => '2027-01-12 07:00:00',
        ]);
        return (int)$connection->lastInsertId();
    }

    private function day(int $empNumber, string $date, array $changes = []): void
    {
        self::insertDay($this->connection(), $empNumber, $date, $changes);
    }

    private function params(string $date, array $filters = []): WfoDailyReportSearchFilterParams
    {
        $params = new WfoDailyReportSearchFilterParams();
        $params->setDate($date);
        $params->setLimit(0);
        foreach ($filters as $name => $value) {
            $params->{'set' . ucfirst($name)}($value);
        }
        return $params;
    }

    private function rows(string $date, array $filters = []): array
    {
        return (new ReportService())->getDailyRows($this->params($date, $filters));
    }

    /**
     * @return array<int, string> empNumber => status, in report order
     */
    private function statuses(string $date, array $filters = []): array
    {
        return array_column($this->rows($date, $filters), 'status', 'empNumber');
    }

    public function testLiveDeviceRecordMakesTodayAttended(): void
    {
        $this->day(1, self::TODAY);
        $this->day(2, self::TODAY);

        $rows = array_column($this->rows(self::TODAY), null, 'empNumber');
        $this->assertSame('ATTENDED', $rows[1]['status']);
        $this->assertSame('09:00', $rows[1]['deviceIn']);
        $this->assertSame('NOT_YET', $rows[2]['status']);
        $this->assertNull($rows[2]['deviceIn']);
    }

    public function testCorrectionTodayWinsThroughTheOverlay(): void
    {
        $this->day(1, self::TODAY);
        $this->day(2, self::TODAY);
        $id = self::insertCorrection($this->connection(), 2, self::TODAY, true);
        self::insertCorrection($this->connection(), 1, self::TODAY, false);

        $rows = array_column($this->rows(self::TODAY), null, 'empNumber');
        $this->assertSame('ATTENDED_MANUAL', $rows[2]['status']);
        $this->assertSame(['id' => $id, 'present' => true, 'reason' => 'Device down'], $rows[2]['correction']);
        // "not in office" wins over employee 1's device record
        $this->assertSame('NOT_YET', $rows[1]['status']);
        $this->assertFalse($rows[1]['correction']['present']);
    }

    /**
     * Review Focus 4: today may be corrected and shows ATTENDED_MANUAL at once; tomorrow is refused
     */
    public function testCorrectionSavedForTodayShowsAtOnce(): void
    {
        CorrectionServiceTest::actAs($this, 6, self::NOW_UTC);
        (new CorrectionService())->save(2, new DateTime(self::TODAY), true, 'Device down');
        $this->assertSame('ATTENDED_MANUAL', $this->statuses(self::TODAY)[2]);

        $this->expectException(InvalidParamException::class);
        (new CorrectionService())->save(2, new DateTime('2027-01-13'), true, 'Device down');
    }

    public function testFinalRowIsNotOverlaid(): void
    {
        $date = '2027-01-07';
        // 1 and 2 have a device record on Thu 7; 1 also has a correction
        $this->day(1, $date, ['status' => 'MISSED_OPEN', 'is_final' => 1]);
        $this->day(2, $date, ['status' => 'MISSED_OPEN']);
        $this->day(3, $date, ['status' => 'MISSED_OPEN']);
        $this->day(4, $date, ['status' => 'EXCUSED', 'reason' => 'LEAVE']);
        self::insertCorrection($this->connection(), 1, $date, true);

        $rows = array_column($this->rows($date), null, 'empNumber');
        $this->assertSame('MISSED_OPEN', $rows[1]['status']);
        $this->assertTrue($rows[1]['final']);
        // not final: live presence; otherwise a past date keeps its stored status
        $this->assertSame('ATTENDED', $rows[2]['status']);
        $this->assertNull($rows[2]['statusReason']);
        $this->assertSame('MISSED_OPEN', $rows[3]['status']);
        $this->assertSame(['EXCUSED', 'LEAVE'], [$rows[4]['status'], $rows[4]['statusReason']]);
    }

    public function testPastNonFinalRowWithNotInOfficeCorrectionKeepsItsStatus(): void
    {
        // employee 2 has a device record on Thu 7; the correction says not in office
        $this->day(2, '2027-01-07', ['status' => 'MISSED_OPEN']);
        self::insertCorrection($this->connection(), 2, '2027-01-07', false);

        $row = $this->rows('2027-01-07')[0];
        $this->assertSame(['MISSED_OPEN', false], [$row['status'], $row['correction']['present']]);
    }

    /**
     * Review Focus 1
     */
    public function testDateWithoutRowsGivesAnEmptyReport(): void
    {
        $service = new ReportService();
        $params = $this->params('2026-06-01');
        $this->assertSame([], $service->getDailyRows($params));
        $this->assertSame(0, $service->getDailyCount($params));
        $this->assertSame(
            ['expected' => 0, 'attended' => 0, 'excused' => 0, 'missed' => 0],
            $service->getDailyTotals($params)
        );
    }

    public function testRowShape(): void
    {
        $this->day(1, '2027-01-05', [
            'status' => 'MISSED_OPEN',
            'is_final' => 1,
            'web_punch_only' => 1,
            'device_in' => '09:05:00',
            'device_out' => '18:10:00',
            'location_id' => 1,
            'subunit_id' => 2,
            'job_title_id' => 1,
        ]);
        $this->assertSame([[
            'empNumber' => 1,
            'employeeId' => 'E001',
            'name' => 'Asha Two',
            'date' => '2027-01-05',
            'location' => 'Pune',
            'subunit' => 'Engineering',
            'jobTitle' => 'Engineer',
            'policy' => 'Standard',
            'reason' => 'SCHEDULED',
            'status' => 'MISSED_OPEN',
            'statusReason' => null,
            'webPunchOnly' => true,
            'deviceIn' => '09:05',
            'deviceOut' => '18:10',
            'final' => true,
            'correction' => null,
        ]], $this->rows('2027-01-05'));
    }

    public function testWebOnlyRecordTodayFlagsTheRow(): void
    {
        $connection = $this->connection();
        $connection->insert('ohrm_attendance_record', [
            'employee_id' => 2,
            'punch_in_utc_time' => '2027-01-12 03:30:00',
            'punch_in_time_offset' => '5.5',
            'punch_in_user_time' => '2027-01-12 09:00:00',
            'state' => 'PUNCHED IN',
        ]);
        $connection->insert('ohrm_attendance_record_source', [
            'attendance_record_id' => (int)$connection->lastInsertId(),
            'punch_in_source_id' => (int)$connection->fetchOne(
                "SELECT id FROM ohrm_attendance_source WHERE source_key = 'web'"
            ),
            'punch_out_source_id' => null,
        ]);
        $this->day(2, self::TODAY);

        $row = $this->rows(self::TODAY)[0];
        $this->assertSame(['NOT_YET', true], [$row['status'], $row['webPunchOnly']]);
    }

    public function testSortedByLastAndFirstNameAndPaged(): void
    {
        foreach ([1, 2, 3, 4, 5] as $empNumber) {
            $this->day($empNumber, '2027-01-05', ['status' => 'ATTENDED', 'is_final' => 1]);
        }
        $this->assertSame([3, 4, 5, 2, 1], array_keys($this->statuses('2027-01-05')));

        $params = $this->params('2027-01-05', ['limit' => 2, 'offset' => 1]);
        $service = new ReportService();
        $this->assertSame([4, 5], array_column($service->getDailyRows($params), 'empNumber'));
        $this->assertSame(5, $service->getDailyCount($params));
    }

    /**
     * Review Focus 5: rows are filtered by their snapshot, not the employee's current sub-unit (1 is in
     * Engineering now); a sub-unit includes the ones below it
     */
    public function testSubunitFilterUsesTheSnapshotAndChildren(): void
    {
        $this->day(1, '2027-01-05', ['status' => 'ATTENDED', 'is_final' => 1, 'subunit_id' => null]);
        $this->day(2, '2027-01-05', ['status' => 'ATTENDED', 'is_final' => 1, 'subunit_id' => 2]);
        $this->day(3, '2027-01-05', ['status' => 'ATTENDED', 'is_final' => 1, 'subunit_id' => 1]);

        $this->assertSame([2], array_keys($this->statuses('2027-01-05', ['subunitId' => 2])));
        $this->assertSame([3, 2], array_keys($this->statuses('2027-01-05', ['subunitId' => 1])));
    }

    public function testFilters(): void
    {
        $connection = $this->connection();
        $connection->insert('ohrm_wfo_policy', ['id' => 2, 'name' => 'Flexi', 'is_active' => 1, 'created_at' => '2026-12-01 00:00:00']);
        $connection->insert('ohrm_wfo_policy_version', [
            'id' => 11, 'policy_id' => 2, 'effective_from' => '2027-01-04', 'period' => 'W',
            'schedule_type' => 'FIXED', 'required_days' => 1, 'created_at' => '2026-12-01 00:00:00',
        ]);
        $this->day(1, self::TODAY, ['location_id' => 1, 'job_title_id' => 1]);
        $this->day(2, self::TODAY, ['location_id' => 2, 'job_title_id' => 2, 'policy_version_id' => 11]);
        $this->day(3, self::TODAY, ['location_id' => 1, 'job_title_id' => 2]);
        $this->day(4, self::TODAY, ['expected' => 'NONE', 'status' => 'EXTRA', 'location_id' => 1]);

        $this->assertSame([3, 1], array_keys($this->statuses(self::TODAY, ['locationId' => 1])));
        $this->assertSame([3, 2], array_keys($this->statuses(self::TODAY, ['jobTitleId' => 2])));
        $this->assertSame([2], array_keys($this->statuses(self::TODAY, ['policyId' => 2])));
        $this->assertSame('Flexi', $this->rows(self::TODAY, ['policyId' => 2])[0]['policy']);
        // the status shown: employee 1's stored NOT_YET is ATTENDED live
        $this->assertSame([1 => 'ATTENDED'], $this->statuses(self::TODAY, ['status' => 'ATTENDED']));
        $this->assertSame([3 => 'NOT_YET', 2 => 'NOT_YET'], $this->statuses(self::TODAY, ['status' => 'NOT_YET']));

        $extra = $this->rows(self::TODAY, ['tab' => 'extra']);
        $this->assertSame([[4, 'EXTRA', 'NONE']], array_map(
            fn (array $row) => [$row['empNumber'], $row['status'], $row['reason']],
            $extra
        ));
    }

    /**
     * Ruling 3: the Expected tab under the filters; made up still counts as missed that day. The status filter
     * picks rows, not the totals.
     */
    public function testTotalsCountTheFilteredExpectedTab(): void
    {
        $date = '2027-01-05';
        $final = ['is_final' => 1, 'location_id' => 1];
        $this->day(1, $date, ['status' => 'ATTENDED'] + $final);
        $this->day(2, $date, ['status' => 'ATTENDED_MANUAL'] + $final);
        $this->day(3, $date, ['status' => 'EXCUSED_PENDING', 'reason' => 'LEAVE'] + $final);
        $this->day(4, $date, ['status' => 'VIOLATION'] + $final);
        $this->day(5, $date, ['status' => 'MADE_UP', 'location_id' => 2] + $final);
        $this->day(6, $date, ['expected' => 'NONE', 'status' => 'EXTRA'] + $final);

        $service = new ReportService();
        $this->assertSame(
            ['expected' => 5, 'attended' => 2, 'excused' => 1, 'missed' => 2],
            $service->getDailyTotals($this->params($date))
        );
        $this->assertSame(
            ['expected' => 4, 'attended' => 2, 'excused' => 1, 'missed' => 1],
            $service->getDailyTotals($this->params($date, ['locationId' => 1, 'status' => 'VIOLATION', 'tab' => 'extra']))
        );

        $this->day(1, '2027-01-07', ['status' => 'EXCUSED', 'reason' => 'HOLIDAY', 'is_final' => 1]);
        $this->day(2, '2027-01-07', ['status' => 'MISSED_OPEN', 'is_final' => 1]);
        $this->day(3, '2027-01-07', ['status' => 'NOT_EVALUATED', 'is_final' => 1]);
        $this->assertSame(
            ['expected' => 3, 'attended' => 0, 'excused' => 1, 'missed' => 1],
            $service->getDailyTotals($this->params('2027-01-07'))
        );
    }

    /**
     * The "Expected, not in" tab: expected rows without office presence (anything but attended), live overlay
     * included, so a punch today takes the employee off the list. The status filter still applies.
     */
    public function testNotInTabListsExpectedRowsWithoutAttendance(): void
    {
        $date = '2027-01-05';
        $final = ['is_final' => 1];
        $this->day(1, $date, ['status' => 'ATTENDED'] + $final);
        $this->day(2, $date, ['status' => 'ATTENDED_MANUAL'] + $final);
        $this->day(3, $date, ['status' => 'EXCUSED_PENDING', 'reason' => 'LEAVE'] + $final);
        $this->day(4, $date, ['status' => 'VIOLATION'] + $final);
        $this->day(5, $date, ['status' => 'MADE_UP'] + $final);
        $this->day(6, $date, ['expected' => 'NONE', 'status' => 'EXTRA'] + $final);

        $this->assertSame([3, 4, 5], array_keys($this->statuses($date, ['tab' => 'not_in'])));
        $this->assertSame([4], array_keys($this->statuses($date, ['tab' => 'not_in', 'status' => 'VIOLATION'])));
        $this->assertSame(3, (new ReportService())->getDailyCount($this->params($date, ['tab' => 'not_in'])));

        // today: employee 1's stored NOT_YET is ATTENDED live, so only 2 and 3 are not in
        $this->day(1, self::TODAY, []);
        $this->day(2, self::TODAY, []);
        $this->day(3, self::TODAY, []);
        $this->assertSame([3 => 'NOT_YET', 2 => 'NOT_YET'], $this->statuses(self::TODAY, ['tab' => 'not_in']));
    }

    public function testOverlayIsPublicForOtherReaders(): void
    {
        $this->day(1, self::TODAY);
        $rows = (new ReportService())->getWfoReportDao()->getDayRows(
            $this->params(self::TODAY)
        );
        $overlaid = (new ReportService())->overlay($rows, '2027-01-11');
        $this->assertSame('ATTENDED', $overlaid[0]['status']);
    }
}
