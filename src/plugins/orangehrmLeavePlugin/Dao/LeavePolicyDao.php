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

namespace OrangeHRM\Leave\Dao;

use DateTime;
use OrangeHRM\Core\Dao\BaseDao;
use OrangeHRM\Entity\Leave;
use OrangeHRM\Entity\LeaveEntitlement;
use OrangeHRM\Entity\LeaveLeaveEntitlement;

/**
 * Fork patch (leave policy rules), see docs/fork-leave-policy.md
 */
class LeavePolicyDao extends BaseDao
{
    public const ACTIVE_STATUSES = [
        Leave::LEAVE_STATUS_LEAVE_PENDING_APPROVAL,
        Leave::LEAVE_STATUS_LEAVE_APPROVED,
        Leave::LEAVE_STATUS_LEAVE_TAKEN,
    ];

    /**
     * Active (pending, scheduled, taken) leave days of the type in the range.
     *
     * @param int $empNumber
     * @param int $leaveTypeId
     * @param DateTime $fromDate
     * @param DateTime $toDate
     * @return array<array{date: DateTime, lengthDays: float}>
     */
    public function getActiveLeaveDays(int $empNumber, int $leaveTypeId, DateTime $fromDate, DateTime $toDate): array
    {
        $q = $this->createQueryBuilder(Leave::class, 'leave');
        $q->select('leave.date', 'leave.lengthDays')
            ->andWhere('leave.employee = :empNumber')
            ->setParameter('empNumber', $empNumber)
            ->andWhere('leave.leaveType = :leaveTypeId')
            ->setParameter('leaveTypeId', $leaveTypeId)
            ->andWhere($q->expr()->in('leave.status', ':statuses'))
            ->setParameter('statuses', self::ACTIVE_STATUSES)
            ->andWhere('leave.lengthDays > 0')
            ->andWhere($q->expr()->between('leave.date', ':fromDate', ':toDate'))
            ->setParameter('fromDate', $fromDate)
            ->setParameter('toDate', $toDate)
            ->orderBy('leave.date');
        return array_map(
            static fn (array $row) => ['date' => $row['date'], 'lengthDays' => (float)$row['lengthDays']],
            $q->getQuery()->getArrayResult()
        );
    }

    /**
     * Highest active (pending, scheduled, taken) leave status of the type per date in the range.
     *
     * @param int $empNumber
     * @param int $leaveTypeId
     * @param DateTime $from
     * @param DateTime $to
     * @return array<string, int> 'Y-m-d' => leave status
     */
    public function getOptionalLeaveStatusByDate(int $empNumber, int $leaveTypeId, DateTime $from, DateTime $to): array
    {
        $q = $this->createQueryBuilder(Leave::class, 'leave');
        $q->select('leave.date', 'leave.status')
            ->andWhere('leave.employee = :empNumber')
            ->setParameter('empNumber', $empNumber)
            ->andWhere('leave.leaveType = :leaveTypeId')
            ->setParameter('leaveTypeId', $leaveTypeId)
            ->andWhere($q->expr()->in('leave.status', ':statuses'))
            ->setParameter('statuses', self::ACTIVE_STATUSES)
            ->andWhere('leave.lengthDays > 0')
            ->andWhere($q->expr()->between('leave.date', ':fromDate', ':toDate'))
            ->setParameter('fromDate', $from)
            ->setParameter('toDate', $to)
            ->orderBy('leave.date');
        $map = [];
        foreach ($q->getQuery()->getArrayResult() as $row) {
            $date = $row['date']->format('Y-m-d');
            $map[$date] = max($map[$date] ?? 0, (int)$row['status']);
        }
        return $map;
    }

    /**
     * Non-deleted entitlements of the types with days left (no_of_days > days_used) whose period ends
     * on or after $endingFrom.
     *
     * @param int[] $leaveTypeIds
     * @param DateTime $endingFrom
     * @return LeaveEntitlement[]
     */
    public function getEntitlementsWithDaysLeft(array $leaveTypeIds, DateTime $endingFrom): array
    {
        $q = $this->createQueryBuilder(LeaveEntitlement::class, 'entitlement');
        $q->innerJoin('entitlement.employee', 'employee')->addSelect('employee')
            ->andWhere($q->expr()->in('entitlement.leaveType', ':leaveTypeIds'))
            ->setParameter('leaveTypeIds', $leaveTypeIds)
            ->andWhere('entitlement.deleted = :deleted')
            ->setParameter('deleted', false)
            ->andWhere('entitlement.noOfDays > entitlement.daysUsed')
            ->andWhere('entitlement.toDate >= :endingFrom')
            ->setParameter('endingFrom', $endingFrom)
            ->orderBy('entitlement.id');
        return $q->getQuery()->execute();
    }

    /**
     * Days of active (pending, scheduled, taken) leave linked to the entitlement.
     *
     * @param int $entitlementId
     * @return float
     */
    public function getLinkedActiveDays(int $entitlementId): float
    {
        $q = $this->createQueryBuilder(LeaveLeaveEntitlement::class, 'link');
        $q->select('SUM(link.lengthDays)')
            ->innerJoin('link.leave', 'leave')
            ->andWhere('link.entitlement = :entitlementId')
            ->setParameter('entitlementId', $entitlementId)
            ->andWhere($q->expr()->in('leave.status', ':statuses'))
            ->setParameter('statuses', self::ACTIVE_STATUSES);
        return (float)$q->getQuery()->getSingleScalarResult();
    }

    /**
     * @param LeaveEntitlement $entitlement
     */
    public function saveEntitlement(LeaveEntitlement $entitlement): void
    {
        $this->persist($entitlement);
    }
}
