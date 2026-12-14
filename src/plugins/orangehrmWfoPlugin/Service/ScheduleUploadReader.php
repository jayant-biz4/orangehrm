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

namespace OrangeHRM\Wfo\Service;

use DateTime;
use InvalidArgumentException;
use OrangeHRM\Core\Api\V2\Exception\InvalidParamException;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use PhpOffice\PhpSpreadsheet\RichText\RichText;
use Throwable;
use ZipArchive;

/**
 * Fork patch (WFO)
 * Reads a schedule upload file into rows of cell text keyed by column, and turns cell text into dates and weekdays
 */
class ScheduleUploadReader
{
    public const COLUMN_EMPLOYEE_ID = 'employeeId';
    public const COLUMN_POLICY = 'policy';
    public const COLUMN_WEEKDAYS = 'weekdays';
    public const COLUMN_CLIENT = 'client';
    public const COLUMN_CLIENT_FROM = 'clientFrom';
    public const COLUMN_CLIENT_TO = 'clientTo';
    public const COLUMN_EFFECTIVE_FROM = 'effectiveFrom';

    /**
     * Template header => column, in template order
     */
    public const HEADERS = [
        'Employee Id' => self::COLUMN_EMPLOYEE_ID,
        'Policy' => self::COLUMN_POLICY,
        'Weekdays' => self::COLUMN_WEEKDAYS,
        'Client' => self::COLUMN_CLIENT,
        'Client from' => self::COLUMN_CLIENT_FROM,
        'Client to' => self::COLUMN_CLIENT_TO,
        'Effective from' => self::COLUMN_EFFECTIVE_FROM,
    ];
    public const MAX_ROWS = 2000;
    // Zip-bomb guard: the unpacked size of the sheets and shared strings
    public const MAX_XLSX_UNPACKED_BYTES = 20 * 1024 * 1024;
    public const EXTENSION_CSV = 'csv';
    public const EXTENSION_XLSX = 'xlsx';
    public const MAX_CELL_LENGTH = 255;

    private const WEEKDAYS = [
        'mon' => 'Mon', 'monday' => 'Mon',
        'tue' => 'Tue', 'tues' => 'Tue', 'tuesday' => 'Tue',
        'wed' => 'Wed', 'wednesday' => 'Wed',
        'thu' => 'Thu', 'thur' => 'Thu', 'thurs' => 'Thu', 'thursday' => 'Thu',
        'fri' => 'Fri', 'friday' => 'Fri',
        'sat' => 'Sat', 'saturday' => 'Sat',
        'sun' => 'Sun', 'sunday' => 'Sun',
    ];
    // Day 0 of Excel's date serial numbers (with its 1900 leap-year bug)
    private const EXCEL_EPOCH = '1899-12-30';

    /**
     * Reads a .csv or .xlsx file, by its name's extension
     * @return array<int, array<string, string>> see readCsv()
     * @throws InvalidParamException
     */
    public function read(string $fileName, string $content): array
    {
        $extension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
        if ($extension === self::EXTENSION_XLSX) {
            return $this->readXlsx($content);
        }
        if ($extension === self::EXTENSION_CSV) {
            return $this->readCsv($content);
        }
        throw $this->invalidFile('Upload a .xlsx or .csv file');
    }

    /**
     * The first sheet; formulas are not calculated (their value as last saved by Excel is used)
     * @return array<int, array<string, string>> see readCsv()
     * @throws InvalidParamException
     */
    public function readXlsx(string $content): array
    {
        WfoLibraries::load();
        $path = tempnam(sys_get_temp_dir(), 'wfo-upload-');
        try {
            file_put_contents($path, $content);
            $this->assertUnpackedSizeAllowed($path);
            $reader = new Xlsx();
            $reader->setReadDataOnly(true);
            $reader->setReadEmptyCells(false);
            $reader->setReadFilter(new class () implements IReadFilter {
                public function readCell(string $columnAddress, int $row, string $worksheetName = ''): bool
                {
                    // One row past the limit, so that too long a file is reported
                    return $row <= ScheduleUploadReader::MAX_ROWS + 2;
                }
            });
            try {
                $names = $reader->listWorksheetNames($path);
                $reader->setLoadSheetsOnly([$names[0]]);
                $sheet = $reader->load($path)->getSheet(0);
            } catch (Throwable $e) {
                throw $this->invalidFile('The file is not a valid .xlsx file');
            }

            $lines = [];
            $lastColumn = Coordinate::columnIndexFromString($sheet->getHighestDataColumn());
            $lastRow = min($sheet->getHighestDataRow(), self::MAX_ROWS + 2);
            for ($row = 1; $row <= $lastRow; $row++) {
                $cells = [];
                for ($column = 1; $column <= $lastColumn; $column++) {
                    $cells[] = $sheet->cellExists([$column, $row])
                        ? $this->cellText($sheet->getCell([$column, $row]))
                        : '';
                }
                $lines[] = $cells;
            }
            return $this->toRows($lines);
        } finally {
            @unlink($path);
        }
    }

    /**
     * @param \PhpOffice\PhpSpreadsheet\Cell\Cell $cell
     */
    private function cellText($cell): string
    {
        $value = $cell->isFormula() ? $cell->getOldCalculatedValue() : $cell->getValue();
        if ($value instanceof RichText) {
            return $value->getPlainText();
        }
        if (is_float($value) && floor($value) === $value && abs($value) < PHP_INT_MAX) {
            // 1250.0 => '1250'; dates arrive as serial numbers
            return (string)(int)$value;
        }
        if (is_bool($value)) {
            return $value ? 'TRUE' : 'FALSE';
        }
        return (string)$value;
    }

    /**
     * @throws InvalidParamException
     */
    private function assertUnpackedSizeAllowed(string $path): void
    {
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) {
            throw $this->invalidFile('The file is not a valid .xlsx file');
        }
        try {
            $size = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                if (str_starts_with($stat['name'], 'xl/worksheets/') || $stat['name'] === 'xl/sharedStrings.xml') {
                    $size += $stat['size'];
                }
            }
        } finally {
            $zip->close();
        }
        if ($size > self::MAX_XLSX_UNPACKED_BYTES) {
            throw $this->invalidFile('The file is too large once unpacked');
        }
    }

    /**
     * @return array<int, array<string, string>> rows keyed by their line in the file (the header is line 1);
     *     blank rows are left out
     * @throws InvalidParamException for a file that can't be read as a whole
     */
    public function readCsv(string $content): array
    {
        if (str_starts_with($content, "\xEF\xBB\xBF")) {
            $content = substr($content, 3);
        } elseif (preg_match('//u', $content) !== 1) {
            // Not UTF-8: Excel on Windows saves CSV in Windows-1252
            $content = (string)iconv('Windows-1252', 'UTF-8//IGNORE', $content);
        }
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, $content);
        rewind($handle);
        $lines = [];
        while (($cells = fgetcsv($handle, null, ',', '"', '')) !== false) {
            $lines[] = $cells;
            if (count($lines) > self::MAX_ROWS + 1) {
                break;
            }
        }
        fclose($handle);
        return $this->toRows($lines);
    }

    /**
     * @param array<int, array<int, string|null>> $lines the header line first
     * @return array<int, array<string, string>>
     * @throws InvalidParamException
     */
    public function toRows(array $lines): array
    {
        $header = array_shift($lines);
        if ($header === null) {
            throw $this->invalidFile('The file is empty');
        }
        $headers = array_change_key_case(self::HEADERS);
        $columns = [];
        foreach ($header as $index => $name) {
            $name = strtolower(trim((string)$name));
            if ($name === '') {
                continue;
            }
            if (!isset($headers[$name])) {
                throw $this->invalidFile("Unknown column '$name'. Use the template's columns");
            }
            $columns[$index] = $headers[$name];
        }
        if (!in_array(self::COLUMN_EMPLOYEE_ID, $columns, true)) {
            throw $this->invalidFile("The 'Employee Id' column is missing");
        }
        if (count($lines) > self::MAX_ROWS) {
            throw $this->invalidFile('A file can have at most ' . self::MAX_ROWS . ' rows');
        }

        $rows = [];
        foreach ($lines as $i => $cells) {
            $row = array_fill_keys(self::HEADERS, '');
            foreach ($columns as $index => $column) {
                $row[$column] = mb_substr(trim((string)($cells[$index] ?? '')), 0, self::MAX_CELL_LENGTH);
            }
            if (implode('', $row) !== '') {
                $rows[$i + 2] = $row;
            }
        }
        if ($rows === []) {
            throw $this->invalidFile('The file has no rows');
        }
        return $rows;
    }

    /**
     * YYYY-MM-DD, DD-MM-YYYY, DD/MM/YYYY or an Excel date serial number
     */
    public function parseDate(string $text): ?DateTime
    {
        if (preg_match('/^\d{1,6}(\.0+)?$/', $text) === 1) {
            $days = (int)$text;
            return $days > 0 && $days < 2958466 ? (new DateTime(self::EXCEL_EPOCH))->modify("+$days days") : null;
        }
        if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/', $text, $m) === 1) {
            [, $year, $month, $day] = $m;
        } elseif (preg_match('/^(\d{1,2})[-\/](\d{1,2})[-\/](\d{4})$/', $text, $m) === 1) {
            [, $day, $month, $year] = $m;
        } else {
            return null;
        }
        if (!checkdate((int)$month, (int)$day, (int)$year)) {
            return null;
        }
        return new DateTime(sprintf('%04d-%02d-%02d', $year, $month, $day));
    }

    /**
     * 'Tue, Thu', 'tue;thu' or 'Tuesday Thursday' => ['Tue', 'Thu']
     * @return string[]|null null when a name is not a weekday
     */
    public function parseWeekdays(string $text): ?array
    {
        $weekdays = [];
        foreach (preg_split('/[\s,;\/]+/', strtolower($text), -1, PREG_SPLIT_NO_EMPTY) as $name) {
            if (!isset(self::WEEKDAYS[$name])) {
                return null;
            }
            $weekdays[] = self::WEEKDAYS[$name];
        }
        return array_values(array_unique($weekdays));
    }

    private function invalidFile(string $message): InvalidParamException
    {
        return new InvalidParamException(['file' => new InvalidArgumentException($message)]);
    }
}
