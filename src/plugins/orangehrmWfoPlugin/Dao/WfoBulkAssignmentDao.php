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

use OrangeHRM\Core\Dao\BaseDao;
use OrangeHRM\Entity\Employee;
use OrangeHRM\Entity\WfoBulkAssignment;
use OrangeHRM\Entity\WfoBulkAssignmentSkip;
use OrangeHRM\Entity\WfoHistory;
use OrangeHRM\Wfo\Dto\WfoBulkAssignmentSearchFilterParams;

/**
 * Fork patch (WFO)
 * Bulk assign runs: the run, the employees it skipped, and (from the history it wrote) the employees it changed
 */
class WfoBulkAssignmentDao extends BaseDao
{
    /**
     * @param array{empNumber: int, reason: string}[] $skipped added to the run
     */
    public function saveBulkAssignment(WfoBulkAssignment $bulkAssignment, array $skipped = []): WfoBulkAssignment
    {
        $this->getEntityManager()->persist($bulkAssignment);
        foreach ($skipped as $skip) {
            $row = new WfoBulkAssignmentSkip();
            $row->setBulkAssignment($bulkAssignment);
            $row->setEmployee($this->getReference(Employee::class, $skip['empNumber']));
            $row->setReason(mb_substr($skip['reason'], 0, 500));
            $this->getEntityManager()->persist($row);
        }
        $this->getEntityManager()->flush();
        return $bulkAssignment;
    }

    /**
     * Newest first
     * @return WfoBulkAssignment[]
     */
    public function getBulkAssignments(WfoBulkAssignmentSearchFilterParams $filterParams): array
    {
        $q = $this->createQueryBuilder(WfoBulkAssignment::class, 'bulkAssignment')
            ->addOrderBy('bulkAssignment.createdAt', 'DESC')
            ->addOrderBy('bulkAssignment.id', 'DESC');
        if ($filterParams->getLimit() > 0) {
            $q->setFirstResult($filterParams->getOffset())->setMaxResults($filterParams->getLimit());
        }
        return $q->getQuery()->execute();
    }

    public function getBulkAssignmentCount(): int
    {
        return (int)$this->createQueryBuilder(WfoBulkAssignment::class, 'bulkAssignment')
            ->select('COUNT(bulkAssignment.id)')
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function getBulkAssignment(int $id): ?WfoBulkAssignment
    {
        return $this->getRepository(WfoBulkAssignment::class)->find($id);
    }

    /**
     * The assignment history entries the run wrote (one per employee it assigned), by name
     * @return WfoHistory[]
     */
    public function getHistoryOfRun(int $bulkAssignmentId): array
    {
        return $this->createQueryBuilder(WfoHistory::class, 'history')
            ->innerJoin('history.employee', 'employee')
            ->andWhere('history.bulkAssignmentId = :id')
            ->setParameter('id', $bulkAssignmentId)
            // A rules run also deletes later assignments the rules made: those are not assignments of the run
            ->andWhere('history.action != :delete')
            ->setParameter('delete', WfoHistory::ACTION_DELETE)
            ->addOrderBy('employee.lastName', 'ASC')
            ->addOrderBy('employee.firstName', 'ASC')
            ->getQuery()
            ->execute();
    }

    /**
     * @return WfoBulkAssignmentSkip[] by name
     */
    public function getSkipsOfRun(int $bulkAssignmentId): array
    {
        return $this->createQueryBuilder(WfoBulkAssignmentSkip::class, 'skip')
            ->innerJoin('skip.employee', 'employee')
            ->andWhere('skip.bulkAssignment = :id')
            ->setParameter('id', $bulkAssignmentId)
            ->addOrderBy('employee.lastName', 'ASC')
            ->addOrderBy('employee.firstName', 'ASC')
            ->getQuery()
            ->execute();
    }
}
