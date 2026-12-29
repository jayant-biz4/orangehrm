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

use OrangeHRM\Entity\WfoModuleLog;
use OrangeHRM\Entity\WfoSchedule;
use OrangeHRM\Framework\Services;
use OrangeHRM\Tests\Util\TestDataService;
use OrangeHRM\Wfo\Evaluation\WfoInputLoader;
use OrangeHRM\Wfo\Service\TodayScheduleService;
use OrangeHRM\Wfo\Service\WfoClock;

/**
 * Fork patch (WFO)
 *
 * Today is Mon 2026-12-21 (go-live 2026-12-16). Employee 1 (Standard, Mon + Tue) is scheduled today; 4 (Managers,
 * Tue-Thu) makes up 17 Dec today; 7 (Standard, Mon + Tue) is at Acme; 2 is flexible; 3's schedule starts later;
 * 6 has left. Pune (1): 1 and 7; Mumbai (2): 4.
 *
 * @group Wfo
 * @group Service
 */
class TodayScheduleServiceTest extends AbstractWfoEmployeeSetupTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->clockAt('2026-12-21');
        $this->sql("INSERT IGNORE INTO hs_hr_country (cou_code, name, cou_name, iso3, numcode) VALUES ('IN', 'INDIA', 'India', 'IND', 356)");
        $this->sql("INSERT IGNORE INTO ohrm_location (id, name, country_code) VALUES (1, 'Pune', 'IN'), (2, 'Mumbai', 'IN')");
        $this->sql('DELETE FROM hs_hr_emp_locations');
        $this->sql('INSERT INTO hs_hr_emp_locations (emp_number, location_id) VALUES (1, 1), (4, 2), (7, 1)');
        TestDataService::truncateSpecificTables([WfoModuleLog::class]);
        $this->sql("INSERT INTO ohrm_wfo_module_log (status, changed_at) VALUES ('1', '2026-12-01 00:00:00')");
        $this->sql("INSERT INTO ohrm_wfo_assignment (emp_number, policy_id, effective_from, created_at) VALUES
            (3, 1, '2026-12-14', '2026-12-01 00:00:00'), (6, 1, '2026-12-14', '2026-12-01 00:00:00')");
        $this->schedule(1, '2026-12-14', ['Mon', 'Tue']);
        $this->schedule(4, '2026-12-14', ['Tue', 'Wed', 'Thu']);
        $this->schedule(7, '2026-12-14', ['Mon', 'Tue']);
        $this->schedule(3, '2026-12-28', ['Mon', 'Tue']);
        $this->schedule(6, '2026-12-14', ['Mon', 'Tue']);
        $this->sql("INSERT INTO ohrm_wfo_exception (emp_number, date, category, reason, makeup_date, status, raised_by_hr, decided_at, created_at)
            VALUES (4, '2026-12-17', 'PERSONAL', 'Errand', '2026-12-21', 'APPROVED_MAKEUP', 0, '2026-12-16 10:00:00', '2026-12-16 00:00:00')");
    }

    protected function tearDown(): void
    {
        $this->sql('DELETE FROM hs_hr_emp_locations');
        $this->sql('DELETE FROM ohrm_wfo_exception');
        $this->sql('DELETE FROM ohrm_leave WHERE id = 9901');
        $this->sql('DELETE FROM ohrm_leave_request WHERE id = 9901');
        $this->sql('DELETE FROM ohrm_leave_type WHERE id = 9901');
        TestDataService::truncateSpecificTables([WfoModuleLog::class]);
        parent::tearDown();
    }

    public function testDueEmployeesSortedByIdWithCounts(): void
    {
        $today = (new TodayScheduleService())->getToday([]);

        $this->assertSame('2026-12-21', $today['date']);
        $this->assertSame(['E001', 'E004', 'E007'], array_column($today['rows'], 'employeeId'));
        $this->assertSame([
            'empNumber' => 1,
            'employeeId' => 'E001',
            'name' => 'Hema Ops',
            'jobTitle' => null,
            'subunit' => 'HR',
            'locations' => ['Pune'],
            'why' => 'SCHEDULE',
            'leavePending' => false,
            'clientName' => null,
            'weekdays' => ['Mon', 'Tue'],
        ], $today['rows'][0]);
        $this->assertSame(
            ['MAKEUP', false, null, ['Tue', 'Wed', 'Thu'], 'Delivery Manager', ['Mumbai']],
            $this->pick($today['rows'][1], ['why', 'leavePending', 'clientName', 'weekdays', 'jobTitle', 'locations'])
        );
        $this->assertSame(
            ['POSTING', 'Acme', ['Mon', 'Tue']],
            $this->pick($today['rows'][2], ['why', 'clientName', 'weekdays'])
        );
        $this->assertSame(['dueInOffice' => 2, 'makeup' => 1, 'atClient' => 1], $today['counts']);
    }

    public function testNaturalSortById(): void
    {
        $this->sql("UPDATE hs_hr_employee SET employee_id = 'E10' WHERE emp_number = 1");
        $this->sql("UPDATE hs_hr_employee SET employee_id = 'E9' WHERE emp_number = 4");

        $this->assertSame(
            ['E007', 'E9', 'E10'],
            array_column((new TodayScheduleService())->getToday([])['rows'], 'employeeId')
        );
    }

    public function testFiltersNarrow(): void
    {
        $service = new TodayScheduleService();
        $pune = $service->getToday(['locationId' => 1]);
        $this->assertSame([1, 7], array_column($pune['rows'], 'empNumber'));
        $this->assertSame(['dueInOffice' => 1, 'makeup' => 0, 'atClient' => 1], $pune['counts']);

        $this->assertSame([4], array_column($service->getToday(['jobTitleId' => 1])['rows'], 'empNumber'));
        $this->assertSame([7], array_column($service->getToday(['empNumber' => 7])['rows'], 'empNumber'));
        $this->assertSame([], $service->getToday(['empNumber' => 6])['rows']);
    }

    public function testPendingLeaveRow(): void
    {
        $this->sql("INSERT INTO ohrm_leave_type (id, name, deleted) VALUES (9901, 'Casual', 0)");
        $this->sql("INSERT INTO ohrm_leave_request (id, leave_type_id, date_applied, emp_number) VALUES (9901, 9901, '2026-12-18', 1)");
        $this->sql("INSERT INTO ohrm_leave (id, date, length_hours, length_days, status, duration_type, leave_request_id, leave_type_id, emp_number)
            VALUES (9901, '2026-12-21', 8, 1, 1, 0, 9901, 9901, 1)");

        $row = (new TodayScheduleService())->getToday([])['rows'][0];

        $this->assertSame([1, 'LEAVE_PENDING', true], $this->pick($row, ['empNumber', 'why', 'leavePending']));
    }

    public function testNotListed(): void
    {
        $listed = array_column((new TodayScheduleService())->getToday([])['rows'], 'empNumber');

        // 2 flexible, 3 only an upcoming schedule, 5 no assignment, 6 has left
        foreach ([2, 3, 5, 6] as $empNumber) {
            $this->assertNotContains($empNumber, $listed);
        }
    }

    public function testInputsLoadedForTodayOnly(): void
    {
        $loader = new class () extends WfoInputLoader {
            public array $calls = [];

            public function load(array $empNumbers, string $today, ?string $from = null, ?string $to = null): array
            {
                $this->calls[] = [$today, $from, $to];
                return parent::load($empNumbers, $today, $from, $to);
            }
        };
        $service = $this->getMockBuilder(TodayScheduleService::class)->onlyMethods(['getWfoInputLoader'])->getMock();
        $service->method('getWfoInputLoader')->willReturn($loader);

        $this->assertCount(3, $service->getToday([])['rows']);
        $this->assertSame([['2026-12-21', '2026-12-21', '2026-12-21']], $loader->calls);
    }

    private function pick(array $row, array $keys): array
    {
        return array_map(fn (string $key) => $row[$key], $keys);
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
}
