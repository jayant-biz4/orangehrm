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

use OrangeHRM\Wfo\Dao\WfoComplianceDao;
use OrangeHRM\Wfo\Dto\WfoComplianceReportSearchFilterParams;

/**
 * Fork patch (WFO): the compliance report and its drill-down (FR-9.1–9.6, plan ruling 6), from stored day rows
 * only: no live overlay. Required = expected − excused; compliance % = min(100, (attended + made up) ÷ required),
 * one decimal, null ("–") when required is 0.
 */
class ComplianceReportService
{
    private ?WfoComplianceDao $wfoComplianceDao = null;

    public function getWfoComplianceDao(): WfoComplianceDao
    {
        return $this->wfoComplianceDao ??= new WfoComplianceDao();
    }

    /**
     * @return list<array{empNumber: int, employeeId: ?string, name: string, terminationId: ?int, policy: string,
     *     required: int, attended: int, excused: int, madeUp: int, open: int, violations: int,
     *     missedWithoutApproval: int, compliance: ?float}>
     */
    public function getReportRows(WfoComplianceReportSearchFilterParams $filterParams): array
    {
        return array_map(function (array $row) {
            $required = $row['expected'] - $row['excused'];
            return [
                'empNumber' => $row['empNumber'],
                'employeeId' => $row['employeeId'],
                'name' => $row['name'],
                'terminationId' => $row['terminationId'],
                'policy' => $row['policy'],
                'required' => $required,
                'attended' => $row['attended'],
                'excused' => $row['excused'],
                'madeUp' => $row['madeUp'],
                'open' => $row['open'],
                'violations' => $row['violations'],
                'missedWithoutApproval' => $row['missedWithoutApproval'],
                'compliance' => $required > 0
                    ? min(100.0, round(100 * ($row['attended'] + $row['madeUp']) / $required, 1))
                    : null,
            ];
        }, $this->getWfoComplianceDao()->getSummaryRows($filterParams));
    }

    public function getReportCount(WfoComplianceReportSearchFilterParams $filterParams): int
    {
        return $this->getWfoComplianceDao()->getSummaryCount($filterParams);
    }

    /**
     * The drill-down: the filter's employee's rows, paged by the filter
     * @return array[] see WfoComplianceDao::getDayRows
     */
    public function getEmployeeDays(WfoComplianceReportSearchFilterParams $filterParams): array
    {
        return $this->getWfoComplianceDao()->getDayRows(
            $filterParams,
            [$filterParams->getEmpNumber()],
            $filterParams->getLimit(),
            $filterParams->getOffset()
        );
    }

    public function countEmployeeDays(WfoComplianceReportSearchFilterParams $filterParams): int
    {
        return $this->getWfoComplianceDao()->getDayCount($filterParams, [$filterParams->getEmpNumber()]);
    }

    /**
     * The day-by-day export: the rows of every employee in the report (all pages), under the same filters
     * @return array[] see WfoComplianceDao::getDayRows
     */
    public function getDetailRows(WfoComplianceReportSearchFilterParams $filterParams): array
    {
        $summary = clone $filterParams;
        $summary->setLimit(0);
        $summary->setOffset(0);
        $empNumbers = array_column($this->getWfoComplianceDao()->getSummaryRows($summary), 'empNumber');
        return $this->getWfoComplianceDao()->getDayRows($filterParams, $empNumbers);
    }
}
