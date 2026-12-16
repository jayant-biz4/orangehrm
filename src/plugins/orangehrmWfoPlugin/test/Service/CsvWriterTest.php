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

use OrangeHRM\Tests\Util\TestCase;
use OrangeHRM\Wfo\Service\CsvWriter;

/**
 * T-R28
 * @group Wfo
 * @group Service
 */
class CsvWriterTest extends TestCase
{
    public function testBomQuotingAndLineEnds(): void
    {
        $csv = (new CsvWriter())->write(['Name', 'Note'], [['Asha "A" Two', "two\nlines, here"], [12, null], [12.5, '–']]);
        $this->assertSame(
            "\xEF\xBB\xBF" . '"Name","Note"' . "\r\n"
            . '"Asha ""A"" Two","two' . "\n" . 'lines, here"' . "\r\n"
            . '"12",""' . "\r\n"
            . '"12.5","–"' . "\r\n",
            $csv
        );
    }

    /**
     * Review Focus 5: formula injection
     */
    public function testCellsThatStartAFormulaArePrefixed(): void
    {
        $csv = (new CsvWriter())->write(
            ['=cmd'],
            [['=cmd|\' /C calc\'!A0'], ['+1'], ['-1'], ['@SUM(A1)'], ["\tx"], ["\rx"], ['a=b'], [' =x']]
        );
        $lines = explode("\r\n", substr($csv, 3));
        $this->assertSame([
            '"\'=cmd"',
            '"\'=cmd|\' /C calc\'!A0"',
            '"\'+1"',
            '"\'-1"',
            '"\'@SUM(A1)"',
            "\"'\tx\"",
            "\"'\rx\"",
            '"a=b"',
            '" =x"',
            '',
        ], $lines);
    }
}
