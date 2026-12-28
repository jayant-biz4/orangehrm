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

namespace OrangeHRM\Wfo\Controller\File;

use OrangeHRM\Core\Api\V2\Exception\InvalidParamException;
use OrangeHRM\Core\Api\V2\Request as ApiRequest;
use OrangeHRM\Core\Api\V2\Validator\Validator;
use OrangeHRM\Core\Controller\AbstractFileController;
use OrangeHRM\Core\Traits\Auth\AuthUserTrait;
use OrangeHRM\Framework\Http\Request;
use OrangeHRM\Framework\Http\Response;
use OrangeHRM\I18N\Traits\Service\I18NHelperTrait;
use OrangeHRM\Wfo\Api\WfoComplianceReportAPI;
use OrangeHRM\Wfo\Api\WfoDailyReportAPI;
use OrangeHRM\Wfo\Service\ComplianceReportService;
use OrangeHRM\Wfo\Service\CsvWriter;
use OrangeHRM\Wfo\Service\ReportService;
use OrangeHRM\Wfo\Traits\Service\WfoRoleResolverTrait;
use Symfony\Component\HttpFoundation\HeaderUtils;

/**
 * Fork patch (WFO)
 * /wfo/export/daily.csv, /wfo/export/compliance.csv and /wfo/export/compliance-days.csv (FR-9.6): every row
 * under the report's filters, unpaged, validated by the report API's rules (400 otherwise; 422 with a message for a
 * compliance range over 366 days, ruling E). File routes are not covered by API permissions, so WfoHr or WfoViewer
 * is checked here (T-R9); anyone else gets 403. Codes are shown as their WFO lang strings, else as the code
 * (ruling D).
 */
class WfoCsvExportController extends AbstractFileController
{
    use AuthUserTrait;
    use I18NHelperTrait;
    use WfoRoleResolverTrait;

    public const REPORT_DAILY = 'daily';
    public const REPORT_COMPLIANCE = 'compliance';
    public const REPORT_COMPLIANCE_DAYS = 'compliance-days';

    private ?ReportService $reportService = null;
    private ?ComplianceReportService $complianceReportService = null;
    private ?CsvWriter $csvWriter = null;

    public function getReportService(): ReportService
    {
        return $this->reportService ??= new ReportService();
    }

    public function getComplianceReportService(): ComplianceReportService
    {
        return $this->complianceReportService ??= new ComplianceReportService();
    }

    public function getCsvWriter(): CsvWriter
    {
        return $this->csvWriter ??= new CsvWriter();
    }

    public function handle(Request $request): Response
    {
        $response = $this->getResponse();
        if (!$this->canRead()) {
            $response->setStatusCode(Response::HTTP_FORBIDDEN);
            return $response;
        }
        $report = $request->attributes->get('report');
        $api = $report === self::REPORT_DAILY
            ? new WfoDailyReportAPI(new ApiRequest($request))
            : new WfoComplianceReportAPI(new ApiRequest($request));
        try {
            Validator::validate($request->query->all(), $api->getValidationRuleForGetAll());
        } catch (InvalidParamException $e) {
            $response->setStatusCode(Response::HTTP_BAD_REQUEST);
            return $response;
        }
        try {
            $filterParams = $api->getFilterParams();
        } catch (InvalidParamException $e) {
            $response->setStatusCode(Response::HTTP_UNPROCESSABLE_ENTITY);
            $response->headers->set('Content-Type', 'text/plain; charset=UTF-8');
            $response->setContent($e->getMessage());
            return $response;
        }
        $filterParams->setLimit(0);
        $filterParams->setOffset(0);

        if ($api instanceof WfoDailyReportAPI) {
            $fileName = 'wfo-daily-' . $filterParams->getDate() . '.csv';
            $content = $this->getDailyCsv($this->getReportService()->getDailyRows($filterParams));
        } else {
            $range = $filterParams->getFromDate() . '-' . $filterParams->getToDate();
            if ($report === self::REPORT_COMPLIANCE_DAYS) {
                $fileName = 'wfo-compliance-days-' . $range . '.csv';
                $content = $this->getDaysCsv($this->getComplianceReportService()->getDetailRows($filterParams));
            } else {
                $fileName = 'wfo-compliance-' . $range . '.csv';
                $content = $this->getComplianceCsv($this->getComplianceReportService()->getReportRows($filterParams));
            }
        }

        $response->headers->set('Content-Type', 'text/csv; charset=UTF-8');
        $response->headers->set('Content-Length', (string)strlen($content));
        $response->headers->set(
            'Content-Disposition',
            HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $fileName)
        );
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->setContent($content);
        return $response;
    }

    private function canRead(): bool
    {
        $userId = $this->getAuthUser()->getUserId();
        $resolver = $this->getWfoRoleResolver();
        return $userId !== null && ($resolver->isHr($userId) || $resolver->isViewer($userId));
    }

    /**
     * @param array[] $rows see ReportService::getDailyRows
     */
    private function getDailyCsv(array $rows): string
    {
        return $this->getCsvWriter()->write(
            ['Employee Id', 'Employee Name', 'Location', 'Sub Unit', 'Job Title', 'Policy', 'Expected', 'Status',
                'Status Reason', 'Device In', 'Device Out', 'Web Punch Only', 'Final', 'Correction',
                'Correction Reason'],
            array_map(fn (array $row) => [
                $row['employeeId'],
                $row['name'],
                $row['location'],
                $row['subunit'],
                $row['jobTitle'],
                $row['policy'],
                $this->label('expected_', $row['reason']),
                $this->label('status_', $row['status']),
                $this->label('day_reason_', $row['statusReason']),
                $row['deviceIn'],
                $row['deviceOut'],
                $this->yesNo($row['webPunchOnly']),
                $this->yesNo($row['final']),
                ...$this->correctionCells($row['correction']),
            ], $rows)
        );
    }

    /**
     * @param array[] $rows see ComplianceReportService::getReportRows
     */
    private function getComplianceCsv(array $rows): string
    {
        return $this->getCsvWriter()->write(
            ['Employee Id', 'Employee Name', 'Policy', 'Required', 'Attended', 'Excused', 'Made Up', 'Open',
                'Violations', 'Missed Without Approval', 'Compliance %'],
            array_map(fn (array $row) => [
                $row['employeeId'],
                $this->name($row),
                $row['policy'],
                $row['required'],
                $row['attended'],
                $row['excused'],
                $row['madeUp'],
                $row['open'],
                $row['violations'],
                $row['missedWithoutApproval'],
                $row['compliance'] ?? '–',
            ], $rows)
        );
    }

    /**
     * @param array[] $rows see WfoComplianceDao::getDayRows
     */
    private function getDaysCsv(array $rows): string
    {
        return $this->getCsvWriter()->write(
            ['Employee Id', 'Employee Name', 'Date', 'Location', 'Sub Unit', 'Job Title', 'Policy', 'Expected',
                'Status', 'Status Reason', 'Device In', 'Device Out', 'Web Punch Only', 'Make-up Day', 'Make-up For',
                'Window End', 'Missed Without Approval', 'Correction', 'Correction Reason', 'Exception Status',
                'Exception Category', 'Exception Make-up Date'],
            array_map(fn (array $row) => [
                $row['employeeId'],
                $row['name'],
                $row['date'],
                $row['location'],
                $row['subunit'],
                $row['jobTitle'],
                $row['policy'],
                $this->label('expected_', $row['expected']),
                $this->label('status_', $row['status']),
                $this->label('day_reason_', $row['statusReason']),
                $row['deviceIn'],
                $row['deviceOut'],
                $this->yesNo($row['webPunchOnly']),
                $row['makeupDay'],
                $row['makeupFor'],
                $row['windowEnd'],
                $this->yesNo($row['flagNoApproval']),
                ...$this->correctionCells($row['correction']),
                $this->label('exception_status_', $row['exception']['status'] ?? null),
                $this->label('exception_category_', $row['exception']['category'] ?? null),
                $row['exception']['makeupDate'] ?? null,
            ], $rows)
        );
    }

    private function name(array $row): string
    {
        return $row['terminationId'] === null ? $row['name'] : $row['name'] . ' (Past Employee)';
    }

    /**
     * The lang string wfo.{prefix}{code in lower case}, or the code when there is none
     */
    private function label(string $prefix, ?string $code): ?string
    {
        if ($code === null) {
            return null;
        }
        $key = 'wfo.' . $prefix . strtolower($code);
        $label = $this->getI18NHelper()->trans($key);
        return $label === $key ? $code : $label;
    }

    private function yesNo(bool $value): string
    {
        return $value ? 'Yes' : 'No';
    }

    /**
     * @return array{0: ?string, 1: ?string} Present or Absent, and the reason
     */
    private function correctionCells(?array $correction): array
    {
        if ($correction === null) {
            return [null, null];
        }
        return [$correction['present'] ? 'Present' : 'Absent', $correction['reason']];
    }
}
