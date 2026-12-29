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
use OrangeHRM\Wfo\Service\CurrentScheduleExport;
use OrangeHRM\Wfo\Service\ScheduleFileStore;
use OrangeHRM\Wfo\Service\ScheduleService;
use OrangeHRM\Wfo\Service\ScheduleUploadService;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use OrangeHRM\Framework\Services;

/**
 * Today is 2026-12-12 (Sat). Pune (1): employees 7 and 4; Mumbai (2): 2 and 7. Employee 6 has left.
 *
 * @group Wfo
 * @group Service
 */
class CurrentScheduleExportTest extends AbstractWfoEmployeeSetupTestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->getContainer()->set(Services::CACHE, new ArrayAdapter());
        $this->dir = sys_get_temp_dir() . '/wfo-export-test-' . bin2hex(random_bytes(4));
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
        foreach (glob($this->dir . '/{,.}*', GLOB_BRACE) ?: [] as $file) {
            is_file($file) && unlink($file);
        }
        is_dir($this->dir) && rmdir($this->dir);
        parent::tearDown();
    }

    private function sheet(): Worksheet
    {
        $path = tempnam(sys_get_temp_dir(), 'wfo-test-');
        file_put_contents($path, (new CurrentScheduleExport())->getContent());
        $sheet = IOFactory::load($path)->getActiveSheet();
        unlink($path);
        return $sheet;
    }

    /**
     * @return array<string, array<string, mixed>> rows by Employee Id, keyed by header
     */
    private function rows(Worksheet $sheet): array
    {
        $all = $sheet->toArray(null, true, false, false);
        $headers = array_shift($all);
        $byId = [];
        foreach ($all as $row) {
            $byId[$row[0]] = array_combine($headers, $row);
        }
        return $byId;
    }

    public function testExportColumnsAndSetBy(): void
    {
        $schedule = new ScheduleService();
        // 7: set by an upload (Pune · Engineering from 2026-12-07); 4: an edit; 2: nothing; 1: earlier setup (no author)
        $service = new ScheduleUploadService();
        $service->setFileStore(new ScheduleFileStore($this->dir));
        $uploadId = $service->upload('p.csv', "Employee Id,Weekdays\nE007,\"Tue,Thu\"\n", 1, 3, new DateTime('2026-12-07'))['uploadId'];
        $service->save($uploadId, true);
        $schedule->save(4, ['Mon', 'Tue', 'Wed'], new DateTime('2026-12-07'), 'Team move');
        $schedule->save(4, ['Tue', 'Wed', 'Thu'], new DateTime('2026-12-21'), 'Later');
        $this->getEntityManager()->getConnection()->executeStatement(
            "INSERT INTO ohrm_wfo_schedule (emp_number, effective_from, weekdays, created_at) VALUES (1, '2026-12-07', 3, '2026-12-01 00:00:00')"
        );

        $rows = $this->rows($this->sheet());

        $this->assertSame(
            ['Employee Id', 'Name', 'Location(s)', 'Sub-unit', 'Job title', 'Policy', 'Type', 'Office days', 'Effective from',
                'Set by', 'Upload', 'Remark', 'Next change', 'Next office days'],
            array_keys($rows['E007'])
        );
        // the left employee is not listed
        $this->assertArrayNotHasKey('E006', $rows);
        $seven = $rows['E007'];
        $this->assertSame('Plain Engineer', $seven['Name']);
        $this->assertSame('Mumbai, Pune', $seven['Location(s)']);
        $this->assertSame('Platform', $seven['Sub-unit']);
        $this->assertSame('Standard', $seven['Policy']);
        $this->assertSame('Weekly · Fixed', $seven['Type']);
        $this->assertSame('Tue,Thu', $seven['Office days']);
        $this->assertSame('2026-12-07', $seven['Effective from']);
        $this->assertSame('Upload', $seven['Set by']);
        $this->assertSame('Pune · Engineering from 2026-12-07', $seven['Upload']);
        $this->assertNull($seven['Next change']);

        $four = $rows['E004'];
        $this->assertSame('Edit by Hema Ops', $four['Set by']);
        $this->assertNull($four['Upload']);
        $this->assertSame('Team move', $four['Remark']);
        $this->assertSame('Mon,Tue,Wed', $four['Office days']);
        $this->assertSame('2026-12-21', $four['Next change']);
        $this->assertSame('Tue,Wed,Thu', $four['Next office days']);

        $this->assertSame('Earlier setup', $rows['E001']['Set by']);
        $two = $rows['E002'];
        $this->assertSame('Not set', $two['Set by']);
        $this->assertSame('Monthly · Flexible', $two['Type']);
        $this->assertSame('8 days a month, any days', $two['Office days']);
        // not fixed: the date is when the shown policy starts
        $this->assertSame('2026-12-01', $two['Effective from']);
    }

    public function testUpcomingOnlyScheduleIsShown(): void
    {
        // 3 has a fixed policy from today and a schedule that only starts on 2026-12-21
        $connection = $this->getEntityManager()->getConnection();
        $connection->executeStatement("INSERT INTO ohrm_wfo_assignment (emp_number, policy_id, effective_from, created_at) VALUES (3, 1, '2026-12-07', '2026-12-01 00:00:00')");
        $connection->executeStatement("INSERT INTO ohrm_wfo_schedule (emp_number, effective_from, weekdays, created_at) VALUES (3, '2026-12-21', 5, '2026-12-01 00:00:00')");

        $three = $this->rows($this->sheet())['E003'];

        $this->assertSame('Mon,Wed', $three['Office days']);
        $this->assertSame('2026-12-21', $three['Effective from']);
        $this->assertSame('Earlier setup', $three['Set by']);
        $this->assertNull($three['Next change']);
    }

    public function testRowsSortedByEmployeeIdNaturally(): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            "UPDATE hs_hr_employee SET employee_id = 'E10' WHERE emp_number = 3"
        );
        $ids = array_keys($this->rows($this->sheet()));
        $sorted = $ids;
        natsort($sorted);
        $this->assertSame(array_values($sorted), $ids);
        $this->assertSame('E10', end($ids));
    }

    public function testExportHasAutofilterAndFrozenHeader(): void
    {
        $sheet = $this->sheet();
        $this->assertSame('A1:N' . $sheet->getHighestRow(), $sheet->getAutoFilter()->getRange());
        $this->assertSame('A2', $sheet->getFreezePane());
        $this->assertTrue($sheet->getStyle('A1')->getFont()->getBold());
        $this->assertTrue($sheet->getStyle('N1')->getFont()->getBold());
    }

    public function testFileName(): void
    {
        $this->assertSame('wfo-current-schedule-2026-12-12.xlsx', (new CurrentScheduleExport())->getFileName());
    }
}
