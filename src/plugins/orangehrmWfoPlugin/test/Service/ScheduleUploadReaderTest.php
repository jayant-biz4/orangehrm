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
            "\xEF\xBB\xBF effective FROM ,Employee Id\r\n2026-12-21,E1\r\n,\r\n\r\n01-01-2027,E2\r\n"
        );
        $this->assertEquals([2, 5], array_keys($rows));
        $this->assertSame('E1', $rows[2]['employeeId']);
        $this->assertSame('2026-12-21', $rows[2]['effectiveFrom']);
        $this->assertSame('', $rows[2]['policy']);
    }

    public function testReadsWindows1252(): void
    {
        $rows = (new ScheduleUploadReader())->readCsv("Employee Id,Client\nE1,Caf\xE9\n");
        $this->assertSame('Café', $rows[2]['client']);
    }

    public function testRefusesFilesItCanNotRead(): void
    {
        $reader = new ScheduleUploadReader();
        $this->assertSame('The file is empty', $this->fileError(fn () => $reader->readCsv('')));
        $this->assertSame(
            "Unknown column 'name'. Use the template's columns",
            $this->fileError(fn () => $reader->readCsv("Employee Id,Name\nE1,A\n"))
        );
        $this->assertSame(
            "The 'Employee Id' column is missing",
            $this->fileError(fn () => $reader->readCsv("Policy\nA\n"))
        );
        $this->assertSame('The file has no rows', $this->fileError(fn () => $reader->readCsv("Employee Id\n\n")));
        $this->assertSame(
            'A file can have at most 2000 rows',
            $this->fileError(fn () => $reader->readCsv("Employee Id\n" . str_repeat("E1\n", 2001)))
        );
    }

    public function testParsesDates(): void
    {
        $reader = new ScheduleUploadReader();
        foreach (['2026-12-21', '21-12-2026', '21/12/2026', '46377', '46377.0'] as $text) {
            $this->assertSame('2026-12-21', $reader->parseDate($text)->format('Y-m-d'), $text);
        }
        foreach (['2026-02-30', '12/21/2026', 'tomorrow', '0', ''] as $text) {
            $this->assertNull($reader->parseDate($text), $text);
        }
    }

    public function testParsesWeekdays(): void
    {
        $reader = new ScheduleUploadReader();
        $this->assertSame(['Tue', 'Thu'], $reader->parseWeekdays('Tue,Thu'));
        $this->assertSame(['Mon', 'Wed'], $reader->parseWeekdays(' monday; WED /mon '));
        $this->assertNull($reader->parseWeekdays('Tue, Funday'));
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
            ['Employee Id', 'Weekdays', 'Effective from', 'Client'],
            [1250, 'Tue,Thu', 46377, null],
            [],
            ['E2', 'Mon', '21-12-2026', '=CONCAT("Ac","me")'],
        ]);
        $rows = (new ScheduleUploadReader())->read('plan.XLSX', $content);
        $this->assertEquals([2, 4], array_keys($rows));
        $this->assertSame('1250', $rows[2]['employeeId']);
        $this->assertSame('46377', $rows[2]['effectiveFrom']);
        $this->assertSame('2026-12-21', (new ScheduleUploadReader())->parseDate($rows[2]['effectiveFrom'])->format('Y-m-d'));
        $this->assertSame('21-12-2026', $rows[4]['effectiveFrom']);
        // A formula gives the value saved in the file
        $this->assertSame('Acme', $rows[4]['client']);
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
                array_merge([['Employee Id']], array_fill(0, 2001, ['E1']))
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
}
