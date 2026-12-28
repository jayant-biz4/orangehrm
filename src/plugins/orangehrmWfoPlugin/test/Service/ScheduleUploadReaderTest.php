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
use OrangeHRM\Tests\Util\TestCase;
use OrangeHRM\Wfo\Service\ScheduleUploadReader;
use OrangeHRM\Wfo\Service\WfoLibraries;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as XlsxWriter;
use ZipArchive;

/**
 * @group Wfo
 * @group Service
 */
class ScheduleUploadReaderTest extends TestCase
{
    private function fileError(callable $fn): string
    {
        try {
            $fn();
        } catch (InvalidParamException $e) {
            return $e->getErrorBag()['file']->getMessage();
        }
        $this->fail('InvalidParamException expected');
    }

    public function testReadsColumnsInAnyOrderAndSkipsBlankRows(): void
    {
        $rows = (new ScheduleUploadReader())->readCsv(
            "\xEF\xBB\xBF WEEKDAYS ,Employee Id\r\nTue,E1\r\n,\r\n\r\nMon,E2\r\n"
        );
        $this->assertEquals([2, 5], array_keys($rows));
        $this->assertSame('E1', $rows[2]['employeeId']);
        $this->assertSame('Tue', $rows[2]['weekdays']);
        $this->assertSame(['employeeId', 'weekdays'], array_keys($rows[2]));
    }

    public function testRefusesClientAndEffectiveFromColumns(): void
    {
        $reader = new ScheduleUploadReader();
        foreach (['Client', 'Client from', 'Client to', 'Effective from'] as $column) {
            $this->assertSame(
                "Unknown column '" . strtolower($column) . "'. Use the template's columns",
                $this->fileError(fn () => $reader->readCsv("Employee Id,Weekdays,$column\nE1,Mon,x\n")),
                $column
            );
        }
    }

    public function testIgnoresInformationalColumns(): void
    {
        $rows = (new ScheduleUploadReader())->readCsv(
            "Employee Id,Name,Location,Sub-unit,Job title,Policy,Office days needed,Current office days,Weekdays\n"
            . "E1,Ann,Pune,Eng,Dev,Standard,2,Mon,Tue\n"
        );
        $this->assertSame([2 => ['employeeId' => 'E1', 'weekdays' => 'Tue']], $rows);
    }

    public function testDuplicateEmployeeIdErrorsBothRows(): void
    {
        $reader = new ScheduleUploadReader();
        $rows = $reader->readCsv("Employee Id,Weekdays\nE1,Mon\nE2,Tue\n e1 ,Wed\nE2,Thu\nE3,Mon\n");
        $lines = $reader->duplicateLines($rows);
        sort($lines);
        $this->assertSame([2, 3, 4, 5], $lines);
    }

    /**
     * @param array<int, array<int, mixed>> $rows
     */
    private function xlsx(array $rows): string
    {
        WfoLibraries::load();
        $spreadsheet = new Spreadsheet();
        $spreadsheet->getActiveSheet()->fromArray($rows, null, 'A1', true);
        $stream = fopen('php://temp', 'r+');
        (new XlsxWriter($spreadsheet))->save($stream);
        rewind($stream);
        return stream_get_contents($stream);
    }

    public function testReadsXlsxNumbersDatesAndFormulaValues(): void
    {
        $content = $this->xlsx([
            ['Employee Id', 'Weekdays'],
            [1250, 'Tue,Thu'],
            [],
            ['E2', '=CONCAT("Mo","n")'],
        ]);
        $rows = (new ScheduleUploadReader())->read('plan.XLSX', $content);
        $this->assertEquals([2, 4], array_keys($rows));
        $this->assertSame('1250', $rows[2]['employeeId']);
        $this->assertSame('Tue,Thu', $rows[2]['weekdays']);
        // A formula gives the value saved in the file
        $this->assertSame('Mon', $rows[4]['weekdays']);
    }

    public function testRefusesBadXlsx(): void
    {
        $reader = new ScheduleUploadReader();
        $this->assertSame(
            'The file is not a valid .xlsx file',
            $this->fileError(fn () => $reader->read('plan.xlsx', 'not a zip'))
        );
        $this->assertSame('Upload a .xlsx or .csv file', $this->fileError(fn () => $reader->read('plan.ods', 'x')));
        $this->assertSame(
            'A file can have at most 2000 rows',
            $this->fileError(fn () => $reader->read('plan.xlsx', $this->xlsx(
                array_merge([['Employee Id', 'Weekdays']], array_fill(0, 2001, ['E1', 'Mon']))
            )))
        );
    }

    public function testRefusesAZipBomb(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'wfo-test-');
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::OVERWRITE);
        $zip->addFromString('xl/worksheets/sheet1.xml', str_repeat(' ', ScheduleUploadReader::MAX_XLSX_UNPACKED_BYTES + 1));
        $zip->close();
        $content = file_get_contents($path);
        unlink($path);
        $this->assertLessThan(1024 * 1024, strlen($content));
        $this->assertSame(
            'The file is too large once unpacked',
            $this->fileError(fn () => (new ScheduleUploadReader())->read('plan.xlsx', $content))
        );
    }

    /**
     * The template's Day 1, Day 2 ... dropdowns, combined into the row's weekdays
     */
    public function testDayColumnsAreCombined(): void
    {
        $rows = (new ScheduleUploadReader())->readCsv(
            "Employee Id,Name,Day 1,Day 2,Day 3\nE1,Ann,Tuesday,Thursday,\nE2,Bo,Monday,,Friday\nE3,Cy,,,\n"
        );
        $this->assertSame('Tuesday,Thursday', $rows[2]['weekdays']);
        $this->assertSame('Monday,Friday', $rows[3]['weekdays']);
        $this->assertSame('', $rows[4]['weekdays']);
        $this->assertSame(['employeeId', 'weekdays'], array_keys($rows[2]));
    }

    public function testWeekdaysOrDayColumnsNotBoth(): void
    {
        $reader = new ScheduleUploadReader();
        $this->assertSame(
            'Use either the Weekdays column or the Day 1, Day 2 ... columns, not both',
            $this->fileError(fn () => $reader->readCsv("Employee Id,Weekdays,Day 1\nE1,Mon,Tue\n"))
        );
        $this->assertSame(
            "Duplicate column 'day 1'",
            $this->fileError(fn () => $reader->readCsv("Employee Id,Day 1,Day 1\nE1,Mon,Tue\n"))
        );
        $this->assertSame(
            "The 'Weekdays' (or 'Day 1', 'Day 2' ...) columns are missing",
            $this->fileError(fn () => $reader->readCsv("Employee Id,Name\nE1,Ann\n"))
        );
    }
}
