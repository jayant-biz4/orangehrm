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

namespace OrangeHRM\Tests\Wfo\Controller;

use OrangeHRM\Entity\WfoCorrection;
use OrangeHRM\Entity\WfoException;
use OrangeHRM\Framework\Http\Request;
use OrangeHRM\Framework\Http\Response;
use OrangeHRM\Tests\Util\KernelTestCase;
use OrangeHRM\Tests\Util\TestDataService;
use OrangeHRM\Tests\Wfo\Service\AttachmentServiceTest;
use OrangeHRM\Tests\Wfo\Service\ComplianceReportServiceTest;
use OrangeHRM\Tests\Wfo\Service\EvaluationServiceTest;
use OrangeHRM\Wfo\Authorization\WfoRoleResolver;
use OrangeHRM\Wfo\Controller\File\WfoCsvExportController;

/**
 * /wfo/export/{daily,compliance,compliance-days}.csv (fixture WfoEvaluation.yaml, rows from
 * ComplianceReportServiceTest::insertStatuses). Employee 2's first name is "=cmd" (Review Focus 5).
 * @group Wfo
 * @group Controller
 */
class WfoCsvExportControllerTest extends KernelTestCase
{
    private const RANGE = ['fromDate' => ComplianceReportServiceTest::FROM, 'toDate' => ComplianceReportServiceTest::TO];

    protected function setUp(): void
    {
        $connection = $this->getEntityManager()->getConnection();
        EvaluationServiceTest::populate($connection);
        ComplianceReportServiceTest::insertStatuses($this);
        $connection->update('hs_hr_employee', ['emp_firstname' => '=cmd'], ['emp_number' => 2]);
    }

    protected function tearDown(): void
    {
        EvaluationServiceTest::cleanUp($this->getEntityManager()->getConnection());
        TestDataService::truncateSpecificTables([WfoCorrection::class, WfoException::class]);
        parent::tearDown();
    }

    private function get(string $report, array $query): Response
    {
        return (new WfoCsvExportController())->handle(new Request($query, [], ['report' => $report]));
    }

    /**
     * @return string[][] the cells, without the BOM
     */
    private function cells(Response $response): array
    {
        $content = (string)$response->getContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $content);
        $lines = array_filter(explode("\r\n", substr($content, 3)), fn (string $line) => $line !== '');
        return array_values(array_map(fn (string $line) => str_getcsv($line), $lines));
    }

    public function testEssAndUsersWithoutAWfoRoleGetForbidden(): void
    {
        foreach ([[3, 91], [null, 90], [3, null]] as [$empNumber, $userId]) {
            AttachmentServiceTest::actAs($this, $empNumber, $userId);
            foreach (['daily' => ['date' => '2027-01-05'], 'compliance' => self::RANGE, 'compliance-days' => self::RANGE] as $report => $query) {
                $response = $this->get($report, $query);
                $this->assertSame(403, $response->getStatusCode(), $report);
                $this->assertSame('', (string)$response->getContent());
            }
        }
    }

    public function testComplianceSummary(): void
    {
        AttachmentServiceTest::actAs($this, 6, 90, [WfoRoleResolver::ROLE_VIEWER]);
        $response = $this->get('compliance', self::RANGE);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('text/csv; charset=UTF-8', $response->headers->get('Content-Type'));
        $this->assertSame(
            "attachment; filename=wfo-compliance-2027-01-04-2027-01-17.csv",
            $response->headers->get('Content-Disposition')
        );
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', $response->headers->get('Cache-Control'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertSame([
            ['Employee Id', 'Employee Name', 'Policy', 'Required', 'Attended', 'Excused', 'Made Up', 'Open',
                'Violations', 'Missed Without Approval', 'Compliance %'],
            ['E003', 'Cid Absent', 'Standard', '0', '0', '1', '0', '0', '0', '0', '–'],
            // Review Focus 5
            ['E002', "'=cmd Present", 'Standard', '4', '0', '0', '1', '1', '1', '2', '25'],
            ['E001', 'Asha Two', 'Standard', '2', '2', '2', '0', '0', '0', '0', '100'],
        ], $this->cells($response));

        $only = $this->cells($this->get('compliance', self::RANGE + ['onlyWithViolations' => 'true']));
        $this->assertSame(["'=cmd Present"], array_column(array_slice($only, 1), 1));
    }

    public function testComplianceDays(): void
    {
        AttachmentServiceTest::actAs($this, 6, 90, [WfoRoleResolver::ROLE_HR]);
        $rows = $this->cells($this->get('compliance-days', self::RANGE + ['empNumber' => '2']));
        $this->assertSame(
            ['Employee Id', 'Employee Name', 'Date', 'Location', 'Sub Unit', 'Job Title', 'Policy', 'Expected',
                'Status', 'Status Reason', 'Device In', 'Device Out', 'Web Punch Only', 'Make-up Day', 'Make-up For',
                'Window End', 'Missed Without Approval', 'Correction', 'Correction Reason', 'Exception Status',
                'Exception Category', 'Exception Make-up Date'],
            $rows[0]
        );
        $this->assertSame(
            ['2027-01-05', '2027-01-07', '2027-01-11', '2027-01-12', '2027-01-13', '2027-01-14'],
            array_column(array_slice($rows, 1), 2)
        );
        $this->assertSame(
            ['E002', "'=cmd Present", '2027-01-05', '', '', '', 'Standard', 'SCHEDULED', 'MADE_UP', '', '', '',
                'No', '2027-01-11', '', '', 'Yes', '', '', '', '', ''],
            $rows[1]
        );
        $this->assertCount(12, $this->cells($this->get('compliance-days', self::RANGE)));
    }

    public function testDaily(): void
    {
        AttachmentServiceTest::actAs($this, 6, 90, [WfoRoleResolver::ROLE_HR]);
        $response = $this->get('daily', ['date' => '2027-01-05', 'status' => 'MADE_UP']);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(
            'attachment; filename=wfo-daily-2027-01-05.csv',
            $response->headers->get('Content-Disposition')
        );
        $rows = $this->cells($response);
        $this->assertSame(
            ['Employee Id', 'Employee Name', 'Location', 'Sub Unit', 'Job Title', 'Policy', 'Expected', 'Status',
                'Status Reason', 'Device In', 'Device Out', 'Web Punch Only', 'Final', 'Correction',
                'Correction Reason'],
            $rows[0]
        );
        $this->assertSame(
            [['E002', "'=cmd Present", '', '', '', 'Standard', 'SCHEDULED', 'MADE_UP', '', '', '', 'No', 'Yes', '', '']],
            array_slice($rows, 1)
        );
        $this->assertCount(4, $this->cells($this->get('daily', ['date' => '2027-01-05'])));
    }

    public function testInvalidParamsAreBadRequests(): void
    {
        AttachmentServiceTest::actAs($this, 6, 90, [WfoRoleResolver::ROLE_HR]);
        foreach ([
            ['daily', []],
            ['daily', ['date' => '2027-02-30']],
            ['daily', ['date' => '2027-01-05', 'tab' => 'all']],
            ['daily', ['date' => '2027-01-05', 'status' => 'GONE']],
            ['compliance', ['fromDate' => '2027-01-04']],
            ['compliance', ['fromDate' => '2027-01-10', 'toDate' => '2027-01-04']],
            ['compliance', self::RANGE + ['locationId' => 'x']],
            ['compliance', self::RANGE + ['subunitId' => '0']],
            ['compliance-days', self::RANGE + ['empNumber' => '-2']],
            ['compliance', self::RANGE + ['onlyWithViolations' => 'maybe']],
        ] as [$report, $query]) {
            $this->assertSame(400, $this->get($report, $query)->getStatusCode(), json_encode([$report, $query]));
        }
    }
}
