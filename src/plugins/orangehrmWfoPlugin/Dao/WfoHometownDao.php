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

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\QueryBuilder;
use OrangeHRM\Core\Dao\BaseDao;
use OrangeHRM\Entity\Employee;
use OrangeHRM\Entity\ReportTo;
use OrangeHRM\Entity\WfoHometownNote;
use OrangeHRM\Entity\WfoHometownRequest;
use OrangeHRM\Wfo\Dto\WfoHometownSearchFilterParams;

/**
 * Fork patch (WFO): home-town requests (FR-8)
 */
class WfoHometownDao extends BaseDao
{
    public function save(WfoHometownRequest $request): WfoHometownRequest
    {
        $this->persist($request);
        return $request;
    }

    public function saveNote(WfoHometownNote $note): WfoHometownNote
    {
        $this->persist($note);
        return $note;
    }

    public function find(int $id): ?WfoHometownRequest
    {
        return $this->getRepository(WfoHometownRequest::class)->find($id);
    }

    /**
     * @return WfoHometownRequest[]
     */
    public function getRequests(WfoHometownSearchFilterParams $filterParams): array
    {
        if ($filterParams->getEmpNumbers() === []) {
            return [];
        }
        $q = $this->getRequestsQueryBuilder($filterParams);
        $this->setSortingAndPaginationParams($q, $filterParams);
        if ($filterParams->isPendingFirst()) {
            $sortBy = $q->getDQLPart('orderBy');
            // both pending and sent-back requests are open: pending first, then those needing information
            $q->addSelect(
                'CASE WHEN request.status = :pending THEN 0 WHEN request.status = :infoRequested THEN 1 ELSE 2 END'
                . ' AS HIDDEN pendingOrder'
            )
                ->setParameter('pending', WfoHometownRequest::STATUS_PENDING)
                ->setParameter('infoRequested', WfoHometownRequest::STATUS_INFO_REQUESTED)
                ->orderBy('pendingOrder', 'ASC');
            foreach ($sortBy as $orderBy) {
                $q->addOrderBy($orderBy);
            }
        }
        return $q->addOrderBy('request.id', $filterParams->getSortOrder())->getQuery()->execute();
    }

    public function getRequestCount(WfoHometownSearchFilterParams $filterParams): int
    {
        if ($filterParams->getEmpNumbers() === []) {
            return 0;
        }
        return (int)$this->getRequestsQueryBuilder($filterParams)
            ->select('COUNT(request.id)')
            ->getQuery()
            ->getSingleScalarResult();
    }

    private function getRequestsQueryBuilder(WfoHometownSearchFilterParams $filterParams): QueryBuilder
    {
        $q = $this->createQueryBuilder(WfoHometownRequest::class, 'request')
            ->leftJoin('request.employee', 'employee')
            ->addSelect('employee')
            // the model names the decider: fetched with the list, not one query per row
            ->leftJoin('request.decidedBy', 'decidedBy')
            ->addSelect('decidedBy')
            ->leftJoin('decidedBy.employee', 'decidedByEmployee')
            ->addSelect('decidedByEmployee');
        if ($filterParams->getEmpNumber() !== null) {
            $q->andWhere('request.employee = :empNumber')
                ->setParameter('empNumber', $filterParams->getEmpNumber());
        }
        if ($filterParams->getEmpNumbers() !== null) {
            $q->andWhere($q->expr()->in('request.employee', ':empNumbers'))
                ->setParameter('empNumbers', $filterParams->getEmpNumbers());
        }
        if ($filterParams->getStatus() !== null) {
            $q->andWhere('request.status = :status')
                ->setParameter('status', $filterParams->getStatus());
        }
        if ($filterParams->getLocationId() !== null) {
            $q->innerJoin('employee.locations', 'location', 'WITH', 'location.id = :locationId')
                ->setParameter('locationId', $filterParams->getLocationId());
        }
        // the period overlaps the range
        if ($filterParams->getFromDate() !== null) {
            $q->andWhere('request.toDate >= :fromDate')
                ->setParameter('fromDate', $filterParams->getFromDate(), Types::DATE_MUTABLE);
        }
        if ($filterParams->getToDate() !== null) {
            $q->andWhere('request.fromDate <= :toDate')
                ->setParameter('toDate', $filterParams->getToDate(), Types::DATE_MUTABLE);
        }
        return $q;
    }

    /**
     * The employee's PENDING, INFO_REQUESTED (needs information) and APPROVED requests whose period overlaps from..to
     * (inclusive; touching ranges don't overlap)
     *
     * @return WfoHometownRequest[]
     */
    public function getActiveOverlapping(int $empNumber, string $from, string $to, ?int $excludeId): array
    {
        $q = $this->createQueryBuilder(WfoHometownRequest::class, 'request')
            ->andWhere('request.employee = :empNumber')
            ->setParameter('empNumber', $empNumber)
            ->andWhere('request.status IN (:statuses)')
            ->setParameter('statuses', WfoHometownRequest::ACTIVE_STATUSES)
            ->andWhere('request.fromDate <= :to')
            ->setParameter('to', $to)
            ->andWhere('request.toDate >= :from')
            ->setParameter('from', $from);
        if ($excludeId !== null) {
            $q->andWhere('request.id != :excludeId')->setParameter('excludeId', $excludeId);
        }
        return $q->orderBy('request.fromDate', 'ASC')->getQuery()->execute();
    }

    /**
     * APPROVED periods of the employees, as the evaluation reads them; with $from and $to only those overlapping
     * from..to
     *
     * @param int[] $empNumbers
     * @return array<int, array{from: string, to: string}[]> by emp number, oldest period first
     */
    public function getApprovedPeriodsOf(array $empNumbers, ?string $from = null, ?string $to = null): array
    {
        if ($empNumbers === []) {
            return [];
        }
        $q = $this->createQueryBuilder(WfoHometownRequest::class, 'request')
            ->select('IDENTITY(request.employee) AS empNumber', 'request.fromDate', 'request.toDate')
            ->andWhere('request.status = :status')
            ->setParameter('status', WfoHometownRequest::STATUS_APPROVED)
            ->andWhere('request.employee IN (:empNumbers)')
            ->setParameter('empNumbers', $empNumbers)
            ->orderBy('request.fromDate', 'ASC');
        if ($from !== null && $to !== null) {
            $q->andWhere('request.toDate >= :from')->setParameter('from', $from)
                ->andWhere('request.fromDate <= :to')->setParameter('to', $to);
        }
        $periods = [];
        foreach ($q->getQuery()->getArrayResult() as $row) {
            $periods[(int)$row['empNumber']][] = [
                'from' => $row['fromDate']->format('Y-m-d'),
                'to' => $row['toDate']->format('Y-m-d'),
            ];
        }
        return $periods;
    }

    /**
     * Who the supervisor sees home-town requests of: employees reporting directly to them (any reporting method),
     * not terminated. Never the chain below them
     *
     * @return int[]
     */
    public function getDirectReporteeEmpNumbers(int $supervisorEmpNumber): array
    {
        $rows = $this->createQueryBuilder(ReportTo::class, 'reportTo')
            ->select('DISTINCT IDENTITY(reportTo.subordinate) AS empNumber')
            ->innerJoin('reportTo.subordinate', 'subordinate')
            ->andWhere('reportTo.supervisor = :supervisor')
            ->setParameter('supervisor', $supervisorEmpNumber)
            ->andWhere('subordinate.employeeTerminationRecord IS NULL')
            ->getQuery()
            ->getArrayResult();
        return array_map(fn (array $row) => (int)$row['empNumber'], $rows);
    }

    /**
     * Names of the consulted managers; purged employees are left out
     *
     * @param int[] $empNumbers
     * @return array<int, array{empNumber: int, firstName: string, lastName: string}> by emp number
     */
    public function getEmployeeNames(array $empNumbers): array
    {
        if ($empNumbers === []) {
            return [];
        }
        $rows = $this->createQueryBuilder(Employee::class, 'employee')
            ->select('employee.empNumber', 'employee.firstName', 'employee.lastName')
            ->andWhere('employee.empNumber IN (:empNumbers)')
            ->setParameter('empNumbers', $empNumbers)
            ->getQuery()
            ->getArrayResult();
        $names = [];
        foreach ($rows as $row) {
            $names[(int)$row['empNumber']] = [
                'empNumber' => (int)$row['empNumber'],
                'firstName' => $row['firstName'],
                'lastName' => $row['lastName'],
            ];
        }
        return $names;
    }
}
