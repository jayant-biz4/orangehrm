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

use OrangeHRM\Core\Api\V2\Exception\RecordNotFoundException;
use OrangeHRM\Entity\WfoAssignment;
use OrangeHRM\Entity\WfoClientPosting;
use OrangeHRM\Entity\WfoHistory;
use OrangeHRM\Entity\WfoSchedule;
use OrangeHRM\Framework\Services;
use OrangeHRM\Wfo\Service\ScheduleUploadService;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/**
 * Logged in as Hema (WfoHr, E001). Go-live 2026-12-16; 2026-12-21 is a Monday.
 *
 * @group Wfo
 * @group Service
 */
class ScheduleUploadServiceTest extends AbstractWfoEmployeeSetupTestCase
{
    private const FILE = <<<CSV
Employee Id,Policy,Weekdays,Client,Client from,Client to,Effective from
E003,Standard,"Tue,Thu",,,,21-12-2026
E007,,mon wed,,,,2026-12-21
E004,,Fri,,,,2026-12-21

E999,Standard,,,,,2026-12-21
E006,Exempt,,,,,2026-12-21
E005,Nope,,,,,2026-12-21
E001,Exempt,,,,,2026-12-21
E005,,,Initech,04-01-2027,,
E007,,,Initech,2026-12-20,,
E002,,,,,,
E005,exempt,,,,,46377
CSV;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useArrayCache();
    }

    private function useArrayCache(): void
    {
        $this->getContainer()->set(Services::CACHE, new ArrayAdapter());
    }

    private function rowCount(string $entityClass): int
    {
        return $this->getEntityManager()->getRepository($entityClass)->count([]);
    }

    /**
     * @return array<int, string[]> errors by line
     */
    private function errorsByLine(array $rows): array
    {
        return array_column($rows, 'errors', 'line');
    }

    public function testCheckingSavesNothingAndExplainsEachRow(): void
    {
        $counts = [$this->rowCount(WfoAssignment::class), $this->rowCount(WfoSchedule::class), $this->rowCount(WfoClientPosting::class)];
        $result = (new ScheduleUploadService())->upload('plan.csv', self::FILE);

        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $result['uploadId']);
        $this->assertEquals([
            2 => [],
            3 => [],
            4 => ['Choose exactly 3 weekdays'],
            6 => ['No current employee has this Employee Id'],
            7 => ['No current employee has this Employee Id'],
            8 => ["No active policy is called 'Nope'"],
            9 => ['You can not change your own WFO records'],
            10 => [],
            11 => ['The posting overlaps another posting of the employee'],
            12 => ['Nothing to save: fill in Policy, Weekdays or Client'],
            13 => [],
        ], $this->errorsByLine($result['rows']));
        $this->assertSame('New Joiner', $result['rows'][0]['employeeName']);
        $this->assertFalse($result['rows'][0]['saved']);
        $this->assertEquals(
            [$this->rowCount(WfoAssignment::class), $this->rowCount(WfoSchedule::class), $this->rowCount(WfoClientPosting::class)],
            $counts
        );
        $this->assertSame(0, $this->rowCount(WfoHistory::class));
    }

    public function testRowsWithErrorsNeedSaveValidRows(): void
    {
        $service = new ScheduleUploadService();
        $uploadId = $service->upload('plan.csv', self::FILE)['uploadId'];
        $this->assertInvalid(fn () => $service->save($uploadId, false), 'saveValidRows');
    }

    public function testSavesTheValidRowsOnce(): void
    {
        $service = new ScheduleUploadService();
        $uploadId = $service->upload('plan.csv', self::FILE)['uploadId'];
        $result = $service->save($uploadId, true);

        $this->assertEquals([2, 3, 10, 13], array_column(array_filter($result['rows'], fn ($row) => $row['saved']), 'line'));
        $this->getEntityManager()->clear();
        $schedules = $this->getEntityManager()->getRepository(WfoSchedule::class)->findBy([], ['id' => 'ASC']);
        $this->assertEquals([['Tue', 'Thu'], ['Mon', 'Wed']], array_map(fn ($s) => $s->getWeekdayNames(), $schedules));
        $this->assertEquals(3, $schedules[0]->getEmployee()->getEmpNumber());
        $assignment = $this->getEntityManager()->getRepository(WfoAssignment::class)->findOneBy(['employee' => 3]);
        $this->assertEquals('2026-12-21', $assignment->getEffectiveFrom()->format('Y-m-d'));
        $this->assertSame(1, $assignment->getPolicy()->getId());
        $exempt = $this->getEntityManager()->getRepository(WfoAssignment::class)->findOneBy(['employee' => 5]);
        $this->assertNull($exempt->getPolicy());
        $posting = $this->getEntityManager()->getRepository(WfoClientPosting::class)->findOneBy(['employee' => 5]);
        $this->assertEquals(['Initech', '2027-01-04', null], [
            $posting->getClientName(), $posting->getFromDate()->format('Y-m-d'), $posting->getToDate(),
        ]);

        $upload = $this->getEntityManager()->getRepository(WfoHistory::class)
            ->findOneBy(['entity' => ScheduleUploadService::HISTORY_ENTITY]);
        $this->assertSame(ScheduleUploadService::HISTORY_ACTION, $upload->getAction());
        $this->assertEquals(['fileName' => 'plan.csv', 'rows' => 11, 'saved' => 4, 'failed' => 7], $upload->getNewValue());

        $this->expectException(RecordNotFoundException::class);
        $service->save($uploadId, true);
    }

    public function testAValidFileSavesWithoutAsking(): void
    {
        $service = new ScheduleUploadService();
        $uploadId = $service->upload('ok.csv', "Employee Id,Weekdays,Effective from\nE007,\"Mon,Wed\",2026-12-21\n")['uploadId'];
        $this->assertTrue($service->save($uploadId, false)['rows'][0]['saved']);
    }

    public function testAnotherUsersUploadIsNotFound(): void
    {
        $cache = new ArrayAdapter();
        $this->getContainer()->set(Services::CACHE, $cache);
        $uploadId = (new ScheduleUploadService())->upload('plan.csv', self::FILE)['uploadId'];
        $this->actAs(2, 2);
        $this->getContainer()->set(Services::CACHE, $cache);
        $this->expectException(RecordNotFoundException::class);
        (new ScheduleUploadService())->save($uploadId, true);
    }

    public function testUnreadableFileIsExplained(): void
    {
        $result = (new ScheduleUploadService())->upload('x.csv', "Name,Policy\nA,B\n");
        $this->assertNull($result['uploadId']);
        $this->assertSame("Unknown column 'name'. Use the template's columns", $result['fileError']);
        $this->assertSame([], $result['rows']);
    }

    public function testTemplateHasTheColumnsAndAPolicyList(): void
    {
        $content = (new ScheduleUploadService())->getTemplate();
        $path = tempnam(sys_get_temp_dir(), 'wfo-test-');
        file_put_contents($path, $content);
        $spreadsheet = IOFactory::load($path);
        unlink($path);
        $sheet = $spreadsheet->getSheetByName('Schedules');
        $this->assertSame(
            ['Employee Id', 'Policy', 'Weekdays', 'Client', 'Client from', 'Client to', 'Effective from'],
            $sheet->rangeToArray('A1:G1')[0]
        );
        $this->assertSame(
            ['Managers', 'Monthly flex', 'Standard', 'Exempt'],
            array_column($spreadsheet->getSheetByName('Policies')->rangeToArray('A2:A5'), 0)
        );
        $this->assertSame('Policies!$A$2:$A$5', $sheet->getCell('B2')->getDataValidation()->getFormula1());

        // The template itself is a valid upload with no rows
        $result = (new ScheduleUploadService())->upload('wfo-schedule-template.xlsx', $content);
        $this->assertSame('The file has no rows', $result['fileError']);
    }
}
