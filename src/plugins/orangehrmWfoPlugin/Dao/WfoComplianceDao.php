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

namespace OrangeHRM\Wfo\Dao;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Query\QueryBuilder;
use OrangeHRM\Core\Dao\BaseDao;
use OrangeHRM\Entity\WfoDayResult;
use OrangeHRM\Entity\WfoException;
use OrangeHRM\Entity\WfoPolicyVersion;
use OrangeHRM\Wfo\Dto\WfoComplianceReportSearchFilterParams;

/**
 * Fork patch (WFO): the compliance report from stored day rows only (plan ruling 6). Location, sub-unit and job
 * title are each row's snapshots; the policy is the row's policy version's policy.
 */
class WfoComplianceDao extends BaseDao
{
    private const ATTENDED = [WfoDayResult::STATUS_ATTENDED, WfoDayResult::STATUS_ATTENDED_MANUAL];
    private const EXCUSED = [WfoDayResult::STATUS_EXCUSED, WfoDayResult::STATUS_EXCUSED_PENDING];
    /**
     * Ruling C: days nobody could judge (yet) are left out of every count
     */
    private const UNJUDGED = [WfoDayResult::STATUS_NOT_YET, WfoDayResult::STATUS_NOT_EVALUATED];
    private const MISSES = [WfoDayResult::STATUS_MISSED_OPEN, WfoDayResult::STATUS_MADE_UP, WfoDayResult::STATUS_VIOLATION];

    /**
     * One row per employee with days expected under a FIXED version in the range, sorted by last name, first name,
     * and paged (a limit of 0: every row from the offset). NOT_YET and NOT_EVALUATED days, which nobody could judge,
     * are left out of every count (ruling C): an employee with only such days has all counts 0.
     * @return list<array{empNumber: int, employeeId: ?string, name: string, terminationId: ?int, policy: string,
     *     expected: int, attended: int, excused: int, madeUp: int, open: int, violations: int,
     *     missedWithoutApproval: int}> policy: the names of the range's policies, comma separated
     */
    public function getSummaryRows(WfoComplianceReportSearchFilterParams $filterParams): array
    {
        $q = $this->getSummaryQuery($filterParams)
            ->addOrderBy('e.emp_lastname')
            ->addOrderBy('e.emp_firstname')
            ->addOrderBy('e.emp_number')
            ->setFirstResult($filterParams->getOffset());
        if ($filterParams->getLimit() > 0) {
            $q->setMaxResults($filterParams->getLimit());
        }

        return array_map(fn (array $row) => [
            'empNumber' => (int)$row['emp_number'],
            'employeeId' => $row['employee_id'],
            'name' => trim($row['emp_firstname'] . ' ' . $row['emp_lastname']),
            'terminationId' => $row['termination_id'] === null ? null : (int)$row['termination_id'],
            'policy' => $row['policy'],
            'expected' => (int)$row['expected'],
            'attended' => (int)$row['attended'],
            'excused' => (int)$row['excused'],
            'madeUp' => (int)$row['made_up'],
            'open' => (int)$row['open_misses'],
            'violations' => (int)$row['violations'],
            'missedWithoutApproval' => (int)$row['missed_without_approval'],
        ], $q->executeQuery()->fetchAllAssociative());
    }

    public function getSummaryCount(WfoComplianceReportSearchFilterParams $filterParams): int
    {
        $q = $this->getSummaryQuery($filterParams);
        return (int)$this->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM (' . $q->getSQL() . ') summary',
            $q->getParameters(),
            $q->getParameterTypes()
        );
    }

    /**
     * The employees' stored rows in the range (every status) under the location, sub-unit, job title and policy
     * filters, with the day's correction and exception (the active one, else the latest). Sorted by last name,
     * first name, date; paged (a limit of 0: every row from the offset).
     * @param int[] $empNumbers
     * @return list<array{empNumber: int, employeeId: ?string, name: string, date: string, location: ?string,
     *     subunit: ?string, jobTitle: ?string, policy: ?string, expected: string, status: string,
     *     statusReason: ?string, webPunchOnly: bool, deviceIn: ?string, deviceOut: ?string, windowEnd: ?string,
     *     makeupDay: ?string, makeupFor: ?string, makeupNamed: bool, flagNoApproval: bool, final: bool,
     *     correction: array{id: int, present: bool, reason: string}|null,
     *     exception: array{id: int, status: string, category: string, makeupDate: ?string}|null}>
     */
    public function getDayRows(
        WfoComplianceReportSearchFilterParams $filterParams,
        array $empNumbers,
        int $limit = 0,
        int $offset = 0
    ): array {
        if ($empNumbers === []) {
            return [];
        }
        $q = $this->getDaysQuery($filterParams, $empNumbers)
            ->select(
                'r.emp_number',
                'r.date',
                'r.expected',
                'r.status',
                'r.reason',
                'r.web_punch_only',
                'r.device_in',
                'r.device_out',
                'r.window_end',
                'r.makeup_day',
                'r.makeup_for',
                'r.makeup_named',
                'r.flag_no_approval',
                'r.is_final',
                'e.employee_id',
                'e.emp_firstname',
                'e.emp_lastname',
                'location.name AS location',
                'subunit.name AS subunit',
                'jobTitle.job_title AS job_title',
                'policy.name AS policy',
                'correction.id AS correction_id',
                'correction.present AS correction_present',
                'correction.reason AS correction_reason',
                'exception.id AS exception_id',
                'exception.status AS exception_status',
                'exception.category AS exception_category',
                'exception.makeup_date AS exception_makeup_date'
            )
            ->leftJoin('r', 'ohrm_location', 'location', 'location.id = r.location_id')
            ->leftJoin('r', 'ohrm_subunit', 'subunit', 'subunit.id = r.subunit_id')
            ->leftJoin('r', 'ohrm_job_title', 'jobTitle', 'jobTitle.id = r.job_title_id')
            ->leftJoin('version', 'ohrm_wfo_policy', 'policy', 'policy.id = version.policy_id')
            ->leftJoin(
                'r',
                'ohrm_wfo_correction',
                'correction',
                'correction.emp_number = r.emp_number AND correction.date = r.date'
            )
            ->leftJoin(
                'r',
                'ohrm_wfo_exception',
                'exception',
                'exception.id = (SELECT latest.id FROM ohrm_wfo_exception latest'
                . ' WHERE latest.emp_number = r.emp_number AND latest.date = r.date'
                . ' ORDER BY latest.status IN (' . self::quote(WfoException::ACTIVE_STATUSES) . ') DESC,'
                . ' latest.id DESC LIMIT 1)'
            )
            ->addOrderBy('e.emp_lastname')
            ->addOrderBy('e.emp_firstname')
            ->addOrderBy('r.emp_number')
            ->addOrderBy('r.date')
            ->setFirstResult($offset);
        if ($limit > 0) {
            $q->setMaxResults($limit);
        }

        return array_map(fn (array $row) => [
            'empNumber' => (int)$row['emp_number'],
            'employeeId' => $row['employee_id'],
            'name' => trim($row['emp_firstname'] . ' ' . $row['emp_lastname']),
            'date' => $row['date'],
            'location' => $row['location'],
            'subunit' => $row['subunit'],
            'jobTitle' => $row['job_title'],
            'policy' => $row['policy'],
            'expected' => $row['expected'],
            'status' => $row['status'],
            'statusReason' => $row['reason'],
            'webPunchOnly' => (bool)$row['web_punch_only'],
            'deviceIn' => WfoReportDao::toMinutes($row['device_in']),
            'deviceOut' => WfoReportDao::toMinutes($row['device_out']),
            'windowEnd' => $row['window_end'],
            'makeupDay' => $row['makeup_day'],
            'makeupFor' => $row['makeup_for'],
            'makeupNamed' => (bool)$row['makeup_named'],
            'flagNoApproval' => (bool)$row['flag_no_approval'],
            'final' => (bool)$row['is_final'],
            'correction' => $row['correction_id'] === null ? null : [
                'id' => (int)$row['correction_id'],
                'present' => (bool)$row['correction_present'],
                'reason' => $row['correction_reason'],
            ],
            'exception' => $row['exception_id'] === null ? null : [
                'id' => (int)$row['exception_id'],
                'status' => $row['exception_status'],
                'category' => $row['exception_category'],
                'makeupDate' => $row['exception_makeup_date'],
            ],
        ], $q->executeQuery()->fetchAllAssociative());
    }

    /**
     * @param int[] $empNumbers
     */
    public function getDayCount(WfoComplianceReportSearchFilterParams $filterParams, array $empNumbers): int
    {
        if ($empNumbers === []) {
            return 0;
        }
        return (int)$this->getDaysQuery($filterParams, $empNumbers)
            ->select('COUNT(*)')
            ->executeQuery()
            ->fetchOne();
    }

    private function getSummaryQuery(WfoComplianceReportSearchFilterParams $filterParams): QueryBuilder
    {
        $sum = fn (string $condition) => "SUM(CASE WHEN $condition THEN 1 ELSE 0 END)";
        $q = $this->getConnection()->createQueryBuilder()
            ->select(
                'e.emp_number',
                'e.employee_id',
                'e.emp_firstname',
                'e.emp_lastname',
                'e.termination_id',
                "GROUP_CONCAT(DISTINCT policy.name ORDER BY policy.name SEPARATOR ', ') AS policy",
                $sum('r.status NOT IN (' . self::quote(self::UNJUDGED) . ')') . ' AS expected',
                $sum('r.status IN (' . self::quote(self::ATTENDED) . ')') . ' AS attended',
                $sum('r.status IN (' . self::quote(self::EXCUSED) . ')') . ' AS excused',
                $sum("r.status = '" . WfoDayResult::STATUS_MADE_UP . "'") . ' AS made_up',
                $sum("r.status = '" . WfoDayResult::STATUS_MISSED_OPEN . "'") . ' AS open_misses',
                $sum("r.status = '" . WfoDayResult::STATUS_VIOLATION . "'") . ' AS violations',
                $sum('r.flag_no_approval = 1 AND r.status IN (' . self::quote(self::MISSES) . ')')
                . ' AS missed_without_approval'
            )
            ->from('ohrm_wfo_day_result', 'r')
            ->innerJoin('r', 'hs_hr_employee', 'e', 'e.emp_number = r.emp_number')
            ->innerJoin(
                'r',
                'ohrm_wfo_policy_version',
                'version',
                'version.id = r.policy_version_id AND version.schedule_type = :fixed'
            )
            ->innerJoin('version', 'ohrm_wfo_policy', 'policy', 'policy.id = version.policy_id')
            ->andWhere('r.expected <> :none')
            ->setParameter('fixed', WfoPolicyVersion::SCHEDULE_TYPE_FIXED)
            ->setParameter('none', WfoDayResult::EXPECTED_NONE)
            ->groupBy('e.emp_number', 'e.employee_id', 'e.emp_firstname', 'e.emp_lastname', 'e.termination_id');
        $this->applyRowFilters($q, $filterParams);

        if ($filterParams->getEmpNumber() !== null) {
            $q->andWhere('r.emp_number = :empNumber')->setParameter('empNumber', $filterParams->getEmpNumber());
        }
        if (!$filterParams->isIncludePastEmployees()) {
            $q->andWhere('e.termination_id IS NULL');
        }
        if ($filterParams->isOnlyWithViolations()) {
            $q->having($sum("r.status = '" . WfoDayResult::STATUS_VIOLATION . "'") . ' > 0');
        }
        return $q;
    }

    /**
     * @param int[] $empNumbers
     */
    private function getDaysQuery(WfoComplianceReportSearchFilterParams $filterParams, array $empNumbers): QueryBuilder
    {
        $q = $this->getConnection()->createQueryBuilder()
            ->from('ohrm_wfo_day_result', 'r')
            ->innerJoin('r', 'hs_hr_employee', 'e', 'e.emp_number = r.emp_number')
            ->leftJoin('r', 'ohrm_wfo_policy_version', 'version', 'version.id = r.policy_version_id')
            ->andWhere('r.emp_number IN (:empNumbers)')
            ->setParameter('empNumbers', $empNumbers, Connection::PARAM_INT_ARRAY);
        $this->applyRowFilters($q, $filterParams);
        return $q;
    }

    /**
     * The date range, the snapshots (a sub-unit includes its children, as in WfoReportDao) and the policy
     */
    private function applyRowFilters(QueryBuilder $q, WfoComplianceReportSearchFilterParams $filterParams): void
    {
        $q->andWhere('r.date BETWEEN :fromDate AND :toDate')
            ->setParameter('fromDate', $filterParams->getFromDate())
            ->setParameter('toDate', $filterParams->getToDate());
        if ($filterParams->getLocationId() !== null) {
            $q->andWhere('r.location_id = :locationId')->setParameter('locationId', $filterParams->getLocationId());
        }
        if ($filterParams->getSubunitId() !== null) {
            $q->andWhere(
                'EXISTS (SELECT 1 FROM ohrm_subunit parent INNER JOIN ohrm_subunit child'
                . ' ON child.lft BETWEEN parent.lft AND parent.rgt'
                . ' WHERE parent.id = :subunitId AND child.id = r.subunit_id)'
            )
                ->setParameter('subunitId', $filterParams->getSubunitId());
        }
        if ($filterParams->getJobTitleId() !== null) {
            $q->andWhere('r.job_title_id = :jobTitleId')->setParameter('jobTitleId', $filterParams->getJobTitleId());
        }
        if ($filterParams->getPolicyId() !== null) {
            $q->andWhere('version.policy_id = :policyId')->setParameter('policyId', $filterParams->getPolicyId());
        }
    }

    /**
     * @param string[] $codes class constants, never user input
     */
    private static function quote(array $codes): string
    {
        return "'" . implode("','", $codes) . "'";
    }

    private function getConnection(): Connection
    {
        return $this->getEntityManager()->getConnection();
    }
}
