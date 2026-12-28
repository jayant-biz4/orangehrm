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

use OrangeHRM\Core\Api\V2\Exception\InvalidParamException;
use OrangeHRM\Core\Api\V2\Exception\RecordNotFoundException;
use OrangeHRM\Entity\WfoClientPosting;
use OrangeHRM\Framework\Services;
use OrangeHRM\Wfo\Service\PostingUploadService;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/**
 * Fork patch (WFO)
 * WfoEmployeeSetup.yaml: caller is employee 1 (E001); 6 (E006) is terminated; 7 (E007) has Acme 2026-12-14..2026-12-31
 *
 * @group Wfo
 * @group Service
 */
class PostingUploadServiceTest extends AbstractWfoEmployeeSetupTestCase
{
    private const HEADER = "Employee Id,Name,Client,From,To,Note\n";

    protected function setUp(): void
    {
        parent::setUp();
        $this->getContainer()->set(Services::CACHE, new ArrayAdapter());
    }

    private function check(string $body): array
    {
        return (new PostingUploadService())->check('postings.csv', self::HEADER . $body);
    }

    private function byLine(array $result): array
    {
        return array_column($result['rows'], null, 'line');
    }

    private function postingsOf(int $empNumber): array
    {
        $this->getEntityManager()->clear();
        return array_map(
            fn (WfoClientPosting $p) => $p->getClientName() . ' ' . $p->getFromDate()->format('Y-m-d') . '..'
                . ($p->getToDate() === null ? 'open' : $p->getToDate()->format('Y-m-d')),
            $this->getEntityManager()->getRepository(WfoClientPosting::class)
                ->findBy(['employee' => $empNumber], ['fromDate' => 'ASC'])
        );
    }

    public function testCheckReportsEachRowError(): void
    {
        $result = $this->check(implode("\n", [
            'E099,,Acme,2027-01-04,2027-01-31,',        // 2 unknown
            'E006,,Acme,2027-01-04,2027-01-31,',        // 3 terminated
            'E001,,Acme,2027-01-04,2027-01-31,',        // 4 own record
            'E004,,,2027-01-04,2027-01-31,',            // 5 no client
            'E004,,Acme,soon,2027-01-31,',              // 6 bad from
            'E004,,Acme,2027-01-31,2027-01-04,',        // 7 to before from
            'E005,,Acme,2027-01-04,2027-01-31,',        // 8 overlaps line 9
            'E005,,Initech,2027-01-20,2027-02-28,',     // 9 overlaps line 8
            'E003,,Acme,2027-01-04,2027-01-10,',        // 10 fine
            'E003,,Acme,2027-01-11,2027-01-31,',        // 11 adjacent to 10: fine
        ]) . "\n");
        $rows = $this->byLine($result);
        foreach ([2, 3, 4, 5, 6, 7, 8, 9] as $line) {
            $this->assertNotEmpty($rows[$line]['errors'], "line $line");
        }
        $this->assertSame([], $rows[10]['errors']);
        $this->assertSame([], $rows[11]['errors']);
        $this->assertSame('ERROR', $rows[8]['status']);
        $this->assertSame('OK', $rows[10]['status']);
        $this->assertSame(['total' => 10, 'valid' => 2, 'warnings' => 0, 'errors' => 8], $result['counts']);
        $this->assertNotNull($result['uploadId']);
    }

    public function testOverlapWithAnExistingPostingIsAWarning(): void
    {
        $result = $this->check("E007,,Initech,2026-12-21,2027-01-15,Phase 2\n");
        $row = $result['rows'][0];
        $this->assertSame('WARNING', $row['status']);
        $this->assertSame([], $row['errors']);
        $this->assertSame([[
            'clientName' => 'Acme',
            'fromDate' => '2026-12-14',
            'toDate' => '2026-12-31',
            'action' => 'END',
            'endDate' => '2026-12-20',
            'startDate' => null,
        ]], $row['overwrites']);
        $this->assertSame(['total' => 1, 'valid' => 1, 'warnings' => 1, 'errors' => 0], $result['counts']);
    }

    public function testSaveAppliesValidRowsWithTheirOverwrites(): void
    {
        $result = $this->check("E007,,Initech,2026-12-21,2027-01-15,Phase 2\nE099,,Acme,2027-01-04,2027-01-31,\n");
        $service = new PostingUploadService();
        try {
            $service->save($result['uploadId'], false);
            $this->fail('rows with errors need saveValidRows');
        } catch (InvalidParamException $e) {
            $this->assertSame(['saveValidRows'], array_keys($e->getErrorBag()));
        }
        $saved = $service->save($result['uploadId'], true);
        $this->assertSame(['total' => 2, 'saved' => 1, 'failed' => 1], $saved['counts']);
        $this->assertSame(['Acme 2026-12-14..2026-12-20', 'Initech 2026-12-21..2027-01-15'], $this->postingsOf(7));

        // Used once
        $this->expectException(RecordNotFoundException::class);
        $service->save($result['uploadId'], true);
    }

    /**
     * Review Focus 3: save checks again against what is there now
     */
    public function testSaveChecksAgain(): void
    {
        $result = $this->check("E004,,Acme,2027-01-04,2027-01-31,\n");
        $this->getEntityManager()->getConnection()->executeStatement(
            "UPDATE hs_hr_employee SET termination_id = 1 WHERE emp_number = 4"
        );
        $saved = (new PostingUploadService())->save($result['uploadId'], true);
        $this->assertSame(['total' => 1, 'saved' => 0, 'failed' => 1], $saved['counts']);
        $this->assertSame([], $this->postingsOf(4));
    }

    public function testFileErrorIsReportedNotThrown(): void
    {
        $result = (new PostingUploadService())->check('postings.csv', "Employee Id,Client\nE004,Acme\n");
        $this->assertNull($result['uploadId']);
        $this->assertStringContainsString("'From' column is missing", $result['fileError']);
    }

    public function testTemplateHasTheColumnsAndTheEmployees(): void
    {
        $content = (new PostingUploadService())->getTemplate();
        $path = tempnam(sys_get_temp_dir(), 'tpl');
        file_put_contents($path, $content);
        \OrangeHRM\Wfo\Service\WfoLibraries::load();
        $book = (new \PhpOffice\PhpSpreadsheet\Reader\Xlsx())->load($path);
        unlink($path);
        $sheet = $book->getSheet(0);
        $this->assertSame(['Employee Id', 'Name', 'Client', 'From', 'To', 'Note'], $sheet->rangeToArray('A1:F1')[0]);
        $employees = $book->getSheetByName('Employees');
        $this->assertNotNull($employees);
        $ids = array_column($employees->toArray(), 0);
        $this->assertContains('E004', $ids);
        $this->assertNotContains('E006', $ids);
    }

    public function testLongNoteAndAmbiguousEmployeeIdAreErrors(): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            "UPDATE hs_hr_employee SET employee_id = 'E004' WHERE emp_number = 5"
        );
        $note = str_repeat('n', 300);
        $rows = $this->byLine($this->check("E003,,Acme,2027-01-04,2027-01-31,$note\nE004,,Acme,2027-01-04,2027-01-31,\n"));
        $this->assertSame('ERROR', $rows[2]['status']);
        $this->assertSame('ERROR', $rows[3]['status']);
        $this->assertStringContainsString('more than one', implode(' ', $rows[3]['errors']));

        // Characters the table can't store (emoji) are a row error, not a failed save
        $rows = $this->byLine($this->check("E003,,Acme \u{1F600},2027-01-04,2027-01-31,\n"));
        $this->assertSame('ERROR', $rows[2]['status']);
    }

    /**
     * Review: a row that fails while saving is marked as an error; after a database failure the rest are not
     * attempted, the saved rows are still evaluated and the upload can be saved again
     */
    public function testFailedRowIsAnErrorAndAClosedEntityManagerStopsTheRun(): void
    {
        $result = $this->check("E003,,Acme,2027-01-04,2027-01-31,\nE004,,Acme,2027-01-04,2027-01-31,\nE005,,Acme,2027-01-04,2027-01-31,\n");
        $postings = $this->getMockBuilder(\OrangeHRM\Wfo\Service\ClientPostingService::class)
            ->onlyMethods(['saveUploadedPosting'])
            ->getMock();
        $calls = 0;
        $postings->method('saveUploadedPosting')->willReturnCallback(function () use (&$calls) {
            $calls++;
            if ($calls === 2) {
                throw new \RuntimeException('Deadlock');
            }
            return [];
        });
        $service = $this->getMockBuilder(PostingUploadService::class)
            ->onlyMethods(['getClientPostingService', 'evaluateSaved', 'isEntityManagerOpen'])
            ->getMock();
        $service->method('getClientPostingService')->willReturn($postings);
        // A failed flush closes the EntityManager
        $service->method('isEntityManagerOpen')->willReturnCallback(function () use (&$calls) {
            return $calls < 2;
        });
        $service->expects($this->once())->method('evaluateSaved')->with([3]);
        $saved = $service->save($result['uploadId'], true);
        $this->assertSame(['total' => 3, 'saved' => 1, 'failed' => 2], $saved['counts']);
        $this->assertSame(2, $calls);
        $this->assertSame(['OK', 'ERROR', 'ERROR'], array_column($saved['rows'], 'status'));
        $this->assertTrue($saved['retry']);
    }

    /**
     * Review: any unexpected error stops the run (the in-memory state may not match the database any more)
     */
    public function testAnyUnexpectedErrorStopsTheRun(): void
    {
        $result = $this->check("E003,,Acme,2027-01-04,2027-01-31,\nE004,,Acme,2027-01-04,2027-01-31,\n");
        $postings = $this->getMockBuilder(\OrangeHRM\Wfo\Service\ClientPostingService::class)
            ->onlyMethods(['saveUploadedPosting'])
            ->getMock();
        $postings->method('saveUploadedPosting')->willThrowException(new \LogicException('Unexpected'));
        $service = $this->getMockBuilder(PostingUploadService::class)
            ->onlyMethods(['getClientPostingService'])
            ->getMock();
        $service->method('getClientPostingService')->willReturn($postings);
        $saved = $service->save($result['uploadId'], true);
        $this->assertTrue($saved['retry']);
        $this->assertSame(PostingUploadService::NOT_ATTEMPTED_MESSAGE, $saved['rows'][1]['errors'][0]);
    }
}
