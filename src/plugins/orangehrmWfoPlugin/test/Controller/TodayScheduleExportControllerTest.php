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

namespace OrangeHRM\Tests\Wfo\Controller;

use OrangeHRM\Entity\WfoModuleLog;
use OrangeHRM\Framework\Http\Request;
use OrangeHRM\Framework\Http\Response;
use OrangeHRM\Framework\Services;
use OrangeHRM\Tests\Util\TestDataService;
use OrangeHRM\Tests\Wfo\Service\AbstractWfoEmployeeSetupTestCase;
use OrangeHRM\Wfo\Controller\File\TodayScheduleExportController;
use OrangeHRM\Wfo\Service\WfoClock;
use PhpOffice\PhpSpreadsheet\IOFactory;

/**
 * Fork patch (WFO)
 *
 * GET /wfo/export/today-schedule.xlsx. Today is Mon 2026-12-21: employee 1 (Pune) is scheduled with leave pending,
 * 4 (Mumbai) makes up 17 Dec, 7 (Pune) is at Acme. User 1 is WFO HR, user 7 a plain employee.
 *
 * @group Wfo
 * @group Controller
 */
class TodayScheduleExportControllerTest extends AbstractWfoEmployeeSetupTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->sql("INSERT IGNORE INTO hs_hr_country (cou_code, name, cou_name, iso3, numcode) VALUES ('IN', 'INDIA', 'India', 'IND', 356)");
        $this->sql("INSERT IGNORE INTO ohrm_location (id, name, country_code) VALUES (1, 'Pune', 'IN'), (2, 'Mumbai', 'IN')");
        $this->sql('DELETE FROM hs_hr_emp_locations');
        $this->sql('INSERT INTO hs_hr_emp_locations (emp_number, location_id) VALUES (1, 1), (4, 2), (7, 1)');
        TestDataService::truncateSpecificTables([WfoModuleLog::class]);
        $this->sql("INSERT INTO ohrm_wfo_module_log (status, changed_at) VALUES ('1', '2026-12-01 00:00:00')");
        // 1 and 7: Mon + Tue; 4: Tue-Thu
        $this->sql("INSERT INTO ohrm_wfo_schedule (emp_number, effective_from, weekdays, created_at) VALUES
            (1, '2026-12-14', 3, '2026-12-01 00:00:00'), (4, '2026-12-14', 14, '2026-12-01 00:00:00'),
            (7, '2026-12-14', 3, '2026-12-01 00:00:00')");
        $this->sql("INSERT INTO ohrm_wfo_exception (emp_number, date, category, reason, makeup_date, status, raised_by_hr, decided_at, created_at)
            VALUES (4, '2026-12-17', 'PERSONAL', 'Errand', '2026-12-21', 'APPROVED_MAKEUP', 0, '2026-12-16 10:00:00', '2026-12-16 00:00:00')");
        $this->sql("INSERT INTO ohrm_leave_type (id, name, deleted) VALUES (9901, 'Casual', 0)");
        $this->sql("INSERT INTO ohrm_leave_request (id, leave_type_id, date_applied, emp_number) VALUES (9901, 9901, '2026-12-18', 1)");
        $this->sql("INSERT INTO ohrm_leave (id, date, length_hours, length_days, status, duration_type, leave_request_id, leave_type_id, emp_number)
            VALUES (9901, '2026-12-21', 8, 1, 1, 0, 9901, 9901, 1)");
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

    public function testNonHrNonPlannerForbidden(): void
    {
        $this->actAs(7, 7);
        $this->clockAt('2026-12-21');

        $response = $this->get([]);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame('', (string)$response->getContent());
    }

    public function testHrGetsTheWorkbook(): void
    {
        $this->clockAt('2026-12-21');

        $response = $this->get([]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(TodayScheduleExportController::CONTENT_TYPE, $response->headers->get('Content-Type'));
        $this->assertStringContainsString(
            'wfo-today-schedule-2026-12-21.xlsx',
            $response->headers->get('Content-Disposition')
        );
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame([
            ['Employee Id', 'Name', 'Job title', 'Location(s)', 'Sub-unit', 'Why today', 'Office days this week'],
            // an empty text cell reads back as null
            ['E001', 'Hema Ops', null, 'Pune', 'HR', 'Schedule · leave pending', 'Mon,Tue'],
            ['E004', 'Dev Manager', 'Delivery Manager', 'Mumbai', 'Engineering', 'Make-up day', 'Tue,Wed,Thu'],
            ['E007', 'Plain Engineer', 'Engineer', 'Pune', 'Platform', 'Client posting · Acme', 'Client site'],
        ], $this->cells($response));
    }

    public function testFilters(): void
    {
        $this->clockAt('2026-12-21');

        $this->assertSame(['E004'], array_column(array_slice($this->cells($this->get(['locationId' => '2'])), 1), 0));
        $this->assertSame(
            ['E007'],
            array_column(array_slice($this->cells($this->get(['subunitId' => '3', 'jobTitleId' => '2', 'empNumber' => '7'])), 1), 0)
        );
    }

    private function get(array $query): Response
    {
        return (new TodayScheduleExportController())->handle(new Request($query));
    }

    /**
     * @return string[][]
     */
    private function cells(Response $response): array
    {
        $path = tempnam(sys_get_temp_dir(), 'wfo-test-');
        file_put_contents($path, (string)$response->getContent());
        $cells = IOFactory::load($path)->getActiveSheet()->toArray(null, true, false, false);
        unlink($path);
        return $cells;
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
}
