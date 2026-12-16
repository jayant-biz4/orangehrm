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
     * `expected` other than NONE, the Extra tab every EXTRA row. Sorted by last name, first name.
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
