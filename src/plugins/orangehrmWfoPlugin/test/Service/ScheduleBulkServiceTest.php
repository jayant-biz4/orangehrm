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
use OrangeHRM\Entity\Location;
use OrangeHRM\Entity\Subunit;
use OrangeHRM\Entity\WfoSchedule;
use OrangeHRM\Entity\WfoScheduleUpload;
use OrangeHRM\Framework\Services;
use OrangeHRM\Wfo\Service\AssignmentService;
use OrangeHRM\Wfo\Service\EvaluationService;
use OrangeHRM\Wfo\Service\ScheduleBulkService;
use OrangeHRM\Wfo\Service\ScheduleService;
use OrangeHRM\Wfo\Service\WfoClock;

/**
 * Today is 2026-12-12. Pune (1): employees 7 and 4; Mumbai (2): employee 2. Employee 7 and 4 are FIXED (2 and 3 days),
 * 2 is flexible, 3 and 5 have no assignment (5 gets an Exempt one in some tests), 6 has left, 1 is the HR user.
 *
 * @group Wfo
 * @group Service
 */
class ScheduleBulkServiceTest extends AbstractWfoEmployeeSetupTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $connection = $this->getEntityManager()->getConnection();
        $connection->executeStatement(
            "INSERT IGNORE INTO hs_hr_country (cou_code, name, cou_name, iso3, numcode) VALUES ('IN', 'INDIA', 'India', 'IND', 356)"
        );
        $connection->executeStatement(
            "INSERT IGNORE INTO ohrm_location (id, name, country_code) VALUES (1, 'Pune', 'IN'), (2, 'Mumbai', 'IN')"
        );
        $connection->executeStatement('DELETE FROM hs_hr_emp_locations');
        $connection->executeStatement(
            'INSERT INTO hs_hr_emp_locations (emp_number, location_id) VALUES (7, 1), (4, 1), (2, 2), (7, 2)'
        );
    }

    protected function tearDown(): void
    {
        $connection = $this->getEntityManager()->getConnection();
        $connection->executeStatement('DELETE FROM hs_hr_emp_locations');
        $connection->executeStatement('UPDATE ohrm_wfo_schedule SET upload_id = NULL');
        $connection->executeStatement('DELETE FROM ohrm_wfo_schedule_upload');
        parent::tearDown();
    }

    /**
     * @return array[] rows by empNumber
     */
    private function employees(array $filters = []): array
    {
        $rows = [];
        foreach ((new ScheduleBulkService())->getEmployees($filters) as $row) {
            $rows[$row['empNumber']] = $row;
        }
        return $rows;
    }

    public function testEmployeesFilteredByLocationSubunitTreeAndJobTitle(): void
    {
        // Mumbai holds 2 and 7 (two locations)
        $this->assertEqualsCanonicalizing([2, 7], array_keys($this->employees(['locationId' => 2])));
        // Engineering (3) includes Platform (4): 3, 4, 5 and 7, sorted by Employee Id
        $rows = (new ScheduleBulkService())->getEmployees(['subunitId' => 3]);
        $this->assertSame([3, 4, 5, 7], array_column($rows, 'empNumber'));
        $this->assertSame(['E005', 'Ada Admin', 'Engineering'], [
            $rows[2]['employeeId'], $rows[2]['name'], $rows[2]['subunit'],
        ]);
        $this->assertSame([7], array_keys($this->employees(['subunitId' => 3, 'jobTitleId' => 2])));
        $this->assertEqualsCanonicalizing([4, 7], array_keys($this->employees(['subunitId' => 3, 'locationId' => 1])));
        $this->assertSame([4], array_keys($this->employees(['empNumber' => 4])));
        $this->assertSame([], $this->employees(['empNumber' => 6]));
        // the current employees only: 6 has left
        $this->assertNotContains(6, array_keys($this->employees()));
        $this->assertSame('Engineer', $this->employees()[7]['jobTitle']);
        $this->assertSame(['Mumbai', 'Pune'], $this->employees()[7]['locations']);
    }

    public function testEmployeesSortedByEmployeeIdNaturally(): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            "UPDATE hs_hr_employee SET employee_id = 'E10' WHERE emp_number = 3"
        );
        $rows = (new ScheduleBulkService())->getEmployees(['subunitId' => 3]);
        $this->assertSame(['E004', 'E005', 'E007', 'E10'], array_column($rows, 'employeeId'));
    }

    private function makeUpload(): WfoScheduleUpload
    {
        $em = $this->getEntityManager();
        $upload = new WfoScheduleUpload();
        $upload->setLocation($em->getReference(Location::class, 1));
        $upload->setSubunit($em->getReference(Subunit::class, 1));
        $upload->setEffectiveFrom(new DateTime('2026-12-07'));
        $upload->setFileName('f.xlsx');
        $upload->setStoredName('aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa');
        $upload->setRowCount(0);
        $upload->setSavedCount(0);
        $upload->setFailedCount(0);
        $upload->setRows([]);
        $upload->setCreatedAt(new DateTime('2026-12-05 10:00:00'));
        $em->persist($upload);
        $em->flush();
        return $upload;
    }

    public function testEmployeeRowCarriesPolicyWeekdaysAndSource(): void
    {
        $service = new ScheduleService();
        $upload = $this->makeUpload();
        $service->save(7, ['Tue', 'Thu'], new DateTime('2026-12-07'), null, $upload);
        $service->save(4, ['Mon', 'Wed', 'Thu'], new DateTime('2026-12-07'), 'Team move');
        // a legacy row: no upload, no author
        $this->getEntityManager()->getConnection()->executeStatement(
            "INSERT INTO ohrm_wfo_schedule (emp_number, effective_from, weekdays, created_at) VALUES (2, '2026-12-07', 3, '2026-12-01 00:00:00')"
        );
        // exempt
        $this->getEntityManager()->getConnection()->executeStatement(
            "INSERT INTO ohrm_wfo_assignment (emp_number, policy_id, effective_from, created_at) VALUES (5, NULL, '2026-12-07', '2026-12-01 00:00:00')"
        );
        // starts after today: not in force
        $service->save(7, ['Mon', 'Wed'], new DateTime('2026-12-14'));

        $rows = $this->employees();

        $this->assertSame(
            ['name' => 'Standard', 'type' => 'FIXED', 'requiredDays' => 2],
            $rows[7]['policy']
        );
        $this->assertSame(['Tue', 'Thu'], $rows[7]['weekdays']);
        $this->assertSame('2026-12-07', $rows[7]['effectiveFrom']);
        $this->assertSame(
            ['type' => 'UPLOAD', 'uploadId' => $upload->getId(), 'date' => '2026-12-07', 'by' => 'Hema Ops', 'remark' => null],
            $rows[7]['source']
        );

        $this->assertSame(['name' => 'Managers', 'type' => 'FIXED', 'requiredDays' => 3], $rows[4]['policy']);
        $this->assertSame(
            ['type' => 'EDIT', 'uploadId' => null, 'date' => '2026-12-07', 'by' => 'Hema Ops', 'remark' => 'Team move'],
            $rows[4]['source']
        );

        $this->assertSame(['name' => 'Monthly flex', 'type' => 'FLEX', 'requiredDays' => null], $rows[2]['policy']);
        $this->assertSame(['Mon', 'Tue'], $rows[2]['weekdays']);
        $this->assertSame(
            ['type' => 'EARLIER', 'uploadId' => null, 'date' => '2026-12-07', 'by' => null, 'remark' => null],
            $rows[2]['source']
        );

        $this->assertSame('EXEMPT', $rows[5]['policy']['type']);
        $this->assertNull($rows[5]['policy']['requiredDays']);
        $this->assertSame('NONE', $rows[3]['policy']['type']);
        $this->assertSame([], $rows[3]['weekdays']);
        $this->assertNull($rows[3]['effectiveFrom']);
        $this->assertSame(
            ['type' => 'NONE', 'uploadId' => null, 'date' => null, 'by' => null, 'remark' => null],
            $rows[3]['source']
        );
    }

    public function testNotSetOnly(): void
    {
        $service = new ScheduleService();
        $service->save(7, ['Tue', 'Thu'], new DateTime('2026-12-07'), 'x');
        // starts after today
        $service->save(4, ['Mon', 'Wed', 'Thu'], new DateTime('2026-12-14'), 'x');

        $rows = $this->employees(['notSetOnly' => true]);
        $this->assertArrayNotHasKey(7, $rows);
        $this->assertArrayHasKey(4, $rows);
        $this->assertArrayHasKey(3, $rows);
    }

    private function clockAt(string $date): void
    {
        $this->getContainer()->set(Services::WFO_CLOCK, new class ($date) extends WfoClock {
            public function __construct(private string $date)
            {
            }

            public function today(): \DateTimeImmutable
            {
                return new \DateTimeImmutable($this->date);
            }
        });
    }

    private function sql(string $sql): void
    {
        $this->getEntityManager()->getConnection()->executeStatement($sql);
    }

    private function schedule(int $empNumber, string $from, array $days): void
    {
        $mask = array_sum(array_map(fn (string $day) => 1 << array_search($day, WfoSchedule::WEEKDAY_NAMES, true), $days));
        $this->sql("INSERT INTO ohrm_wfo_schedule (emp_number, effective_from, weekdays, created_at) VALUES ($empNumber, '$from', $mask, '2026-12-01 00:00:00')");
    }

    public function testShownScheduleIsFirstUpcomingWhenNoneInForce(): void
    {
        $this->clockAt('2026-12-29');
        $this->schedule(7, '2027-01-04', ['Mon', 'Wed', 'Fri']);

        $row = $this->employees()[7];

        $this->assertSame([], $row['weekdays']);
        $this->assertSame(['Mon', 'Wed', 'Fri'], $row['shown']['schedule']['weekdays']);
        $this->assertSame('2027-01-04', $row['shown']['schedule']['from']);
        $this->assertSame('EARLIER', $row['shown']['schedule']['source']['type']);
        $this->assertNull($row['next']['schedule']);
    }

    /**
     * The WFO clock is midnight in India; Doctrine dates are midnight in PHP's own zone
     */
    public function testScheduleStartingTodayIsInForceWhateverThePhpTimezone(): void
    {
        $previous = date_default_timezone_get();
        date_default_timezone_set('UTC');
        try {
            $this->getContainer()->set(Services::WFO_CLOCK, new class () extends WfoClock {
                public function today(): \DateTimeImmutable
                {
                    return new \DateTimeImmutable('2027-01-04', new \DateTimeZone(WfoClock::TIMEZONE));
                }
            });
            $this->schedule(7, '2027-01-04', ['Mon', 'Wed', 'Fri']);

            $row = $this->employees()[7];
            $this->assertSame(['Mon', 'Wed', 'Fri'], $row['weekdays']);

            $inForce = (new ScheduleBulkService())->getSchedulesInForce([7], $this->getContainer()->get(Services::WFO_CLOCK)->today());
            $this->assertArrayHasKey(7, $inForce);
            $this->assertArrayNotHasKey(7, $this->employees(['show' => 'changesComing']));
        } finally {
            date_default_timezone_set($previous);
        }
    }

    public function testNextScheduleAfterShown(): void
    {
        $this->clockAt('2027-01-05');
        $this->schedule(7, '2027-01-04', ['Mon', 'Tue', 'Thu']);
        $this->schedule(7, '2027-01-11', ['Tue', 'Thu', 'Fri']);

        $row = $this->employees()[7];

        $this->assertSame('2027-01-04', $row['shown']['schedule']['from']);
        $this->assertSame(['weekdays' => ['Tue', 'Thu', 'Fri'], 'from' => '2027-01-11'], $row['next']['schedule']);
    }

    public function testShownPolicyUpcomingAndType(): void
    {
        $this->clockAt('2026-12-29');
        // employee 3 had none: a monthly flexible 8 day policy from 2027-01-01
        $this->sql("INSERT INTO ohrm_wfo_assignment (emp_number, policy_id, effective_from, created_at) VALUES (3, 4, '2027-01-01', '2026-12-01 00:00:00')");

        $this->assertSame(
            ['name' => 'Monthly flex', 'period' => 'M', 'scheduleType' => 'FLEX', 'requiredDays' => 8, 'from' => '2027-01-01'],
            $this->employees()[3]['shown']['policy']
        );
        $this->assertNull($this->employees()[3]['next']['policy']);
    }

    public function testNextPolicyFromNewVersion(): void
    {
        $this->clockAt('2026-12-29');
        $this->sql("INSERT INTO ohrm_wfo_assignment (emp_number, policy_id, effective_from, created_at) VALUES (3, 1, '2027-01-04', '2026-12-01 00:00:00')");
        $this->sql("INSERT INTO ohrm_wfo_policy_version (policy_id, effective_from, period, schedule_type, required_days, created_at) VALUES (1, '2027-02-01', 'M', 'FLEX', 8, '2026-12-01 00:00:00')");

        $row = $this->employees()[3];

        $this->assertSame('FIXED', $row['shown']['policy']['scheduleType']);
        $this->assertSame(2, $row['shown']['policy']['requiredDays']);
        $this->assertSame('FLEX', $row['next']['policy']['scheduleType']);
        $this->assertSame('2027-02-01', $row['next']['policy']['from']);
    }

    public function testNextPolicyFromLaterAssignment(): void
    {
        $this->clockAt('2026-12-29');
        $this->sql("INSERT INTO ohrm_wfo_assignment (emp_number, policy_id, effective_from, created_at) VALUES (7, 4, '2027-01-04', '2026-12-01 00:00:00')");

        $row = $this->employees()[7];

        $this->assertSame('Standard', $row['shown']['policy']['name']);
        $this->assertSame('2026-12-07', $row['shown']['policy']['from']);
        $this->assertSame(['Monthly flex', 'FLEX', '2027-01-04'], [
            $row['next']['policy']['name'], $row['next']['policy']['scheduleType'], $row['next']['policy']['from'],
        ]);
    }

    public function testExemptShownPolicy(): void
    {
        $this->sql("INSERT INTO ohrm_wfo_assignment (emp_number, policy_id, effective_from, created_at) VALUES (5, NULL, '2026-12-07', '2026-12-01 00:00:00')");

        $policy = $this->employees()[5]['shown']['policy'];

        $this->assertSame(
            ['name' => 'Exempt', 'period' => null, 'scheduleType' => 'EXEMPT', 'requiredDays' => null, 'from' => '2026-12-07'],
            $policy
        );
    }

    public function testShowNotSetAndChangesComing(): void
    {
        // 7: FIXED, nothing set; 4: FIXED, one in force; 1: FIXED, in force and a later one
        $this->schedule(4, '2026-12-07', ['Mon', 'Wed', 'Thu']);
        $this->schedule(1, '2026-12-07', ['Mon', 'Wed']);
        $this->schedule(1, '2026-12-21', ['Tue', 'Thu']);

        $notSet = array_keys($this->employees(['show' => 'notSet']));
        $coming = array_keys($this->employees(['show' => 'changesComing']));

        $this->assertContains(7, $notSet);
        $this->assertNotContains(4, $notSet);
        $this->assertNotContains(1, $notSet);
        $this->assertSame([1], $coming);
        $this->assertContains(4, array_keys($this->employees(['show' => 'all'])));
    }

    public function testShowTrackedAndExempt(): void
    {
        // 5 is exempt; 7 is FIXED; an employee with no assignment counts as tracked
        $this->sql("INSERT INTO ohrm_wfo_assignment (emp_number, policy_id, effective_from, created_at) VALUES (5, NULL, '2026-12-07', '2026-12-01 00:00:00')");

        $tracked = array_keys($this->employees(['show' => 'tracked']));
        $exempt = array_keys($this->employees(['show' => 'exempt']));
        $all = array_keys($this->employees(['show' => 'all']));

        $this->assertNotContains(5, $tracked);
        $this->assertContains(7, $tracked);
        $this->assertSame([5], $exempt);
        $this->assertEqualsCanonicalizing($all, array_merge($tracked, $exempt));
    }

    public function testShowNotSetCombinesWithNotSetOnly(): void
    {
        // 7 and 4 are FIXED with nothing set; 7 gets an upcoming schedule only: not in force, so notSetOnly keeps it
        $this->schedule(7, '2026-12-21', ['Mon', 'Wed']);

        $both = array_keys($this->employees(['show' => 'notSet', 'notSetOnly' => true]));

        $this->assertContains(4, $both);
        // shown schedule is set, so show=notSet drops it although notSetOnly alone would keep it
        $this->assertNotContains(7, $both);
        $this->assertContains(7, array_keys($this->employees(['notSetOnly' => true])));
    }

    public function testLegacyNotSetOnlyUnchanged(): void
    {
        $this->clockAt('2026-12-29');
        $this->schedule(7, '2027-01-04', ['Mon', 'Wed', 'Fri']);

        $this->assertArrayHasKey(7, $this->employees(['notSetOnly' => true]));
        // but the shown schedule is set, so it is not "not set" in the new sense
        $this->assertArrayNotHasKey(7, $this->employees(['show' => 'notSet']));
        $this->assertArrayHasKey(7, $this->employees(['show' => 'changesComing']));
    }

    public function testOverThousandRefused(): void
    {
        $connection = $this->getEntityManager()->getConnection();
        $values = [];
        for ($i = 1; $i <= 1000; $i++) {
            $values[] = '(' . (1000 + $i) . ", 'X$i', 'Many', 'Person$i', 0)";
        }
        $connection->executeStatement(
            'INSERT INTO hs_hr_employee (emp_number, employee_id, emp_firstname, emp_lastname, emp_middle_name) VALUES '
            . implode(',', $values)
        );
        try {
            $this->assertInvalid(fn () => (new ScheduleBulkService())->getEmployees([]), 'filters');
            // narrowing brings it under the cap
            $this->assertCount(1, (new ScheduleBulkService())->getEmployees(['empNumber' => 7]));
        } finally {
            $connection->executeStatement('DELETE FROM hs_hr_employee WHERE emp_number > 1000');
        }
    }

    private function saveMany(array $empNumbers, array $weekdays = ['Tue', 'Thu'], string $from = '2026-12-14', string $remark = 'Reorg', bool $dryRun = false): array
    {
        return (new ScheduleBulkService())->saveMany($empNumbers, $weekdays, new DateTime($from), $remark, $dryRun);
    }

    private function recordEvaluations(): object
    {
        $recorder = new class () extends EvaluationService {
            public array $calls = [];

            public function evaluate(array $empNumbers): int
            {
                sort($empNumbers);
                $this->calls[] = [$empNumbers, $this->getEntityManager()->getConnection()->isTransactionActive()];
                return count($empNumbers);
            }
        };
        $this->getContainer()->set(Services::WFO_EVALUATION_SERVICE, $recorder);
        return $recorder;
    }

    public function testSaveManySavesValidAndSkipsWithReasons(): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            "INSERT INTO ohrm_wfo_assignment (emp_number, policy_id, effective_from, created_at) VALUES (5, NULL, '2026-12-07', '2026-12-01 00:00:00')"
        );
        // employee 7 is posted to a client on 2026-12-14..31: a FIXED employee all the same, so saved
        $result = $this->saveMany([7, 4, 2, 1, 3, 5, 6, 7]);

        $this->assertSame([['empNumber' => 7, 'name' => 'Plain Engineer']], $result['saved']);
        $reasons = [];
        foreach ($result['skipped'] as $skip) {
            $reasons[$skip['empNumber']] = $skip['reason'];
        }
        $notFixed = 'The employee is not on a fixed-weekdays policy on this date';
        $this->assertSame([
            4 => 'Choose exactly 3 weekdays',
            2 => "$notFixed (Flexible)",
            1 => AssignmentService::SELF_CHANGE_MESSAGE,
            3 => "$notFixed (No policy)",
            5 => "$notFixed (Exempt)",
            6 => 'Not a current employee',
        ], $reasons);
        $this->assertSame('Hema Ops', $result['skipped'][array_search(1, array_column($result['skipped'], 'empNumber'))]['name']);

        $schedules = $this->getEntityManager()->getRepository(WfoSchedule::class)->findAll();
        $this->assertCount(1, $schedules);
        $this->assertSame('Reorg', $schedules[0]->getRemark());
        $this->assertSame(['Tue', 'Thu'], $schedules[0]->getWeekdayNames());
    }

    public function testDryRunSavesNothing(): void
    {
        $recorder = $this->recordEvaluations();
        $result = $this->saveMany([7, 4], ['Tue', 'Thu'], '2026-12-14', 'Reorg', true);
        $this->assertSame([7], array_column($result['saved'], 'empNumber'));
        $this->assertSame([4], array_column($result['skipped'], 'empNumber'));
        $this->assertSame(0, (int)$this->getEntityManager()->getConnection()->fetchOne('SELECT COUNT(*) FROM ohrm_wfo_schedule'));
        $this->assertSame(0, (int)$this->getEntityManager()->getConnection()->fetchOne('SELECT COUNT(*) FROM ohrm_wfo_history'));
        $this->assertSame([], $recorder->calls);
    }

    public function testEvaluateCalledOnceForSaved(): void
    {
        $recorder = $this->recordEvaluations();
        $this->getEntityManager()->getConnection()->executeStatement(
            "INSERT INTO ohrm_wfo_assignment (emp_number, policy_id, effective_from, created_at) VALUES (3, 1, '2026-12-07', '2026-12-01 00:00:00')"
        );
        $result = $this->saveMany([7, 3, 4, 2]);
        $this->assertSame([7, 3], array_column($result['saved'], 'empNumber'));
        $this->assertSame([[[3, 7], false]], $recorder->calls);
    }

    public function testNothingSavedEvaluatesNothing(): void
    {
        $recorder = $this->recordEvaluations();
        $this->saveMany([2, 1]);
        $this->assertSame([], $recorder->calls);
    }

    public function testRemarkRequiredAndNonMondayRefused(): void
    {
        $this->assertInvalid(fn () => $this->saveMany([7], ['Tue', 'Thu'], '2026-12-14', '   '), 'remark');
        $this->assertInvalid(fn () => $this->saveMany([7], ['Tue', 'Thu'], '2026-12-15'), 'effectiveFrom');
        $this->assertInvalid(fn () => $this->saveMany([7], ['Tue', 'Xyz']), 'weekdays');
        $this->assertInvalid(fn () => $this->saveMany([]), 'empNumbers');
        $this->assertInvalid(fn () => $this->saveMany(range(1, 1001)), 'empNumbers');
        $this->assertSame(0, (int)$this->getEntityManager()->getConnection()->fetchOne('SELECT COUNT(*) FROM ohrm_wfo_schedule'));
    }
}
