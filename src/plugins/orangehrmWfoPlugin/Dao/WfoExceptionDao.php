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

use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\QueryBuilder;
use OrangeHRM\Core\Dao\BaseDao;
use OrangeHRM\Entity\WfoDayResult;
use OrangeHRM\Entity\WfoException;
use OrangeHRM\Wfo\Dto\WfoExceptionSearchFilterParams;

/**
 * Fork patch (WFO): exceptions (FR-7), and the stored day rows their rules read
 */
class WfoExceptionDao extends BaseDao
{
    public function getExceptionById(int $id): ?WfoException
    {
        return $this->getRepository(WfoException::class)->find($id);
    }

    /**
     * @return WfoException[]
     */
    public function getExceptions(WfoExceptionSearchFilterParams $filterParams): array
    {
        $q = $this->getExceptionsQueryBuilder($filterParams);
        $this->setSortingAndPaginationParams($q, $filterParams);
        if ($filterParams->isPendingFirst()) {
            $sortBy = $q->getDQLPart('orderBy');
            $q->addSelect('CASE WHEN exception.status = :pending THEN 0 ELSE 1 END AS HIDDEN pendingOrder')
                ->setParameter('pending', WfoException::STATUS_PENDING)
                ->orderBy('pendingOrder', 'ASC');
            foreach ($sortBy as $orderBy) {
                $q->addOrderBy($orderBy);
            }
        }
        return $q->addOrderBy('exception.id', $filterParams->getSortOrder())->getQuery()->execute();
    }

    public function getExceptionCount(WfoExceptionSearchFilterParams $filterParams): int
    {
        return (int)$this->getExceptionsQueryBuilder($filterParams)
            ->select('COUNT(exception.id)')
            ->getQuery()
            ->getSingleScalarResult();
    }

    private function getExceptionsQueryBuilder(WfoExceptionSearchFilterParams $filterParams): QueryBuilder
    {
        $q = $this->createQueryBuilder(WfoException::class, 'exception')
            ->leftJoin('exception.employee', 'employee')
            ->addSelect('employee')
            // the model names the decider: fetched with the list, not one query per row
            ->leftJoin('exception.decidedBy', 'decidedBy')
            ->addSelect('decidedBy')
            ->leftJoin('decidedBy.employee', 'decidedByEmployee')
            ->addSelect('decidedByEmployee');
        if ($filterParams->getEmpNumber() !== null) {
            $q->andWhere('exception.employee = :empNumber')
                ->setParameter('empNumber', $filterParams->getEmpNumber());
        }
        if ($filterParams->getStatus() !== null) {
            $q->andWhere('exception.status = :status')
                ->setParameter('status', $filterParams->getStatus());
        }
        if ($filterParams->isExcludePending()) {
            $q->andWhere('exception.status <> :pendingStatus')
                ->setParameter('pendingStatus', WfoException::STATUS_PENDING);
        }
        if ($filterParams->getCategory() !== null) {
            $q->andWhere('exception.category = :category')
                ->setParameter('category', $filterParams->getCategory());
        }
        if ($filterParams->getLocationId() !== null) {
            $q->innerJoin('employee.locations', 'location', 'WITH', 'location.id = :locationId')
                ->setParameter('locationId', $filterParams->getLocationId());
        }
        if ($filterParams->getFromDate() !== null) {
            $q->andWhere('exception.date >= :fromDate')
                ->setParameter('fromDate', $filterParams->getFromDate(), Types::DATE_MUTABLE);
        }
        if ($filterParams->getToDate() !== null) {
            $q->andWhere('exception.date <= :toDate')
                ->setParameter('toDate', $filterParams->getToDate(), Types::DATE_MUTABLE);
        }
        return $q;
    }

    public function saveException(WfoException $exception): WfoException
    {
        $this->persist($exception);
        return $exception;
    }

    /**
     * Whether the employee has an active (pending or approved) exception for the date
     */
    public function hasActiveExceptionOn(int $empNumber, DateTimeInterface $date): bool
    {
        return $this->countActive($empNumber, 'date', $date, null) > 0;
    }

    /**
     * Whether another active exception of the employee names the date as its make-up date (S23)
     */
    public function isMakeupDateNamed(int $empNumber, DateTimeInterface $makeupDate, ?int $excludeId): bool
    {
        return $this->countActive($empNumber, 'makeupDate', $makeupDate, $excludeId) > 0;
    }

    /**
     * The stored day row, or null
     * @return array{expected: string, window_end: ?string}|null
     */
    public function getDayResult(int $empNumber, string $date): ?array
    {
        $row = $this->getEntityManager()->getConnection()->fetchAssociative(
            'SELECT expected, window_end FROM ohrm_wfo_day_result WHERE emp_number = ? AND date = ?',
            [$empNumber, $date]
        );
        return $row === false ? null : $row;
    }

    /**
     * Stored scheduled days in the range without an active exception
     * @return string[] Y-m-d, oldest first
     */
    public function getExpectedDatesWithoutActiveException(int $empNumber, string $from, string $to): array
    {
        return $this->getEntityManager()->getConnection()->fetchFirstColumn(
            'SELECT day.date FROM ohrm_wfo_day_result day WHERE day.emp_number = ? AND day.expected = ?'
            . ' AND day.date >= ? AND day.date <= ? AND NOT EXISTS (SELECT 1 FROM ohrm_wfo_exception exception'
            . ' WHERE exception.emp_number = day.emp_number AND exception.date = day.date'
            . ' AND exception.status IN (?, ?, ?)) ORDER BY day.date',
            [$empNumber, WfoDayResult::EXPECTED_SCHEDULED, $from, $to, ...WfoException::ACTIVE_STATUSES]
        );
    }

    /**
     * The employee's active exceptions (PENDING / APPROVED_*) in the range, one per date
     * @return array<string, array{id: int, status: string, category: string, makeupDate: ?string,
     *     raisedByHr: bool}> by date
     */
    public function getActiveExceptionsByDate(int $empNumber, string $from, string $to): array
    {
        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            'SELECT id, date, status, category, makeup_date, raised_by_hr FROM ohrm_wfo_exception WHERE emp_number = ?'
            . ' AND date BETWEEN ? AND ? AND status IN (?, ?, ?) ORDER BY date, id',
            [$empNumber, $from, $to, ...WfoException::ACTIVE_STATUSES]
        );
        $exceptions = [];
        foreach ($rows as $row) {
            $exceptions[$row['date']] = [
                'id' => (int)$row['id'],
                'status' => $row['status'],
                'category' => $row['category'],
                'makeupDate' => $row['makeup_date'],
                'raisedByHr' => (bool)$row['raised_by_hr'],
            ];
        }
        return $exceptions;
    }

    /**
     * @return string[] make-up dates named by the employee's approved make-up exceptions, after $after up to
     *     $until, ascending
     */
    public function getApprovedMakeupDates(int $empNumber, string $after, string $until): array
    {
        return $this->getEntityManager()->getConnection()->fetchFirstColumn(
            'SELECT DISTINCT makeup_date FROM ohrm_wfo_exception WHERE emp_number = ? AND status = ?'
            . ' AND makeup_date > ? AND makeup_date <= ? ORDER BY makeup_date',
            [$empNumber, WfoException::STATUS_APPROVED_MAKEUP, $after, $until]
        );
    }

    public function hasDayResults(int $empNumber): bool
    {
        return $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT 1 FROM ohrm_wfo_day_result WHERE emp_number = ? LIMIT 1',
            [$empNumber]
        ) !== false;
    }

    /**
     * The employee's active exceptions dated from..to, oldest first (a home-town approval cancels them)
     * @return WfoException[]
     */
    public function getActiveExceptionsIn(int $empNumber, string $from, string $to): array
    {
        return $this->createQueryBuilder(WfoException::class, 'exception')
            ->andWhere('exception.employee = :empNumber')
            ->setParameter('empNumber', $empNumber)
            ->andWhere('exception.date BETWEEN :from AND :to')
            ->setParameter('from', $from)
            ->setParameter('to', $to)
            ->andWhere('exception.status IN (:statuses)')
            ->setParameter('statuses', WfoException::ACTIVE_STATUSES)
            ->addOrderBy('exception.date', 'ASC')
            ->getQuery()
            ->execute();
    }

    /**
     * The employee's active exceptions dated outside from..to that name a make-up date inside it, by make-up date
     * (a home-town approval releases those dates)
     * @return WfoException[]
     */
    public function getActiveExceptionsWithMakeupIn(int $empNumber, string $from, string $to): array
    {
        return $this->createQueryBuilder(WfoException::class, 'exception')
            ->andWhere('exception.employee = :empNumber')
            ->setParameter('empNumber', $empNumber)
            ->andWhere('exception.makeupDate BETWEEN :from AND :to')
            ->andWhere('exception.date NOT BETWEEN :from AND :to')
            ->setParameter('from', $from)
            ->setParameter('to', $to)
            ->andWhere('exception.status IN (:statuses)')
            ->setParameter('statuses', WfoException::ACTIVE_STATUSES)
            ->addOrderBy('exception.makeupDate', 'ASC')
            ->getQuery()
            ->execute();
    }

    private function countActive(int $empNumber, string $field, DateTimeInterface $date, ?int $excludeId): int
    {
        $q = $this->createQueryBuilder(WfoException::class, 'exception')
            ->select('COUNT(exception.id)')
            ->andWhere('exception.employee = :empNumber')
            ->setParameter('empNumber', $empNumber)
            ->andWhere("exception.$field = :date")
            ->setParameter('date', $date, Types::DATE_MUTABLE)
            ->andWhere('exception.status IN (:statuses)')
            ->setParameter('statuses', WfoException::ACTIVE_STATUSES);
        if ($excludeId !== null) {
            $q->andWhere('exception.id != :excludeId')->setParameter('excludeId', $excludeId);
        }
        return (int)$q->getQuery()->getSingleScalarResult();
    }
}
