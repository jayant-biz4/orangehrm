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

/**
 * Fork patch (WFO)
 *
 * Reads a client postings upload (.xlsx first sheet or .csv; the schedule upload's file reading and limits).
 * Columns by header, any order, case ignored: Employee Id, Client, From, To, and optionally Note; Name is read and
 * ignored. Dates are checked by the caller, with parseDate().
 */
class PostingUploadReader
{
    public const COLUMN_EMPLOYEE_ID = 'employeeId';
    public const COLUMN_CLIENT = 'clientName';
    public const COLUMN_FROM = 'fromDate';
    public const COLUMN_TO = 'toDate';
    public const COLUMN_NOTE = 'note';

    /** Header => column; all required but Note */
    public const HEADERS = [
        'Employee Id' => self::COLUMN_EMPLOYEE_ID,
        'Client' => self::COLUMN_CLIENT,
        'From' => self::COLUMN_FROM,
        'To' => self::COLUMN_TO,
        'Note' => self::COLUMN_NOTE,
    ];
    public const OPTIONAL_HEADERS = ['Note'];
    public const INFORMATIONAL_HEADERS = ['Name'];

    /** Excel's day 0, for date cells that arrive as serial numbers */
    private const EXCEL_EPOCH = '1899-12-30';

    private ?ScheduleUploadReader $fileReader = null;

    public function getFileReader(): ScheduleUploadReader
    {
        return $this->fileReader ??= new ScheduleUploadReader();
    }

    /**
     * @return array<int, array<string, string>> rows by their line in the file (the header is line 1), each with
     *     every column (Note '' when absent); blank rows are left out
     * @throws InvalidParamException for a file that can't be read as a whole (key 'file')
     */
    public function read(string $fileName, string $content): array
    {
        $lines = $this->getFileReader()->readLines($fileName, $content);
        $header = array_shift($lines);
        if ($header === null) {
            throw $this->invalidFile('The file is empty');
        }
        $headers = array_change_key_case(self::HEADERS);
        $informational = array_map('strtolower', self::INFORMATIONAL_HEADERS);
        $columns = [];
        foreach ($header as $index => $name) {
            $name = strtolower(trim((string)$name));
            if ($name === '' || in_array($name, $informational, true)) {
                continue;
            }
            if (!isset($headers[$name])) {
                throw $this->invalidFile("Unknown column '$name'. Use the template's columns");
            }
            $columns[$index] = $headers[$name];
        }
        foreach (self::HEADERS as $title => $column) {
            if (!in_array($title, self::OPTIONAL_HEADERS, true) && !in_array($column, $columns, true)) {
                throw $this->invalidFile("The '$title' column is missing");
            }
        }
        if (count($lines) > ScheduleUploadReader::MAX_ROWS) {
            throw $this->invalidFile('A file can have at most ' . ScheduleUploadReader::MAX_ROWS . ' rows');
        }

        $rows = [];
        foreach ($lines as $i => $cells) {
            $row = array_fill_keys(self::HEADERS, '');
            foreach ($columns as $index => $column) {
                $row[$column] = mb_substr(
                    trim((string)($cells[$index] ?? '')),
                    0,
                    ScheduleUploadReader::MAX_CELL_LENGTH
                );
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
     * yyyy-mm-dd, dd-mm-yyyy, dd/mm/yyyy (day and month may have one digit), or an Excel date serial number
     * @return string|null Y-m-d, or null when not a valid date
     */
    public function parseDate(string $text): ?string
    {
        $text = trim($text);
        if (preg_match('/^\d{5}$/', $text) === 1) {
            // Excel date cells: days since 1899-12-30 (5 digits covers 1927 to 2173)
            return (new DateTime(self::EXCEL_EPOCH))->modify('+' . $text . ' days')->format('Y-m-d');
        }
        if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/', $text, $m) === 1) {
            [, $year, $month, $day] = $m;
        } elseif (preg_match('#^(\d{1,2})[-/](\d{1,2})[-/](\d{4})$#', $text, $m) === 1) {
            [, $day, $month, $year] = $m;
        } else {
            return null;
        }
        if (!checkdate((int)$month, (int)$day, (int)$year)) {
            return null;
        }
        return sprintf('%04d-%02d-%02d', $year, $month, $day);
    }

    private function invalidFile(string $message): InvalidParamException
    {
        return new InvalidParamException(['file' => new InvalidArgumentException($message)]);
    }
}
