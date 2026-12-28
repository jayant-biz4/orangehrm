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
use OrangeHRM\Core\Api\V2\Exception\RecordNotFoundException;
use OrangeHRM\Entity\WfoHistory;
use OrangeHRM\Entity\WfoSchedule;
use OrangeHRM\Entity\WfoScheduleUpload;
use OrangeHRM\Framework\Services;
use OrangeHRM\Wfo\Service\ScheduleFileStore;
use OrangeHRM\Wfo\Service\ScheduleService;
use OrangeHRM\Wfo\Service\ScheduleUploadService;
use PhpOffice\PhpSpreadsheet\IOFactory;
use RuntimeException;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/**
 * Logged in as Hema (WfoHr, E001). Today is 2026-12-12 (Sat); 2026-12-07, 14, 21 and 28 are Mondays.
 * Locations: Pune (1) holds 7 (Platform, under Engineering) and 4 (Engineering); Mumbai (2) holds 2 (HR Operations)
 * and 7. Employees 7 (2 days) and 4 (3 days) are FIXED. Sub-units: Organization 1 > HR 2 > HR Operations 5,
 * Engineering 3 > Platform 4.
 *
 * @group Wfo
 * @group Service
 */
class ScheduleUploadServiceTest extends AbstractWfoEmployeeSetupTestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->getContainer()->set(Services::CACHE, new ArrayAdapter());
        $this->dir = sys_get_temp_dir() . '/wfo-upload-service-test-' . bin2hex(random_bytes(4));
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

    private function service(?string $dir = null): ScheduleUploadService
    {
        $service = new ScheduleUploadService();
        $service->setFileStore(new ScheduleFileStore($dir ?? $this->dir));
        return $service;
    }

    /**
     * @param string[] ...$rows [employee id, weekdays]
     */
    private function csv(array ...$rows): string
    {
        $text = "Employee Id,Weekdays\n";
        foreach ($rows as [$id, $weekdays]) {
            $text .= $id . ',"' . $weekdays . "\"\n";
        }
        return $text;
    }

    private function check(string $csv, int $location, int $subunit, string $date): array
    {
        return $this->service()->upload('plan.csv', $csv, $location, $subunit, new DateTime($date));
    }

    /**
     * Checks then saves, keeping the rows that are fine
     * @return array{id: int, fileName: string, rows: array}
     */
    private function saveUpload(string $csv, int $location, int $subunit, string $date): array
    {
        $service = $this->service();
        $uploadId = $service->upload('plan.csv', $csv, $location, $subunit, new DateTime($date))['uploadId'];
        return $service->save($uploadId, true);
    }

    /**
     * @return array<int, string[]> errors by line
     */
    private function errorsByLine(array $result): array
    {
        return array_column($result['rows'], 'errors', 'line');
    }

    private function schedules(int $empNumber): array
    {
        $this->getEntityManager()->clear();
        return $this->getEntityManager()->getRepository(WfoSchedule::class)
            ->findBy(['employee' => $empNumber], ['effectiveFrom' => 'ASC']);
    }

    private function rowCount(string $entityClass): int
    {
        return $this->getEntityManager()->getRepository($entityClass)->count([]);
    }

    public function testCheckingSavesNothingAndExplainsEachRow(): void
    {
        $csv = $this->csv(['E007', 'Mon,Wed'], ['E004', 'Fri'], ['E999', 'Tue'], ['E007', 'Thu'], ['E001', 'Tue,Thu'], ['E003', ''], ['E005', 'Funday']);
        $this->getEntityManager()->getConnection()->executeStatement(
            'INSERT INTO hs_hr_emp_locations (emp_number, location_id) VALUES (1, 1), (3, 1), (5, 1)'
        );
        $result = $this->check($csv, 1, 1, '2026-12-14');

        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $result['uploadId']);
        $this->assertEquals([
            2 => ['Employee Id appears more than once in the file'],
            3 => ['Choose exactly 3 weekdays'],
            4 => ['No current employee has this Employee Id'],
            5 => ['Employee Id appears more than once in the file'],
            6 => ['You can not change your own WFO records'],
            7 => ['Office days are required (Day 1, Day 2 ... or Weekdays)'],
            8 => ['Office days: use day names such as Tuesday or Tue'],
        ], $this->errorsByLine($result));
        $this->assertSame('Plain Engineer', $result['rows'][0]['employeeName']);
        $this->assertFalse($result['rows'][0]['saved']);
        $this->assertSame(0, $this->rowCount(WfoSchedule::class));
        $this->assertSame(0, $this->rowCount(WfoScheduleUpload::class));
        $this->assertSame(0, $this->rowCount(WfoHistory::class));
        $this->assertDirectoryDoesNotExist($this->dir);
    }

    public function testRefusesAnUnknownScopeAndANonMonday(): void
    {
        $csv = $this->csv(['E007', 'Mon,Wed']);
        $this->assertInvalid(fn () => $this->check($csv, 99, 1, '2026-12-14'), 'locationId');
        $this->assertInvalid(fn () => $this->check($csv, 1, 99, '2026-12-14'), 'subunitId');
        $this->assertInvalid(fn () => $this->check($csv, 1, 1, '2026-12-15'), 'effectiveFrom');
    }

    public function testRowOutsideScopeErrors(): void
    {
        $csv = $this->csv(['E007', 'Mon,Wed'], ['E002', 'Tue,Thu'], ['E004', 'Mon,Tue,Wed']);
        // Pune + Engineering: 2 is only in Mumbai (and in HR Operations)
        $this->assertEquals(
            [2 => [], 3 => ['Not in Pune · Engineering'], 4 => []],
            $this->errorsByLine($this->check($csv, 1, 3, '2026-12-14'))
        );
        // Mumbai + Engineering: 7 is in Mumbai and Engineering; 4 is only in Pune
        $this->assertEquals(
            [2 => [], 3 => ['Not in Mumbai · Engineering'], 4 => ['Not in Mumbai · Engineering']],
            $this->errorsByLine($this->check($csv, 2, 3, '2026-12-14'))
        );
    }

    public function testSubunitScopeIncludesDescendants(): void
    {
        $csv = $this->csv(['E007', 'Mon,Wed'], ['E004', 'Mon,Tue,Wed']);
        // 7 is in Platform, below Engineering and the root
        foreach ([3, 4, 1] as $subunit) {
            $errors = $this->errorsByLine($this->check($csv, 1, $subunit, '2026-12-14'));
            $this->assertSame([], $errors[2], "sub-unit $subunit");
        }
        // Platform alone leaves 4 (Engineering) out
        $this->assertSame(['Not in Pune · Platform'], $this->errorsByLine($this->check($csv, 1, 4, '2026-12-14'))[3]);
    }

    public function testNarrowerUploadCoversEmployee(): void
    {
        $this->saveUpload($this->csv(['E007', 'Tue,Thu']), 1, 4, '2026-12-14');
        $csv = $this->csv(['E007', 'Mon,Wed'], ['E004', 'Mon,Tue,Wed']);

        $result = $this->check($csv, 1, 3, '2026-12-21');
        $this->assertEquals(
            [2 => ['Covered by the Pune · Platform upload'], 3 => []],
            $this->errorsByLine($result)
        );
        // The narrower upload starts after this one: it does not cover yet
        $this->assertSame([], $this->errorsByLine($this->check($csv, 1, 3, '2026-12-07'))[2]);
        // Another location is not compared
        $this->assertSame([], $this->errorsByLine($this->check($csv, 2, 3, '2026-12-21'))[2]);

        $this->service()->save($result['uploadId'], true);
        $schedules = $this->schedules(7);
        $this->assertCount(1, $schedules);
        $this->assertSame(['Tue', 'Thu'], $schedules[0]->getWeekdayNames());
        $this->assertCount(1, $this->schedules(4));
    }

    public function testTwoLocationsLastWins(): void
    {
        $pune = $this->saveUpload($this->csv(['E007', 'Mon,Wed']), 1, 3, '2026-12-14');
        $mumbai = $this->saveUpload($this->csv(['E007', 'Tue,Thu']), 2, 1, '2026-12-21');

        $this->assertTrue($pune['rows'][0]['saved']);
        $this->assertTrue($mumbai['rows'][0]['saved']);
        $schedules = $this->schedules(7);
        $this->assertSame(['Mon', 'Wed'], $schedules[0]->getWeekdayNames());
        $this->assertSame(['Tue', 'Thu'], $schedules[1]->getWeekdayNames());
        $this->assertSame($mumbai['id'], $schedules[1]->getUpload()->getId());

        $row = $this->service()->getUploadDetail($pune['id'])['rows'][0];
        $this->assertSame('CHANGED_BY_UPLOAD', $row['now']['status']);
        $this->assertSame($mumbai['id'], $row['now']['uploadId']);
        $this->assertSame('Mumbai · Organization', $row['now']['scope']);
    }

    public function testSameScopeSameDateLaterWins(): void
    {
        $first = $this->saveUpload($this->csv(['E007', 'Mon,Wed']), 1, 3, '2026-12-07');
        $second = $this->saveUpload($this->csv(['E007', 'Tue,Thu']), 1, 3, '2026-12-07');

        $schedules = $this->schedules(7);
        $this->assertCount(1, $schedules);
        $this->assertSame(['Tue', 'Thu'], $schedules[0]->getWeekdayNames());
        $this->assertSame($second['id'], $schedules[0]->getUpload()->getId());

        $service = $this->service();
        $this->assertSame('CURRENT', $service->getUploadDetail($second['id'])['status']);
        $firstDetail = $service->getUploadDetail($first['id']);
        $this->assertSame('REPLACED', $firstDetail['status']);
        $this->assertSame('2026-12-07', $firstDetail['replacedOn']);
        $this->assertSame('CHANGED_BY_UPLOAD', $firstDetail['rows'][0]['now']['status']);
        $this->assertSame($second['id'], $firstDetail['rows'][0]['now']['uploadId']);
    }

    public function testSaveStoresFileUploadRowRowsAndHistory(): void
    {
        $csv = $this->csv(['E007', 'Mon,Wed'], ['E999', 'Tue']);
        $result = $this->saveUpload($csv, 1, 1, '2026-12-14');

        $this->assertSame('plan.csv', $result['fileName']);
        $this->assertSame([2, 3], array_column($result['rows'], 'line'));
        $this->assertSame([true, false], array_column($result['rows'], 'saved'));

        $this->getEntityManager()->clear();
        $upload = $this->getEntityManager()->find(WfoScheduleUpload::class, $result['id']);
        $this->assertSame([1, 1, '2026-12-14', 'plan.csv'], [
            $upload->getLocation()->getId(), $upload->getSubunit()->getId(),
            $upload->getEffectiveFrom()->format('Y-m-d'), $upload->getFileName(),
        ]);
        $this->assertSame([2, 1, 1], [$upload->getRowCount(), $upload->getSavedCount(), $upload->getFailedCount()]);
        $this->assertSame($csv, (new ScheduleFileStore($this->dir))->read($upload->getStoredName()));
        $this->assertSame(1, $upload->getCreatedBy()->getId());
        $this->assertEquals([
            ['line' => 2, 'employeeId' => 'E007', 'empNumber' => 7, 'name' => 'Plain Engineer', 'weekdays' => ['Mon', 'Wed'], 'error' => null],
            ['line' => 3, 'employeeId' => 'E999', 'empNumber' => null, 'name' => null, 'weekdays' => ['Tue'], 'error' => 'No current employee has this Employee Id'],
        ], $upload->getRows());

        $history = $this->getEntityManager()->getRepository(WfoHistory::class)
            ->findOneBy(['entity' => ScheduleUploadService::HISTORY_ENTITY]);
        $this->assertSame($upload->getId(), $history->getEntityId());
        $this->assertSame(ScheduleUploadService::HISTORY_ACTION, $history->getAction());
        $this->assertEquals(
            ['fileName' => 'plan.csv', 'rows' => 2, 'saved' => 1, 'failed' => 1],
            $history->getNewValue()
        );
    }

    public function testRowsWithErrorsNeedSaveValidRows(): void
    {
        $service = $this->service();
        $uploadId = $service->upload('plan.csv', $this->csv(['E007', 'Mon,Wed'], ['E999', 'Tue']), 1, 1, new DateTime('2026-12-14'))['uploadId'];
        $this->assertInvalid(fn () => $service->save($uploadId, false), 'saveValidRows');
        $this->assertSame(0, $this->rowCount(WfoScheduleUpload::class));
        $this->assertDirectoryDoesNotExist($this->dir);
    }

    public function testSaveWritesScheduleWithUploadId(): void
    {
        $result = $this->saveUpload($this->csv(['E007', 'Mon,Wed'], ['E004', 'Tue,Wed,Thu']), 1, 1, '2026-12-14');

        $seven = $this->schedules(7);
        $this->assertSame('2026-12-14', $seven[0]->getEffectiveFrom()->format('Y-m-d'));
        $this->assertSame(['Mon', 'Wed'], $seven[0]->getWeekdayNames());
        $this->assertSame($result['id'], $seven[0]->getUpload()->getId());
        $this->assertNull($seven[0]->getRemark());
        $this->assertSame('UPLOAD', \OrangeHRM\Wfo\Api\Model\WfoScheduleModel::sourceOf($seven[0]));
        $this->assertSame($result['id'], $this->schedules(4)[0]->getUpload()->getId());
        // each schedule has its own history row
        $this->assertSame(2, $this->historyCount(ScheduleService::HISTORY_ENTITY, 'CREATE'));

        $this->expectException(RecordNotFoundException::class);
        $this->service()->save('0123456789abcdef0123456789abcdef', true);
    }

    public function testMissingEmployeesKeepOldDays(): void
    {
        (new ScheduleService())->save(4, ['Mon', 'Tue', 'Wed'], new DateTime('2026-12-07'), 'Earlier');
        $this->saveUpload($this->csv(['E007', 'Mon,Wed']), 1, 1, '2026-12-14');

        $four = $this->schedules(4);
        $this->assertCount(1, $four);
        $this->assertSame(['Mon', 'Tue', 'Wed'], $four[0]->getWeekdayNames());
        $this->assertNull($four[0]->getUpload());
    }

    public function testStoreFailureSavesNothing(): void
    {
        $blocker = tempnam(sys_get_temp_dir(), 'wfo-blocker-');
        $service = $this->service($blocker . '/files');
        $uploadId = $service->upload('plan.csv', $this->csv(['E007', 'Mon,Wed']), 1, 1, new DateTime('2026-12-14'))['uploadId'];
        try {
            $service->save($uploadId, true);
            $this->fail('RuntimeException expected');
        } catch (RuntimeException $e) {
            $this->assertSame("Couldn't store the file", $e->getMessage());
        } finally {
            unlink($blocker);
        }
        $this->assertSame(0, $this->rowCount(WfoScheduleUpload::class));
        $this->assertSame(0, $this->rowCount(WfoSchedule::class));
        $this->assertSame(0, $this->rowCount(WfoHistory::class));
    }

    public function testDetailNowStatuses(): void
    {
        $connection = $this->getEntityManager()->getConnection();
        $connection->executeStatement(
            "INSERT INTO ohrm_wfo_assignment (emp_number, policy_id, effective_from, created_at)"
            . " VALUES (3, 1, '2026-12-07', '2026-12-01 00:00:00'), (5, 1, '2026-12-07', '2026-12-01 00:00:00')"
        );
        $connection->executeStatement('INSERT INTO hs_hr_emp_locations (emp_number, location_id) VALUES (3, 1), (5, 1)');

        $first = $this->saveUpload(
            $this->csv(['E004', 'Mon,Tue,Wed'], ['E007', 'Mon,Wed'], ['E003', 'Tue,Thu'], ['E999', 'Mon']),
            1,
            1,
            '2026-12-07'
        );
        (new ScheduleService())->save(7, ['Tue', 'Thu'], new DateTime('2026-12-14'), 'Team move');
        $second = $this->saveUpload($this->csv(['E003', 'Mon,Tue']), 1, 1, '2026-12-14');
        $third = $this->saveUpload($this->csv(['E005', 'Mon,Wed']), 1, 1, '2026-12-21');

        $detail = $this->service()->getUploadDetail($first['id']);
        $this->assertSame(['id', 'location', 'subunit', 'effectiveFrom', 'status', 'replacedOn', 'rowCount', 'savedCount', 'failedCount', 'fileName', 'uploadedBy', 'uploadedAt', 'rows', 'counts'], array_keys($detail));
        $this->assertSame([['id' => 1, 'name' => 'Pune'], ['id' => 1, 'name' => 'Organization']], [$detail['location'], $detail['subunit']]);
        $this->assertSame('2026-12-07', $detail['effectiveFrom']);
        // the next upload for the scope starts on 14th, after today
        $this->assertSame('CURRENT', $detail['status']);
        $this->assertNull($detail['replacedOn']);
        $this->assertSame(['empNumber' => 1, 'name' => 'Hema Ops'], $detail['uploadedBy']);
        $byEmployee = array_combine(array_column($detail['rows'], 'employeeId'), array_column($detail['rows'], 'now'));
        $this->assertSame('IN_FORCE', $byEmployee['E004']['status']);
        $this->assertSame('CHANGED_BY_EDIT', $byEmployee['E007']['status']);
        $this->assertSame(['2026-12-14', 'Hema Ops'], [$byEmployee['E007']['effectiveFrom'], $byEmployee['E007']['by']]);
        $this->assertSame('CHANGED_BY_UPLOAD', $byEmployee['E003']['status']);
        $this->assertSame([$second['id'], 'Pune · Organization'], [$byEmployee['E003']['uploadId'], $byEmployee['E003']['scope']]);
        $this->assertSame('NOT_SAVED', $byEmployee['E999']['status']);
        $this->assertSame('No current employee has this Employee Id', $byEmployee['E999']['error']);
        $this->assertSame(
            ['IN_FORCE' => 1, 'STARTS' => 0, 'CHANGED_BY_EDIT' => 1, 'CHANGED_BY_UPLOAD' => 1, 'NOT_SAVED' => 1],
            $detail['counts']
        );

        $future = $this->service()->getUploadDetail($third['id']);
        $this->assertSame('UPCOMING', $future['status']);
        $this->assertSame('STARTS', $future['rows'][0]['now']['status']);
        $this->assertSame('2026-12-21', $future['rows'][0]['now']['effectiveFrom']);
        $this->assertSame(1, $future['counts']['STARTS']);

        $this->expectException(RecordNotFoundException::class);
        $this->service()->getUploadDetail(9999);
    }

    public function testUnreadableFileIsExplained(): void
    {
        $result = $this->check("Name,Policy\nA,B\n", 1, 1, '2026-12-14');
        $this->assertNull($result['uploadId']);
        $this->assertSame("The 'Employee Id' column is missing", $result['fileError']);
        $this->assertSame([], $result['rows']);
    }

    public function testAnotherUsersUploadIsNotFound(): void
    {
        $cache = new ArrayAdapter();
        $this->getContainer()->set(Services::CACHE, $cache);
        $uploadId = $this->check($this->csv(['E007', 'Mon,Wed']), 1, 1, '2026-12-14')['uploadId'];
        $this->actAs(2, 2);
        $this->getContainer()->set(Services::CACHE, $cache);
        $this->expectException(RecordNotFoundException::class);
        $this->service()->save($uploadId, true);
    }

    public function testListFiltersByDerivedStatusAndPaginates(): void
    {
        $old = $this->saveUpload($this->csv(['E007', 'Mon,Wed']), 1, 1, '2026-12-07');
        $current = $this->saveUpload($this->csv(['E007', 'Tue,Thu']), 1, 1, '2026-12-07');
        $upcoming = $this->saveUpload($this->csv(['E007', 'Mon,Thu']), 1, 1, '2026-12-14');
        $other = $this->saveUpload($this->csv(['E007', 'Mon,Wed']), 2, 1, '2026-12-07');

        $service = $this->service();
        $all = $service->getUploads('all', 50, 0);
        $this->assertSame(4, $all['total']);
        $this->assertSame(
            [$upcoming['id'], $other['id'], $current['id'], $old['id']],
            array_map(fn ($item) => $item['upload']->getId(), $all['items'])
        );
        $active = $service->getUploads('active', 50, 0);
        $this->assertSame(3, $active['total']);
        $this->assertSame(
            [$upcoming['id'], $other['id'], $current['id']],
            array_map(fn ($item) => $item['upload']->getId(), $active['items'])
        );
        $page = $service->getUploads('all', 2, 1);
        $this->assertSame(4, $page['total']);
        $this->assertSame([$other['id'], $current['id']], array_map(fn ($item) => $item['upload']->getId(), $page['items']));
        $this->assertSame('Hema Ops', $page['items'][0]['uploadedBy']['name']);
    }

    /**
     * @return array<int, array<int, string>> the Schedules sheet's rows (header first)
     */
    private function templateRows(string $content): array
    {
        $path = tempnam(sys_get_temp_dir(), 'wfo-test-');
        file_put_contents($path, $content);
        $spreadsheet = IOFactory::load($path);
        unlink($path);
        $rows = $spreadsheet->getSheetByName('Schedules')->toArray(null, true, false, false);
        return array_values(array_filter($rows, fn (array $row) => array_filter($row, fn ($cell) => $cell !== null && $cell !== '') !== []));
    }

    public function testTemplateRowsForScopeWithPolicyAndCurrentDays(): void
    {
        $schedule = new ScheduleService();
        $schedule->save(7, ['Tue', 'Thu'], new DateTime('2026-12-07'), 'Set');
        $connection = $this->getEntityManager()->getConnection();
        // 4 is exempt from the date: it takes no office days, so the template leaves it out; 7 is FIXED (Standard, 2 days)
        $connection->executeStatement('UPDATE ohrm_wfo_assignment SET policy_id = NULL WHERE emp_number = 4');

        $rows = $this->templateRows($this->service()->getTemplate(1, 3, new DateTime('2026-12-14')));

        $this->assertSame(
            ['Employee Id', 'Name', 'Job title', 'Sub-unit', 'Policy', 'Office days needed', 'Current office days',
                'Day 1', 'Day 2', 'Day 3'],
            $rows[0]
        );
        $this->assertCount(2, $rows);
        $this->assertEquals(
            ['E007', 'Plain Engineer', 'Engineer', 'Platform', 'Standard', 2, 'Tue,Thu', 'Tuesday', 'Thursday', null],
            $rows[1]
        );
    }

    public function testTemplateListsOnlyEmployeesOnAFixedPolicyOnTheDate(): void
    {
        $connection = $this->getEntityManager()->getConnection();
        // 4 flexible, from 2026-12-14 only: FIXED on the 7th, not on the 14th
        $connection->executeStatement(
            "INSERT INTO ohrm_wfo_assignment (emp_number, policy_id, effective_from, created_at) VALUES (4, 4, '2026-12-14', '2026-12-01 00:00:00')"
        );
        $ids = fn (string $date) => array_column(
            array_slice($this->templateRows($this->service()->getTemplate(1, 3, new DateTime($date))), 1),
            0
        );
        $this->assertSame(['E007', 'E004'], $ids('2026-12-07'));
        $this->assertSame(['E007'], $ids('2026-12-14'));
    }

    public function testTemplatePrefillsTheScheduleInForceOnTheUploadDate(): void
    {
        $schedule = new ScheduleService();
        $schedule->save(7, ['Tue', 'Thu'], new DateTime('2026-12-07'), 'Set');
        $schedule->save(7, ['Mon', 'Wed'], new DateTime('2026-12-14'), 'Changed');

        $rows = $this->templateRows($this->service()->getTemplate(1, 4, new DateTime('2026-12-14')));
        $this->assertSame('Mon,Wed', $rows[1][6]);
        $this->assertSame(['Monday', 'Wednesday'], [$rows[1][7], $rows[1][8]]);
        // the week before the change: the earlier days
        $rows = $this->templateRows($this->service()->getTemplate(1, 4, new DateTime('2026-12-07')));
        $this->assertSame('Tue,Thu', $rows[1][6]);
        $this->assertSame(['Tuesday', 'Thursday'], [$rows[1][7], $rows[1][8]]);
        // after a later row starts, uploading the untouched template changes nothing
        $content = $this->service()->getTemplate(1, 4, new DateTime('2026-12-14'));
        $service = $this->service();
        $uploadId = $service->upload('template.xlsx', $content, 1, 4, new DateTime('2026-12-14'))['uploadId'];
        $service->save($uploadId, true);
        $this->assertSame(['Mon', 'Wed'], $this->schedules(7)[1]->getWeekdayNames());
    }

    /**
     * Review: a schedule that no longer fits the policy is not cut to fit: the day cells stay empty, so HR chooses
     */
    public function testTemplateLeavesDaysEmptyWhenTheScheduleNoLongerFits(): void
    {
        (new ScheduleService())->save(7, ['Tue', 'Thu'], new DateTime('2026-12-07'), 'Set');
        // Standard now needs 3 days
        $this->getEntityManager()->getConnection()->executeStatement(
            'UPDATE ohrm_wfo_policy_version SET required_days = 3 WHERE policy_id = 1'
        );
        $this->getEntityManager()->clear();
        $rows = $this->templateRows($this->service()->getTemplate(1, 4, new DateTime('2026-12-14')));
        $this->assertSame('Tue,Thu', $rows[1][6]);
        $this->assertSame([null, null, null], [$rows[1][7], $rows[1][8], $rows[1][9]]);
    }

    public function testTemplateLeavesOutNarrowerCovered(): void
    {
        $this->saveUpload($this->csv(['E007', 'Tue,Thu']), 1, 4, '2026-12-14');

        $ids = fn (string $date) => array_column(
            array_slice($this->templateRows($this->service()->getTemplate(1, 3, new DateTime($date))), 1),
            0
        );
        $this->assertSame(['E004'], $ids('2026-12-21'));
        // the narrower upload starts after: it does not cover yet
        $this->assertSame(['E007', 'E004'], $ids('2026-12-07'));
    }

    public function testTemplateUploadsBackCleanly(): void
    {
        $schedule = new ScheduleService();
        $schedule->save(7, ['Tue', 'Thu'], new DateTime('2026-12-07'), 'Set');
        // a mixed scope: 4 is exempt, so it is not in the template and nothing about it is an error
        $this->getEntityManager()->getConnection()->executeStatement(
            'UPDATE ohrm_wfo_assignment SET policy_id = NULL WHERE emp_number = 4'
        );

        $content = $this->service()->getTemplate(1, 3, new DateTime('2026-12-14'));
        $result = $this->service()->upload('template.xlsx', $content, 1, 3, new DateTime('2026-12-14'));

        $this->assertNull($result['fileError']);
        $this->assertCount(1, $result['rows']);
        $this->assertSame([[]], array_column($result['rows'], 'errors'));
    }

    public function testRootScopeIncludesEmployeesWithNoSubunit(): void
    {
        // 4 has no sub-unit: the root scope means all sub-units, so in scope; a named sub-unit leaves it out
        $connection = $this->getEntityManager()->getConnection();
        $connection->executeStatement('UPDATE hs_hr_employee SET work_station = NULL WHERE emp_number = 4');
        $csv = $this->csv(['E004', 'Mon,Tue,Wed']);

        $this->assertSame([], $this->errorsByLine($this->check($csv, 1, 1, '2026-12-14'))[2]);
        $this->assertSame(['Not in Pune · Engineering'], $this->errorsByLine($this->check($csv, 1, 3, '2026-12-14'))[2]);
        $ids = fn (int $subunit) => array_column(
            array_slice($this->templateRows($this->service()->getTemplate(1, $subunit, new DateTime('2026-12-14'))), 1),
            0
        );
        $this->assertContains('E004', $ids(1));
        $this->assertNotContains('E004', $ids(3));
        // a narrower upload doesn't cover someone with no sub-unit
        $this->saveUpload($this->csv(['E007', 'Tue,Thu']), 1, 4, '2026-12-14');
        $this->assertSame([], $this->errorsByLine($this->check($csv, 1, 1, '2026-12-21'))[2]);
    }

    public function testDeletingALocationOrSubunitKeepsTheUploadAsReplaced(): void
    {
        $connection = $this->getEntityManager()->getConnection();
        $connection->executeStatement("INSERT INTO ohrm_location (id, name, country_code) VALUES (3, 'Delhi', 'IN')");
        $connection->executeStatement(
            "INSERT INTO ohrm_subunit (id, name, lft, rgt, level) VALUES (6, 'Temp', 11, 12, 1)"
        );
        $csv = $this->csv(['E007', 'Mon,Wed']);
        $byLocation = $this->saveUpload($csv, 3, 1, '2026-12-07')['id'];
        $bySubunit = $this->saveUpload($csv, 1, 6, '2026-12-07')['id'];
        $control = $this->saveUpload($csv, 1, 4, '2026-12-07')['id'];
        $statuses = fn () => array_column(
            array_map(fn ($item) => ['id' => $item['upload']->getId(), 'status' => $item['status'], 'replacedOn' => $item['replacedOn']], $this->service()->getUploads('all', 50, 0)['items']),
            null,
            'id'
        );
        $this->assertSame('CURRENT', $statuses()[$byLocation]['status']);

        $connection->executeStatement('DELETE FROM ohrm_location WHERE id = 3');
        $connection->executeStatement('DELETE FROM ohrm_subunit WHERE id = 6');
        $this->getEntityManager()->clear();

        $after = $statuses();
        foreach ([$byLocation, $bySubunit] as $id) {
            $this->assertSame('REPLACED', $after[$id]['status']);
            $this->assertNull($after[$id]['replacedOn']);
        }
        $this->assertSame('CURRENT', $after[$control]['status']);
        $this->assertSame([$control], array_map(
            fn ($item) => $item['upload']->getId(),
            $this->service()->getUploads('active', 50, 0)['items']
        ));
        $detail = $this->service()->getUploadDetail($byLocation);
        $this->assertSame('REPLACED', $detail['status']);
        $this->assertNull($detail['location']['id']);
        $this->assertNull($detail['location']['name']);
        $this->assertNull($this->service()->getUploadDetail($bySubunit)['subunit']['id']);
    }

    public function testTemplateSheetIsProtectedWithOnlyWeekdaysUnlocked(): void
    {
        (new ScheduleService())->save(7, ['Tue', 'Thu'], new DateTime('2026-12-07'), 'Set');
        $path = tempnam(sys_get_temp_dir(), 'wfo-test-');
        file_put_contents($path, $this->service()->getTemplate(1, 3, new DateTime('2026-12-14')));
        $sheet = IOFactory::load($path)->getSheetByName('Schedules');
        unlink($path);

        $this->assertTrue($sheet->getProtection()->getSheet());
        $this->assertSame('', $sheet->getProtection()->getPassword());
        $this->assertNotSame('unprotected', $sheet->getStyle('A2')->getProtection()->getLocked());
        $this->assertNotSame('unprotected', $sheet->getStyle('G3')->getProtection()->getLocked());
        // E007 needs 2 days: Day 1 and Day 2 open, Day 3 locked
        $row = $sheet->getCell('A2')->getValue() === 'E007' ? 2 : 3;
        $this->assertSame('unprotected', $sheet->getStyle("H$row")->getProtection()->getLocked());
        $this->assertSame('unprotected', $sheet->getStyle("I$row")->getProtection()->getLocked());
        $this->assertNotSame('unprotected', $sheet->getStyle("J$row")->getProtection()->getLocked());
        // Each open day cell is a weekday dropdown
        $validation = $sheet->getCell("H$row")->getDataValidation();
        $this->assertSame('list', $validation->getType());
        $this->assertStringContainsString('Monday', $validation->getFormula1());
    }

    public function testTemplateRefusesUnknownScopeAndNonMonday(): void
    {
        $this->assertInvalid(fn () => $this->service()->getTemplate(99, 3, new DateTime('2026-12-14')), 'locationId');
        $this->assertInvalid(fn () => $this->service()->getTemplate(1, 99, new DateTime('2026-12-14')), 'subunitId');
        $this->assertInvalid(fn () => $this->service()->getTemplate(1, 3, new DateTime('2026-12-15')), 'effectiveFrom');
    }

    public function testARowThatFailsUnexpectedlyStillFinalisesTheUpload(): void
    {
        $stub = new class () extends ScheduleService {
            public function save(
                int $empNumber,
                array $weekdays,
                \DateTimeInterface $effectiveFrom,
                ?string $remark = null,
                ?WfoScheduleUpload $upload = null
            ): WfoSchedule {
                if ($upload !== null && $empNumber === 4) {
                    throw new RuntimeException('Deadlock');
                }
                return parent::save($empNumber, $weekdays, $effectiveFrom, $remark, $upload);
            }
        };
        $this->getContainer()->set(Services::WFO_SCHEDULE_SERVICE, $stub);
        $result = $this->saveUpload($this->csv(['E007', 'Mon,Wed'], ['E004', 'Mon,Tue,Wed']), 1, 1, '2026-12-14');

        $this->assertSame([true, false], array_column($result['rows'], 'saved'));
        $this->assertSame([[], ["Couldn't save this row: try again"]], array_column($result['rows'], 'errors'));
        $this->getEntityManager()->clear();
        $upload = $this->getEntityManager()->find(WfoScheduleUpload::class, $result['id']);
        $this->assertSame([2, 1, 1], [$upload->getRowCount(), $upload->getSavedCount(), $upload->getFailedCount()]);
        $this->assertSame("Couldn't save this row: try again", $upload->getRows()[1]['error']);
        $this->assertCount(1, $this->schedules(7));
        $this->assertCount(0, $this->schedules(4));
        $this->assertSame(1, $this->historyCount(ScheduleUploadService::HISTORY_ENTITY, 'UPLOAD'));
    }

    public function testListWithManyUploadsNamesTheUploaders(): void
    {
        foreach (['2026-11-30', '2026-12-07', '2026-12-14', '2026-12-21', '2026-12-28'] as $date) {
            $this->saveUpload($this->csv(['E007', 'Mon,Wed']), 1, 1, $date);
        }
        $list = $this->service()->getUploads('all', 3, 1);
        $this->assertSame(5, $list['total']);
        $this->assertCount(3, $list['items']);
        $this->assertSame(
            [['empNumber' => 1, 'name' => 'Hema Ops']],
            array_values(array_unique(array_column($list['items'], 'uploadedBy'), SORT_REGULAR))
        );
    }
}
