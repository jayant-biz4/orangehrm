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
 * Reads a schedule upload file into rows of cell text keyed by column, and turns cell text into weekdays
 */
class ScheduleUploadReader
{
    public const COLUMN_EMPLOYEE_ID = 'employeeId';
    public const COLUMN_WEEKDAYS = 'weekdays';

    /**
     * The required columns: template header => column, in template order
     */
    public const HEADERS = [
        'Employee Id' => self::COLUMN_EMPLOYEE_ID,
        'Weekdays' => self::COLUMN_WEEKDAYS,
    ];
    /**
     * Written by the template for the reader's eyes; accepted in a file and ignored
     */
    public const INFORMATIONAL_HEADERS = [
        'Name', 'Location', 'Sub-unit', 'Job title', 'Policy', 'Office days needed', 'Current office days',
    ];
    /** The template's per-day dropdown columns: 'Day 1' ... 'Day 7', instead of Weekdays */
    public const DAY_HEADER_PREFIX = 'Day ';
    public const MAX_DAY_COLUMNS = 7;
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

    /**
     * Reads a .csv or .xlsx file, by its name's extension
     * @return array<int, array<string, string>> see readCsv()
     * @throws InvalidParamException
     */
    public function read(string $fileName, string $content): array
    {
        return $this->toRows($this->readLines($fileName, $content));
    }

    /**
     * The file's lines as cell texts, the header line first (also used by the client postings upload)
     * @return array<int, array<int, string|null>>
     * @throws InvalidParamException
     */
    public function readLines(string $fileName, string $content): array
    {
        $extension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
        if ($extension === self::EXTENSION_XLSX) {
            return $this->readXlsxLines($content);
        }
        if ($extension === self::EXTENSION_CSV) {
            return $this->readCsvLines($content);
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
        return $this->toRows($this->readXlsxLines($content));
    }

    /**
     * @return array<int, array<int, string>>
     * @throws InvalidParamException
     */
    private function readXlsxLines(string $content): array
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
            return $lines;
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
        return $this->toRows($this->readCsvLines($content));
    }

    /**
     * @return array<int, array<int, string|null>>
     */
    private function readCsvLines(string $content): array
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
        return $lines;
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
        $informational = array_map('strtolower', self::INFORMATIONAL_HEADERS);
        $columns = [];
        $dayColumns = [];
        foreach ($header as $index => $name) {
            $name = strtolower(trim((string)$name));
            if ($name === '' || in_array($name, $informational, true)) {
                continue;
            }
            if (preg_match('/^day ([1-' . self::MAX_DAY_COLUMNS . '])$/', $name, $match) === 1) {
                if (isset($dayColumns[(int)$match[1]])) {
                    throw $this->invalidFile("Duplicate column '$name'");
                }
                $dayColumns[(int)$match[1]] = $index;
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
        $hasWeekdays = in_array(self::COLUMN_WEEKDAYS, $columns, true);
        if ($hasWeekdays && $dayColumns !== []) {
            throw $this->invalidFile('Use either the Weekdays column or the Day 1, Day 2 ... columns, not both');
        }
        if (!$hasWeekdays && $dayColumns === []) {
            throw $this->invalidFile("The 'Weekdays' (or 'Day 1', 'Day 2' ...) columns are missing");
        }
        ksort($dayColumns);
        if (count($lines) > self::MAX_ROWS) {
            throw $this->invalidFile('A file can have at most ' . self::MAX_ROWS . ' rows');
        }

        $rows = [];
        foreach ($lines as $i => $cells) {
            $row = array_fill_keys(self::HEADERS, '');
            foreach ($columns as $index => $column) {
                $row[$column] = mb_substr(trim((string)($cells[$index] ?? '')), 0, self::MAX_CELL_LENGTH);
            }
            if ($dayColumns !== []) {
                $days = array_filter(
                    array_map(fn (int $index) => trim((string)($cells[$index] ?? '')), $dayColumns),
                    fn (string $day) => $day !== ''
                );
                $row[self::COLUMN_WEEKDAYS] = mb_substr(implode(',', $days), 0, self::MAX_CELL_LENGTH);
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
     * @param array<int, array<string, string>> $rows as read, by line
     * @return int[] the lines whose Employee Id is also on another line (ignoring case)
     */
    public function duplicateLines(array $rows): array
    {
        $lines = [];
        foreach ($rows as $line => $row) {
            $id = mb_strtolower($row[self::COLUMN_EMPLOYEE_ID]);
            if ($id !== '') {
                $lines[$id][] = $line;
            }
        }
        $duplicates = [];
        foreach ($lines as $sameId) {
            if (count($sameId) > 1) {
                $duplicates = array_merge($duplicates, $sameId);
            }
        }
        return $duplicates;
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
