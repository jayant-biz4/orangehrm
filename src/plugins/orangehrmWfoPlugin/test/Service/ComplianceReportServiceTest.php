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

use Doctrine\DBAL\Connection;
use OrangeHRM\Entity\WfoCorrection;
use OrangeHRM\Entity\WfoException;
use OrangeHRM\Tests\Util\KernelTestCase;
use OrangeHRM\Tests\Util\TestDataService;
use OrangeHRM\Wfo\Dto\WfoComplianceReportSearchFilterParams;
use OrangeHRM\Wfo\Service\ComplianceReportService;

/**
 * Plan ruling 6: the compliance report from stored day rows (fixture WfoEvaluation.yaml, rows inserted here).
 * Names by last, first: Absent Cid (3), Absent Dev (4), Absent Esha (5), Present Ben (2), Two Asha (1).
 * @group Wfo
 * @group Service
 */
class ComplianceReportServiceTest extends KernelTestCase
{
    public const FROM = '2027-01-04';
    public const TO = '2027-01-17';

    protected function setUp(): void
    {
        EvaluationServiceTest::populate($this->connection());
        EvaluationServiceTest::mockNow($this, ReportServiceTest::NOW_UTC);
    }

    protected function tearDown(): void
    {
        EvaluationServiceTest::cleanUp($this->connection());
        TestDataService::truncateSpecificTables([WfoCorrection::class, WfoException::class]);
        parent::tearDown();
    }

    private function connection(): Connection
    {
        return $this->getEntityManager()->getConnection();
    }

    /**
     * A final stored row (ReportServiceTest::insertDay's defaults otherwise)
     */
    private function day(int $empNumber, string $date, string $status, array $changes = []): void
    {
        ReportServiceTest::insertDay(
            $this->connection(),
            $empNumber,
            $date,
            array_merge(['status' => $status, 'is_final' => 1], $changes)
        );
    }

    /**
     * Rows for every status: employee 1 attends and is excused; 2 misses; 3 is only excused
     */
    public static function insertStatuses(KernelTestCase $test): void
    {
        $connection = $test->getEntityManager()->getConnection();
        $day = fn (int $emp, string $date, string $status, array $changes = []) => ReportServiceTest::insertDay(
            $connection,
            $emp,
            $date,
            array_merge(['status' => $status, 'is_final' => 1], $changes)
        );
        $day(1, '2027-01-05', 'ATTENDED');
        $day(1, '2027-01-07', 'ATTENDED_MANUAL', ['present_source' => 'MANUAL']);
        $day(1, '2027-01-12', 'EXCUSED', ['reason' => 'HOLIDAY']);
        $day(1, '2027-01-14', 'EXCUSED_PENDING', ['reason' => 'LEAVE']);
        // outside the range
        $day(1, '2027-01-19', 'ATTENDED');
        $day(1, '2027-01-02', 'VIOLATION', ['flag_no_approval' => 1]);

        $day(2, '2027-01-05', 'MADE_UP', ['flag_no_approval' => 1, 'makeup_day' => '2027-01-11']);
        $day(2, '2027-01-07', 'VIOLATION', ['flag_no_approval' => 1]);
        $day(2, '2027-01-12', 'MISSED_OPEN', ['window_end' => '2027-01-24']);
        $day(2, '2027-01-13', 'NOT_EVALUATED', ['reason' => 'NO_PRESENCE_SOURCE', 'is_final' => 0]);
        $day(2, '2027-01-14', 'NOT_YET', ['is_final' => 0]);
        $day(2, '2027-01-11', 'EXTRA', ['expected' => 'NONE', 'makeup_for' => '2027-01-05']);

        $day(3, '2027-01-05', 'EXCUSED', ['reason' => 'LEAVE']);
    }

    private function params(array $filters = []): WfoComplianceReportSearchFilterParams
    {
        $params = new WfoComplianceReportSearchFilterParams();
        $params->setFromDate(self::FROM);
        $params->setToDate(self::TO);
        $params->setLimit(0);
        foreach ($filters as $name => $value) {
            $params->{'set' . ucfirst($name)}($value);
        }
        return $params;
    }

    private function rows(array $filters = []): array
    {
        return (new ComplianceReportService())->getReportRows($this->params($filters));
    }

    public function testCountingRules(): void
    {
        self::insertStatuses($this);

        $this->assertSame([
            [
                'empNumber' => 3,
                'employeeId' => 'E003',
                'name' => 'Cid Absent',
                'terminationId' => null,
                'policy' => 'Standard',
                'required' => 0,
                'attended' => 0,
                'excused' => 1,
                'madeUp' => 0,
                'open' => 0,
                'violations' => 0,
                'missedWithoutApproval' => 0,
                // "–" when required is 0
                'compliance' => null,
            ],
            [
                'empNumber' => 2,
                'employeeId' => 'E002',
                'name' => 'Ben Present',
                'terminationId' => null,
                'policy' => 'Standard',
                // MADE_UP, VIOLATION and MISSED_OPEN; NOT_EVALUATED, NOT_YET and EXTRA left out (ruling C)
                'required' => 3,
                'attended' => 0,
                'excused' => 0,
                'madeUp' => 1,
                'open' => 1,
                'violations' => 1,
                'missedWithoutApproval' => 2,
                'compliance' => 33.3,
            ],
            [
                'empNumber' => 1,
                'employeeId' => 'E001',
                'name' => 'Asha Two',
                'terminationId' => null,
                'policy' => 'Standard',
                'required' => 2,
                'attended' => 2,
                'excused' => 2,
                'madeUp' => 0,
                'open' => 0,
                'violations' => 0,
                'missedWithoutApproval' => 0,
                'compliance' => 100.0,
            ],
        ], $this->rows());
        $this->assertSame(3, (new ComplianceReportService())->getReportCount($this->params()));
    }

    /**
     * Ruling C: days nobody could judge don't count, so they never lower compliance
     */
    public function testOnlyUnjudgedDaysGiveNoRequiredDays(): void
    {
        $this->day(4, '2027-01-05', 'NOT_EVALUATED', ['reason' => 'NO_PRESENCE_SOURCE', 'is_final' => 0]);
        $this->day(4, '2027-01-07', 'NOT_EVALUATED', ['reason' => 'NO_PRESENCE_SOURCE', 'is_final' => 0]);
        $this->day(5, '2027-01-05', 'NOT_EVALUATED', ['reason' => 'NO_PRESENCE_SOURCE', 'is_final' => 0]);
        $this->day(5, '2027-01-07', 'ATTENDED');

        $rows = array_column($this->rows(), null, 'empNumber');
        $this->assertSame([4, 5], array_keys($rows));
        $this->assertSame(0, $rows[4]['required']);
        $this->assertNull($rows[4]['compliance']);
        $this->assertSame(1, $rows[5]['required']);
        $this->assertSame(100.0, $rows[5]['compliance']);
    }

    public function testComplianceIsRoundedToOneDecimal(): void
    {
        $this->day(1, '2027-01-05', 'ATTENDED');
        $this->day(1, '2027-01-07', 'VIOLATION');
        $this->day(1, '2027-01-12', 'VIOLATION');
        $this->assertSame(33.3, $this->rows()[0]['compliance']);
    }

    public function testPagingSortsByName(): void
    {
        self::insertStatuses($this);
        $params = $this->params();
        $params->setLimit(1);
        $params->setOffset(1);
        $service = new ComplianceReportService();
        $this->assertSame([2], array_column($service->getReportRows($params), 'empNumber'));
        $this->assertSame(3, $service->getReportCount($params));
    }

    /**
     * Location, sub-unit (with children) and job title are the day's snapshots; days elsewhere are not counted
     */
    public function testFiltersUseTheSnapshotOfEachDay(): void
    {
        $this->day(1, '2027-01-05', 'ATTENDED', ['location_id' => 1, 'subunit_id' => 2, 'job_title_id' => 1]);
        $this->day(1, '2027-01-07', 'VIOLATION', ['location_id' => 2, 'subunit_id' => 1, 'job_title_id' => 2]);
        $this->day(2, '2027-01-05', 'VIOLATION', ['location_id' => 2, 'subunit_id' => null, 'job_title_id' => 2]);

        $counts = fn (array $filters) => array_map(
            fn (array $row) => [$row['empNumber'], $row['required'], $row['attended'], $row['violations']],
            $this->rows($filters)
        );
        $this->assertSame([[1, 1, 1, 0]], $counts(['locationId' => 1]));
        $this->assertSame([[2, 1, 0, 1], [1, 1, 0, 1]], $counts(['locationId' => 2]));
        $this->assertSame([[1, 1, 1, 0]], $counts(['subunitId' => 2]));
        $this->assertSame([[1, 2, 1, 1]], $counts(['subunitId' => 1]));
        $this->assertSame([[2, 1, 0, 1], [1, 1, 0, 1]], $counts(['jobTitleId' => 2]));
        $this->assertSame([[2, 1, 0, 1]], $counts(['empNumber' => 2]));
    }

    public function testPolicyFilterUsesTheDaysPolicyVersion(): void
    {
        $connection = $this->connection();
        $connection->insert('ohrm_wfo_policy', ['id' => 2, 'name' => 'Managers', 'is_active' => 1, 'created_at' => '2026-12-01 00:00:00']);
        $connection->insert('ohrm_wfo_policy_version', [
            'id' => 20, 'policy_id' => 2, 'effective_from' => '2027-01-11', 'period' => 'W', 'schedule_type' => 'FIXED',
            'required_days' => 2, 'created_at' => '2026-12-01 00:00:00',
        ]);
        $this->day(1, '2027-01-05', 'ATTENDED');
        $this->day(1, '2027-01-12', 'VIOLATION', ['policy_version_id' => 20]);
        $this->day(2, '2027-01-05', 'ATTENDED');

        $this->assertSame([[2, 'Standard', 1], [1, 'Standard', 1]], array_map(
            fn (array $row) => [$row['empNumber'], $row['policy'], $row['required']],
            $this->rows(['policyId' => 1])
        ));
        $this->assertSame([[1, 'Managers', 1]], array_map(
            fn (array $row) => [$row['empNumber'], $row['policy'], $row['required']],
            $this->rows(['policyId' => 2])
        ));
        // both policies in the range
        $this->assertSame('Managers, Standard', $this->rows(['empNumber' => 1])[0]['policy']);
    }

    public function testOnlyWithViolations(): void
    {
        self::insertStatuses($this);
        $params = $this->params(['onlyWithViolations' => true]);
        $service = new ComplianceReportService();
        $this->assertSame([2], array_column($service->getReportRows($params), 'empNumber'));
        $this->assertSame(1, $service->getReportCount($params));
    }

    public function testPastEmployeesAreLeftOutUnlessIncluded(): void
    {
        self::insertStatuses($this);
        $connection = $this->connection();
        $connection->executeStatement(
            "INSERT INTO ohrm_emp_termination (emp_number, termination_date) VALUES (1, '2027-01-15')"
        );
        $terminationId = (int)$connection->lastInsertId();
        $connection->executeStatement(
            'UPDATE hs_hr_employee SET termination_id = ? WHERE emp_number = 1',
            [$terminationId]
        );

        $this->assertSame([3, 2], array_column($this->rows(), 'empNumber'));
        $rows = $this->rows(['includePastEmployees' => true]);
        $this->assertSame([3, 2, 1], array_column($rows, 'empNumber'));
        $this->assertSame($terminationId, $rows[2]['terminationId']);
    }

    public function testDrillDownRowsWithCorrectionsAndExceptions(): void
    {
        self::insertStatuses($this);
        $connection = $this->connection();
        $correctionId = ReportServiceTest::insertCorrection($connection, 2, '2027-01-07', false);
        $exception = fn (string $date, string $status, ?string $makeupDate, int $id) => $connection->insert(
            'ohrm_wfo_exception',
            [
                'id' => $id,
                'emp_number' => 2,
                'date' => $date,
                'category' => 'ILLNESS',
                'reason' => 'Fever',
                'makeup_date' => $makeupDate,
                'status' => $status,
                'raised_by_hr' => 0,
                'created_at' => '2027-01-10 00:00:00',
            ]
        );
        // the active one and a later rejected one on the same day: the active one is shown
        $exception('2027-01-12', 'APPROVED_MAKEUP', '2027-01-15', 900);
        $exception('2027-01-12', 'REJECTED', null, 901);
        $exception('2027-01-07', 'CANCELLED', null, 902);

        $params = $this->params(['empNumber' => 2]);
        $service = new ComplianceReportService();
        $rows = $service->getEmployeeDays($params);
        $this->assertSame(
            ['2027-01-05', '2027-01-07', '2027-01-11', '2027-01-12', '2027-01-13', '2027-01-14'],
            array_column($rows, 'date')
        );
        $this->assertSame(6, $service->countEmployeeDays($params));
        $byDate = array_column($rows, null, 'date');
        $this->assertSame([
            'empNumber' => 2,
            'employeeId' => 'E002',
            'name' => 'Ben Present',
            'date' => '2027-01-12',
            'location' => null,
            'subunit' => null,
            'jobTitle' => null,
            'policy' => 'Standard',
            'expected' => 'SCHEDULED',
            'status' => 'MISSED_OPEN',
            'statusReason' => null,
            'webPunchOnly' => false,
            'deviceIn' => null,
            'deviceOut' => null,
            'windowEnd' => '2027-01-24',
            'makeupDay' => null,
            'makeupFor' => null,
            'makeupNamed' => false,
            'flagNoApproval' => false,
            'final' => true,
            'correction' => null,
            'exception' => [
                'id' => 900,
                'status' => 'APPROVED_MAKEUP',
                'category' => 'ILLNESS',
                'makeupDate' => '2027-01-15',
            ],
        ], $byDate['2027-01-12']);
        $this->assertSame(
            ['id' => $correctionId, 'present' => false, 'reason' => 'Device down'],
            $byDate['2027-01-07']['correction']
        );
        $this->assertSame('CANCELLED', $byDate['2027-01-07']['exception']['status']);
        $this->assertSame('2027-01-05', $byDate['2027-01-11']['makeupFor']);
        $this->assertSame('2027-01-11', $byDate['2027-01-05']['makeupDay']);
        $this->assertNull($byDate['2027-01-05']['exception']);

        $params->setLimit(2);
        $params->setOffset(1);
        $this->assertSame(['2027-01-07', '2027-01-11'], array_column($service->getEmployeeDays($params), 'date'));
    }

    /**
     * The day-by-day export: every report employee's rows, under the same filters
     */
    public function testDetailRowsFollowTheReportFilters(): void
    {
        self::insertStatuses($this);
        $service = new ComplianceReportService();
        $rows = $service->getDetailRows($this->params(['onlyWithViolations' => true]));
        $this->assertSame([2], array_values(array_unique(array_column($rows, 'empNumber'))));
        $this->assertCount(6, $rows);
        $this->assertSame(
            [3, 2, 2, 2, 2, 2, 2, 1, 1, 1, 1],
            array_column($service->getDetailRows($this->params()), 'empNumber')
        );
    }
}
