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
use OrangeHRM\Wfo\Dto\WfoDailyReportSearchFilterParams;

/**
 * Fork patch (WFO): stored day results for the reports (plan step 2b), one query per call. Location, sub-unit
 * and job title are the row's snapshots (ruling 2); the policy is the name of the row's policy version's policy.
 */
class WfoReportDao extends BaseDao
{
    /**
     * The date's rows of the tab under the filters other than status: the Expected tab is every row with
     * `expected` other than NONE (also read for the Not in tab, which the service narrows after the overlay),
     * the Extra tab every EXTRA row. Sorted by last name, first name.
     * @return list<array{empNumber: int, employeeId: ?string, name: string, date: string, location: ?string,
     *     subunit: ?string, jobTitle: ?string, policy: ?string, reason: string, status: string,
     *     statusReason: ?string, webPunchOnly: bool, deviceIn: ?string, deviceOut: ?string, final: bool,
     *     correction: array{id: int, present: bool, reason: string}|null}> times 'H:i'
     */
    public function getDayRows(WfoDailyReportSearchFilterParams $filterParams): array
    {
        $q = $this->getConnection()->createQueryBuilder()
            ->select(
                'r.emp_number',
                'r.date',
                'r.expected',
                'r.status',
                'r.reason',
                'r.web_punch_only',
                'r.device_in',
                'r.device_out',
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
                'correction.reason AS correction_reason'
            )
            ->from('ohrm_wfo_day_result', 'r')
            ->innerJoin('r', 'hs_hr_employee', 'e', 'e.emp_number = r.emp_number')
            ->leftJoin('r', 'ohrm_location', 'location', 'location.id = r.location_id')
            ->leftJoin('r', 'ohrm_subunit', 'subunit', 'subunit.id = r.subunit_id')
            ->leftJoin('r', 'ohrm_job_title', 'jobTitle', 'jobTitle.id = r.job_title_id')
            ->leftJoin('r', 'ohrm_wfo_policy_version', 'version', 'version.id = r.policy_version_id')
            ->leftJoin('version', 'ohrm_wfo_policy', 'policy', 'policy.id = version.policy_id')
            ->leftJoin(
                'r',
                'ohrm_wfo_correction',
                'correction',
                'correction.emp_number = r.emp_number AND correction.date = r.date'
            )
            ->andWhere('r.date = :date')
            ->setParameter('date', $filterParams->getDate())
            ->addOrderBy('e.emp_lastname')
            ->addOrderBy('e.emp_firstname')
            ->addOrderBy('r.emp_number');

        if ($filterParams->getTab() === WfoDailyReportSearchFilterParams::TAB_EXTRA) {
            $q->andWhere('r.status = :extra')->setParameter('extra', WfoDayResult::STATUS_EXTRA);
        } else {
            $q->andWhere('r.expected <> :none')->setParameter('none', WfoDayResult::EXPECTED_NONE);
        }
        if ($filterParams->getLocationId() !== null) {
            $q->andWhere('r.location_id = :locationId')->setParameter('locationId', $filterParams->getLocationId());
        }
        if ($filterParams->getSubunitId() !== null) {
            // including child sub-units, as WfoLookupDao does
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

        return array_map(fn (array $row) => [
            'empNumber' => (int)$row['emp_number'],
            'employeeId' => $row['employee_id'],
            'name' => trim($row['emp_firstname'] . ' ' . $row['emp_lastname']),
            'date' => $row['date'],
            'location' => $row['location'],
            'subunit' => $row['subunit'],
            'jobTitle' => $row['job_title'],
            'policy' => $row['policy'],
            'reason' => $row['expected'],
            'status' => $row['status'],
            'statusReason' => $row['reason'],
            'webPunchOnly' => (bool)$row['web_punch_only'],
            'deviceIn' => self::toMinutes($row['device_in']),
            'deviceOut' => self::toMinutes($row['device_out']),
            'final' => (bool)$row['is_final'],
            'correction' => $row['correction_id'] === null ? null : [
                'id' => (int)$row['correction_id'],
                'present' => (bool)$row['correction_present'],
                'reason' => $row['correction_reason'],
            ],
        ], $q->executeQuery()->fetchAllAssociative());
    }

    /**
     * One employee's rows in the date range (bounds optional and inclusive), newest first, for My WFO. A limit
     * of 0: every row from the offset.
     * @return list<array{empNumber: int, date: string, reason: string, status: string, statusReason: ?string,
     *     webPunchOnly: bool, deviceIn: ?string, deviceOut: ?string, windowEnd: ?string, makeupDay: ?string,
     *     makeupFor: ?string, flagNoApproval: bool, final: bool,
     *     correction: array{id: int, present: bool, reason: string}|null}>
     */
    public function getEmployeeDayRows(
        int $empNumber,
        ?string $fromDate,
        ?string $toDate,
        ?string $status = null,
        int $limit = 0,
        int $offset = 0
    ): array {
        $q = $this->getEmployeeDaysQuery($empNumber, $fromDate, $toDate);
        if ($status !== null) {
            $q->andWhere('r.status = :status')->setParameter('status', $status);
        }
        if ($limit > 0) {
            $q->setMaxResults($limit);
        }
        return $this->fetchEmployeeDayRows($empNumber, $q->setFirstResult($offset));
    }

    /**
     * The employee's expected days up to $toDate that are stored as missed (open, made up or a violation) or
     * excused by a waiver, newest first. Before the overlay, which can only turn the non-final ones into attended.
     * @return list<array> see getEmployeeDayRows
     */
    public function getMissedDayRows(int $empNumber, string $toDate): array
    {
        $q = $this->getEmployeeDaysQuery($empNumber, null, $toDate)
            ->andWhere('r.expected <> :none')
            ->andWhere('(r.status IN (:missed) OR (r.status = :excused AND r.reason = :waived))')
            ->setParameter('none', WfoDayResult::EXPECTED_NONE)
            ->setParameter(
                'missed',
                [WfoDayResult::STATUS_MISSED_OPEN, WfoDayResult::STATUS_MADE_UP, WfoDayResult::STATUS_VIOLATION],
                Connection::PARAM_STR_ARRAY
            )
            ->setParameter('excused', WfoDayResult::STATUS_EXCUSED)
            ->setParameter('waived', WfoDayResult::REASON_WAIVED);
        return $this->fetchEmployeeDayRows($empNumber, $q);
    }

    /**
     * @return string[] the employee's stored make-up dates named by an approved exception, after $after up to
     *     $until, ascending
     */
    public function getNamedMakeupDates(int $empNumber, string $after, string $until): array
    {
        return $this->getConnection()->fetchFirstColumn(
            'SELECT date FROM ohrm_wfo_day_result WHERE emp_number = ? AND makeup_named = 1 AND date > ?'
            . ' AND date <= ? ORDER BY date',
            [$empNumber, $after, $until]
        );
    }

    /**
     * @return list<array> see getEmployeeDayRows
     */
    private function fetchEmployeeDayRows(int $empNumber, QueryBuilder $q): array
    {
        $q->select(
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
            'r.flag_no_approval',
            'r.is_final',
            'correction.id AS correction_id',
            'correction.present AS correction_present',
            'correction.reason AS correction_reason'
        )
            ->leftJoin(
                'r',
                'ohrm_wfo_correction',
                'correction',
                'correction.emp_number = r.emp_number AND correction.date = r.date'
            )
            ->orderBy('r.date', 'DESC');

        return array_map(fn (array $row) => [
            'empNumber' => $empNumber,
            'date' => $row['date'],
            'reason' => $row['expected'],
            'status' => $row['status'],
            'statusReason' => $row['reason'],
            'webPunchOnly' => (bool)$row['web_punch_only'],
            'deviceIn' => self::toMinutes($row['device_in']),
            'deviceOut' => self::toMinutes($row['device_out']),
            'windowEnd' => $row['window_end'],
            'makeupDay' => $row['makeup_day'],
            'makeupFor' => $row['makeup_for'],
            'flagNoApproval' => (bool)$row['flag_no_approval'],
            'final' => (bool)$row['is_final'],
            'correction' => $row['correction_id'] === null ? null : [
                'id' => (int)$row['correction_id'],
                'present' => (bool)$row['correction_present'],
                'reason' => $row['correction_reason'],
            ],
        ], $q->executeQuery()->fetchAllAssociative());
    }

    public function countEmployeeDays(int $empNumber, ?string $fromDate, ?string $toDate): int
    {
        return (int)$this->getEmployeeDaysQuery($empNumber, $fromDate, $toDate)
            ->select('COUNT(*)')
            ->executeQuery()
            ->fetchOne();
    }

    /**
     * @return string[] the employee's NOT_YET dates after $after up to $until, ascending
     */
    public function getNotYetDates(int $empNumber, string $after, string $until): array
    {
        return $this->getConnection()->fetchFirstColumn(
            'SELECT date FROM ohrm_wfo_day_result WHERE emp_number = ? AND status = ? AND date > ? AND date <= ?'
            . ' ORDER BY date',
            [$empNumber, WfoDayResult::STATUS_NOT_YET, $after, $until]
        );
    }

    /**
     * The employee's period row containing the date
     * @return array|null see toPeriod
     */
    public function getPeriodResultOn(int $empNumber, string $date): ?array
    {
        return $this->toPeriod($this->getConnection()->fetchAssociative(
            'SELECT * FROM ohrm_wfo_period_result WHERE emp_number = ? AND period_start <= ? AND period_end >= ?',
            [$empNumber, $date, $date]
        ));
    }

    /**
     * The employee's latest period row ending before the date
     * @return array|null see toPeriod
     */
    public function getLastPeriodResultBefore(int $empNumber, string $date): ?array
    {
        return $this->toPeriod($this->getConnection()->fetchAssociative(
            'SELECT * FROM ohrm_wfo_period_result WHERE emp_number = ? AND period_end < ?'
            . ' ORDER BY period_end DESC LIMIT 1',
            [$empNumber, $date]
        ));
    }

    /**
     * @return array{periodStart: string, periodEnd: string, required: int, achieved: int, excused: int,
     *     madeUp: int, openMisses: int, violations: int, status: string}|null
     */
    private function toPeriod(array|false $row): ?array
    {
        return $row === false ? null : [
            'periodStart' => $row['period_start'],
            'periodEnd' => $row['period_end'],
            'required' => (int)$row['required'],
            'achieved' => (int)$row['achieved'],
            'excused' => (int)$row['excused'],
            'madeUp' => (int)$row['made_up'],
            'openMisses' => (int)$row['open_misses'],
            'violations' => (int)$row['violations'],
            'status' => $row['status'],
        ];
    }

    private function getEmployeeDaysQuery(int $empNumber, ?string $fromDate, ?string $toDate): QueryBuilder
    {
        $q = $this->getConnection()->createQueryBuilder()
            ->from('ohrm_wfo_day_result', 'r')
            ->andWhere('r.emp_number = :empNumber')
            ->setParameter('empNumber', $empNumber);
        if ($fromDate !== null) {
            $q->andWhere('r.date >= :fromDate')->setParameter('fromDate', $fromDate);
        }
        if ($toDate !== null) {
            $q->andWhere('r.date <= :toDate')->setParameter('toDate', $toDate);
        }
        return $q;
    }

    /**
     * Whether any stored row of the date may still change
     */
    public function hasNonFinalRows(string $date): bool
    {
        return $this->getConnection()->fetchOne(
            'SELECT 1 FROM ohrm_wfo_day_result WHERE date = ? AND is_final = 0 LIMIT 1',
            [$date]
        ) !== false;
    }

    /**
     * @param string|null $time 'H:i' or 'H:i:s'
     * @return string|null 'H:i'
     */
    public static function toMinutes(?string $time): ?string
    {
        return $time === null ? null : substr($time, 0, 5);
    }

    private function getConnection(): Connection
    {
        return $this->getEntityManager()->getConnection();
    }
}
