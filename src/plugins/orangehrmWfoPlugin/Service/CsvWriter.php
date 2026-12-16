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

/**
 * Fork patch (WFO): CSV exports (T-R28). UTF-8 with a BOM so spreadsheets read it as UTF-8, every cell quoted,
 * CRLF line ends, and a cell starting with = + - @ TAB or CR prefixed with ' so it is not run as a formula.
 */
class CsvWriter
{
    public const BOM = "\xEF\xBB\xBF";
    private const FORMULA_STARTS = ['=', '+', '-', '@', "\t", "\r"];

    /**
     * @param array<string|int|float|null> $header
     * @param iterable<array<string|int|float|null>> $rows
     */
    public function write(array $header, iterable $rows): string
    {
        $csv = self::BOM . $this->line($header);
        foreach ($rows as $row) {
            $csv .= $this->line($row);
        }
        return $csv;
    }

    private function line(array $cells): string
    {
        return implode(',', array_map(fn ($cell) => $this->cell((string)$cell), $cells)) . "\r\n";
    }

    private function cell(string $value): string
    {
        if ($value !== '' && in_array($value[0], self::FORMULA_STARTS, true)) {
            $value = "'" . $value;
        }
        return '"' . str_replace('"', '""', $value) . '"';
    }
}
