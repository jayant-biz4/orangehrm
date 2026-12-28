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
use OrangeHRM\Wfo\Service\PostingUploadReader;
use PHPUnit\Framework\TestCase;

/**
 * Fork patch (WFO)
 * @group Wfo
 * @group Service
 */
class PostingUploadReaderTest extends TestCase
{
    private function csv(string $text): array
    {
        return (new PostingUploadReader())->read('postings.csv', $text);
    }

    private function assertInvalidFile(string $text, string $message): void
    {
        try {
            $this->csv($text);
            $this->fail('InvalidParamException expected');
        } catch (InvalidParamException $e) {
            $this->assertStringContainsString($message, $e->getErrorBag()['file']->getMessage());
        }
    }

    public function testReadsColumnsByHeaderInAnyOrderAndIgnoresName(): void
    {
        $rows = $this->csv("Client,Name,employee id,To,From,Note\nAcme, Asha Rao ,E1,2027-01-31,2027-01-04,Onsite\n,,,,,\nGlobex,,E2,31/03/2027,01-02-2027,\n");
        $this->assertSame([
            2 => ['employeeId' => 'E1', 'clientName' => 'Acme', 'fromDate' => '2027-01-04', 'toDate' => '2027-01-31', 'note' => 'Onsite'],
            4 => ['employeeId' => 'E2', 'clientName' => 'Globex', 'fromDate' => '01-02-2027', 'toDate' => '31/03/2027', 'note' => ''],
        ], $rows);
    }

    public function testNoteIsOptionalButOtherColumnsAreRequired(): void
    {
        $this->assertCount(1, $this->csv("Employee Id,Client,From,To\nE1,Acme,2027-01-04,2027-01-31\n"));
        $this->assertInvalidFile("Employee Id,Client,From\nE1,Acme,2027-01-04\n", "The 'To' column is missing");
        $this->assertInvalidFile("Employee Id,Client,From,To,Weekdays\nE1,Acme,2027-01-04,2027-01-31,Mon\n", "Unknown column 'weekdays'");
        $this->assertInvalidFile("Employee Id,Client,From,To\n", 'The file has no rows');
    }

    public function testALongNoteIsKeptWholeSoItCanBeReported(): void
    {
        $note = str_repeat('n', 400);
        $rows = $this->csv("Employee Id,Client,From,To,Note\nE1,Acme,2027-01-04,2027-01-31,$note\n");
        // One past the limit, so the check reports it
        $this->assertSame(256, mb_strlen($rows[2]['note']));
    }

    public function testParseDate(): void
    {
        $reader = new PostingUploadReader();
        $this->assertSame('2027-01-04', $reader->parseDate('2027-01-04'));
        $this->assertSame('2027-01-04', $reader->parseDate('04-01-2027'));
        $this->assertSame('2027-01-04', $reader->parseDate('4/1/2027'));
        // An Excel date cell arrives as its serial number
        $this->assertSame('2027-01-04', $reader->parseDate('46391'));
        $this->assertNull($reader->parseDate('2027-02-30'));
        $this->assertNull($reader->parseDate('31/31/2027'));
        $this->assertNull($reader->parseDate('next monday'));
        $this->assertNull($reader->parseDate('12'));
        $this->assertNull($reader->parseDate(''));
        // Review: outside 2000-2100 is a typo, not a date
        $this->assertNull($reader->parseDate('10234'));
        $this->assertNull($reader->parseDate('1900-01-01'));
        $this->assertNull($reader->parseDate('01-01-2101'));
    }
}
