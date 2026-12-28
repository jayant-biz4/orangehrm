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
use OrangeHRM\Entity\Employee;
use OrangeHRM\Entity\Module;
use OrangeHRM\Entity\WfoAssignment;
use OrangeHRM\Entity\WfoClientPosting;
use OrangeHRM\Entity\WfoCorrection;
use OrangeHRM\Entity\User;
use OrangeHRM\Entity\WfoSchedule;
use OrangeHRM\Entity\WorkWeek;
use OrangeHRM\Wfo\Dto\WfoAssignmentSearchFilterParams;

class WfoEmployeeSetupDao extends BaseDao
{
    /**
     * The assignment with the greatest effective_from on or before the date
     */
    public function getAssignmentOn(int $empNumber, DateTimeInterface $date): ?WfoAssignment
    {
        $q = $this->createQueryBuilder(WfoAssignment::class, 'assignment')
            ->andWhere('assignment.employee = :empNumber')
            ->setParameter('empNumber', $empNumber)
            ->andWhere('assignment.effectiveFrom <= :date')
            ->setParameter('date', $date, Types::DATE_MUTABLE)
            ->addOrderBy('assignment.effectiveFrom', 'DESC')
            ->setMaxResults(1);
        return $q->getQuery()->getOneOrNullResult();
    }

    /**
     * The assignment with the smallest effective_from after the date
     */
    public function getNextAssignmentAfter(int $empNumber, DateTimeInterface $date): ?WfoAssignment
    {
        $q = $this->createQueryBuilder(WfoAssignment::class, 'assignment')
            ->andWhere('assignment.employee = :empNumber')
            ->setParameter('empNumber', $empNumber)
            ->andWhere('assignment.effectiveFrom > :date')
            ->setParameter('date', $date, Types::DATE_MUTABLE)
            ->addOrderBy('assignment.effectiveFrom', 'ASC')
            ->setMaxResults(1);
        return $q->getQuery()->getOneOrNullResult();
    }

    /**
     * The schedule with the greatest effective_from on or before the date
     */
    public function getScheduleOn(int $empNumber, DateTimeInterface $date): ?WfoSchedule
    {
        $q = $this->createQueryBuilder(WfoSchedule::class, 'schedule')
            ->andWhere('schedule.employee = :empNumber')
            ->setParameter('empNumber', $empNumber)
            ->andWhere('schedule.effectiveFrom <= :date')
            ->setParameter('date', $date, Types::DATE_MUTABLE)
            ->addOrderBy('schedule.effectiveFrom', 'DESC')
            ->setMaxResults(1);
        return $q->getQuery()->getOneOrNullResult();
    }

    /**
     * @return WfoAssignment[] newest first
     */
    public function getAssignments(int $empNumber): array
    {
        $q = $this->createQueryBuilder(WfoAssignment::class, 'assignment')
            ->andWhere('assignment.employee = :empNumber')
            ->setParameter('empNumber', $empNumber)
            ->addOrderBy('assignment.effectiveFrom', 'DESC');
        return $q->getQuery()->execute();
    }

    /**
     * Fork patch (WFO evaluation): every assignment of the employees, by employee then effective_from
     * @param int[] $empNumbers
     * @return WfoAssignment[]
     */
    public function getAssignmentsOf(array $empNumbers): array
    {
        return $this->getRowsOf(WfoAssignment::class, 'effectiveFrom', $empNumbers);
    }

    /**
     * Fork patch (WFO evaluation): every schedule of the employees, by employee then effective_from
     * @param int[] $empNumbers
     * @return WfoSchedule[]
     */
    public function getSchedulesOf(array $empNumbers): array
    {
        return $this->getRowsOf(WfoSchedule::class, 'effectiveFrom', $empNumbers);
    }

    /**
     * Fork patch (WFO evaluation): every client posting of the employees, by employee then from_date
     * @param int[] $empNumbers
     * @return WfoClientPosting[]
     */
    public function getPostingsOf(array $empNumbers): array
    {
        return $this->getRowsOf(WfoClientPosting::class, 'fromDate', $empNumbers);
    }

    private function getRowsOf(string $entityClass, string $dateField, array $empNumbers): array
    {
        if ($empNumbers === []) {
            return [];
        }
        $q = $this->createQueryBuilder($entityClass, 'row');
        return $q->andWhere($q->expr()->in('row.employee', ':empNumbers'))
            ->setParameter('empNumbers', array_values($empNumbers))
            ->addOrderBy('row.employee', 'ASC')
            ->addOrderBy('row.' . $dateField, 'ASC')
            ->getQuery()
            ->execute();
    }

    /**
     * Every assignment of current employees, by last then first name, each employee's newest first
     * @return WfoAssignment[]
     */
    public function getAssignmentList(WfoAssignmentSearchFilterParams $filterParams): array
    {
        $q = $this->getAssignmentListQueryBuilder()
            ->addOrderBy('employee.lastName', 'ASC')
            ->addOrderBy('employee.firstName', 'ASC')
            ->addOrderBy('employee.empNumber', 'ASC')
            ->addOrderBy('assignment.effectiveFrom', 'DESC');
        if ($filterParams->getLimit() > 0) {
            $q->setFirstResult($filterParams->getOffset())->setMaxResults($filterParams->getLimit());
        }
        return $q->getQuery()->execute();
    }

    public function getAssignmentListCount(WfoAssignmentSearchFilterParams $filterParams): int
    {
        return (int)$this->getAssignmentListQueryBuilder()
            ->select('COUNT(assignment.id)')
            ->getQuery()
            ->getSingleScalarResult();
    }

    private function getAssignmentListQueryBuilder(): QueryBuilder
    {
        return $this->createQueryBuilder(WfoAssignment::class, 'assignment')
            ->innerJoin('assignment.employee', 'employee')
            ->andWhere('employee.employeeTerminationRecord IS NULL');
    }

    /**
     * @return WfoSchedule[] newest first
     */
    public function getSchedules(int $empNumber): array
    {
        $q = $this->createQueryBuilder(WfoSchedule::class, 'schedule')
            ->andWhere('schedule.employee = :empNumber')
            ->setParameter('empNumber', $empNumber)
            ->addOrderBy('schedule.effectiveFrom', 'DESC');
        return $q->getQuery()->execute();
    }

    /**
     * Postings that overlap from..to (inclusive); a null `to` means open-ended
     *
     * @return WfoClientPosting[]
     */
    public function getPostingsOverlapping(
        int $empNumber,
        DateTimeInterface $from,
        ?DateTimeInterface $to,
        ?int $excludeId = null
    ): array {
        $q = $this->createQueryBuilder(WfoClientPosting::class, 'posting')
            ->andWhere('posting.employee = :empNumber')
            ->setParameter('empNumber', $empNumber)
            ->andWhere('posting.toDate IS NULL OR posting.toDate >= :from')
            ->setParameter('from', $from, Types::DATE_MUTABLE)
            ->addOrderBy('posting.fromDate', 'ASC');
        if ($to !== null) {
            $q->andWhere('posting.fromDate <= :to')
                ->setParameter('to', $to, Types::DATE_MUTABLE);
        }
        if ($excludeId !== null) {
            $q->andWhere('posting.id != :excludeId')
                ->setParameter('excludeId', $excludeId);
        }
        return $q->getQuery()->execute();
    }

    public function isWfoModuleEnabled(): bool
    {
        $module = $this->getRepository(Module::class)->findOneBy(['name' => 'wfo']);
        return $module !== null && $module->getStatus();
    }

    /**
     * @param string[] $employeeIds
     * @return Employee[] the current (not past, not purged) employees with these Employee Ids
     */
    public function getCurrentEmployeesByEmployeeIds(array $employeeIds): array
    {
        $employeeIds = array_values(array_unique(array_filter($employeeIds, fn ($id) => $id !== '')));
        if ($employeeIds === []) {
            return [];
        }
        return $this->createQueryBuilder(Employee::class, 'employee')
            ->andWhere('employee.employeeId IN (:employeeIds)')
            ->setParameter('employeeIds', $employeeIds)
            ->andWhere('employee.employeeTerminationRecord IS NULL')
            ->andWhere('employee.purgedAt IS NULL')
            ->getQuery()
            ->execute();
    }

    /**
     * Current employees (not past, not purged) by last then first name, with job title and sub-unit names
     * @param int[]|null $empNumbers null: everybody
     * @return array{empNumber: int, employeeId: string|null, firstName: string, lastName: string, jobTitle: string|null, subunit: string|null, subunitLft: int|null, subunitRgt: int|null}[]
     */
    public function getScheduleEmployeeRows(?array $empNumbers): array
    {
        if ($empNumbers === []) {
            return [];
        }
        $q = $this->createQueryBuilder(Employee::class, 'employee')
            ->select(
                'employee.empNumber AS empNumber',
                'employee.employeeId AS employeeId',
                'employee.firstName AS firstName',
                'employee.lastName AS lastName',
                'jt.jobTitleName AS jobTitle',
                'su.name AS subunit',
                'su.lft AS subunitLft',
                'su.rgt AS subunitRgt'
            )
            ->leftJoin('employee.jobTitle', 'jt')
            ->leftJoin('employee.subDivision', 'su')
            ->andWhere('employee.employeeTerminationRecord IS NULL')
            ->andWhere('employee.purgedAt IS NULL')
            ->addOrderBy('employee.lastName', 'ASC')
            ->addOrderBy('employee.firstName', 'ASC')
            ->addOrderBy('employee.empNumber', 'ASC');
        if ($empNumbers !== null) {
            $q->andWhere($q->expr()->in('employee.empNumber', ':empNumbers'))
                ->setParameter('empNumbers', array_values($empNumbers));
        }
        return array_map(function (array $row) {
            $row['empNumber'] = (int)$row['empNumber'];
            $row['subunitLft'] = $row['subunitLft'] === null ? null : (int)$row['subunitLft'];
            $row['subunitRgt'] = $row['subunitRgt'] === null ? null : (int)$row['subunitRgt'];
            return $row;
        }, $q->getQuery()->getArrayResult());
    }

    /**
     * @param int[] $empNumbers
     * @return array<int, string[]> location names by employee number, each sorted
     */
    public function getLocationNamesOf(array $empNumbers): array
    {
        if ($empNumbers === []) {
            return [];
        }
        $q = $this->createQueryBuilder(Employee::class, 'employee')
            ->select('employee.empNumber AS empNumber', 'location.name AS name')
            ->innerJoin('employee.locations', 'location')
            ->addOrderBy('location.name', 'ASC');
        $q->andWhere($q->expr()->in('employee.empNumber', ':empNumbers'))
            ->setParameter('empNumbers', array_values($empNumbers));
        $names = [];
        foreach ($q->getQuery()->getArrayResult() as $row) {
            $names[(int)$row['empNumber']][] = $row['name'];
        }
        return $names;
    }

    /**
     * @param int[] $userIds
     * @return array<int, string> "First Last" of the user's employee, by user id (users without an employee are left out)
     */
    public function getUserEmployeeNames(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }
        $q = $this->createQueryBuilder(User::class, 'user')
            ->select('user.id AS id', 'employee.firstName AS firstName', 'employee.lastName AS lastName')
            ->innerJoin('user.employee', 'employee');
        $q->andWhere($q->expr()->in('user.id', ':userIds'))
            ->setParameter('userIds', array_values($userIds));
        $names = [];
        foreach ($q->getQuery()->getArrayResult() as $row) {
            $names[(int)$row['id']] = trim($row['firstName'] . ' ' . $row['lastName']);
        }
        return $names;
    }

    public function getEmployee(int $empNumber): ?Employee
    {
        return $this->getRepository(Employee::class)->find($empNumber);
    }

    /**
     * The assignment starting exactly on the date
     */
    public function getAssignmentFrom(int $empNumber, DateTimeInterface $date): ?WfoAssignment
    {
        return $this->createQueryBuilder(WfoAssignment::class, 'assignment')
            ->andWhere('assignment.employee = :empNumber')
            ->setParameter('empNumber', $empNumber)
            ->andWhere('assignment.effectiveFrom = :date')
            ->setParameter('date', $date, Types::DATE_MUTABLE)
            ->getQuery()
            ->getOneOrNullResult();
    }

    public function saveAssignment(WfoAssignment $assignment): WfoAssignment
    {
        $this->persist($assignment);
        return $assignment;
    }

    /**
     * The schedule starting exactly on the date
     */
    public function getScheduleFrom(int $empNumber, DateTimeInterface $date): ?WfoSchedule
    {
        return $this->createQueryBuilder(WfoSchedule::class, 'schedule')
            ->andWhere('schedule.employee = :empNumber')
            ->setParameter('empNumber', $empNumber)
            ->andWhere('schedule.effectiveFrom = :date')
            ->setParameter('date', $date, Types::DATE_MUTABLE)
            ->getQuery()
            ->getOneOrNullResult();
    }

    public function saveSchedule(WfoSchedule $schedule): WfoSchedule
    {
        $this->persist($schedule);
        return $schedule;
    }

    /**
     * The organisation's work week (the row without an operational country)
     */
    public function getWorkWeek(): ?WorkWeek
    {
        return $this->createQueryBuilder(WorkWeek::class, 'workWeek')
            ->andWhere('workWeek.operationalCountry IS NULL')
            ->addOrderBy('workWeek.id', 'ASC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * @return WfoClientPosting[] newest first
     */
    public function getPostings(int $empNumber): array
    {
        return $this->createQueryBuilder(WfoClientPosting::class, 'posting')
            ->andWhere('posting.employee = :empNumber')
            ->setParameter('empNumber', $empNumber)
            ->addOrderBy('posting.fromDate', 'DESC')
            ->getQuery()
            ->execute();
    }

    /**
     * Postings of one employee or of everyone, filtered by status against $today, newest from date first
     * @param string $status current|upcoming|past|all
     * @return WfoClientPosting[]
     */
    public function getPostingList(
        ?int $empNumber,
        string $status,
        DateTimeInterface $today,
        int $limit,
        int $offset
    ): array {
        $q = $this->getPostingListQueryBuilder($empNumber, $status, $today)
            ->leftJoin('employee.employeeTerminationRecord', 'terminationRecord')
            ->addSelect('employee', 'terminationRecord')
            ->addOrderBy('posting.fromDate', 'DESC')
            ->addOrderBy('posting.id', 'DESC')
            ->setFirstResult($offset);
        if ($limit > 0) {
            $q->setMaxResults($limit);
        }
        return $q->getQuery()->execute();
    }

    public function getPostingCount(?int $empNumber, string $status, DateTimeInterface $today): int
    {
        return (int)$this->getPostingListQueryBuilder($empNumber, $status, $today)
            ->select('COUNT(posting.id)')
            ->getQuery()
            ->getSingleScalarResult();
    }

    private function getPostingListQueryBuilder(?int $empNumber, string $status, DateTimeInterface $today): QueryBuilder
    {
        $q = $this->createQueryBuilder(WfoClientPosting::class, 'posting')
            ->join('posting.employee', 'employee');
        if ($empNumber !== null) {
            $q->andWhere('posting.employee = :empNumber')->setParameter('empNumber', $empNumber);
        }
        if ($status === 'current') {
            $q->andWhere('posting.fromDate <= :today')
                ->andWhere($q->expr()->orX('posting.toDate IS NULL', 'posting.toDate >= :today'));
        } elseif ($status === 'upcoming') {
            $q->andWhere('posting.fromDate > :today');
        } elseif ($status === 'past') {
            $q->andWhere('posting.toDate < :today');
        }
        if ($status !== 'all') {
            $q->setParameter('today', $today, Types::DATE_MUTABLE);
        }
        return $q;
    }

    public function getPostingById(int $id): ?WfoClientPosting
    {
        return $this->getRepository(WfoClientPosting::class)->find($id);
    }

    public function savePosting(WfoClientPosting $posting): WfoClientPosting
    {
        $this->persist($posting);
        return $posting;
    }

    public function deletePosting(WfoClientPosting $posting): void
    {
        $this->remove($posting);
    }

    public function getAssignmentById(int $id): ?WfoAssignment
    {
        return $this->getRepository(WfoAssignment::class)->find($id);
    }

    public function deleteAssignment(WfoAssignment $assignment): void
    {
        $this->remove($assignment);
    }

    /**
     * @return WfoCorrection[] newest first, within the dates when given
     */
    public function getCorrections(int $empNumber, ?DateTimeInterface $from, ?DateTimeInterface $to): array
    {
        $q = $this->createQueryBuilder(WfoCorrection::class, 'correction')
            ->andWhere('correction.employee = :empNumber')
            ->setParameter('empNumber', $empNumber)
            ->addOrderBy('correction.date', 'DESC');
        if ($from !== null) {
            $q->andWhere('correction.date >= :from')->setParameter('from', $from, Types::DATE_MUTABLE);
        }
        if ($to !== null) {
            $q->andWhere('correction.date <= :to')->setParameter('to', $to, Types::DATE_MUTABLE);
        }
        return $q->getQuery()->execute();
    }

    public function getCorrectionOn(int $empNumber, DateTimeInterface $date): ?WfoCorrection
    {
        return $this->createQueryBuilder(WfoCorrection::class, 'correction')
            ->andWhere('correction.employee = :empNumber')
            ->setParameter('empNumber', $empNumber)
            ->andWhere('correction.date = :date')
            ->setParameter('date', $date, Types::DATE_MUTABLE)
            ->getQuery()
            ->getOneOrNullResult();
    }

    public function getCorrectionById(int $id): ?WfoCorrection
    {
        return $this->getRepository(WfoCorrection::class)->find($id);
    }

    public function saveCorrection(WfoCorrection $correction): WfoCorrection
    {
        $this->persist($correction);
        return $correction;
    }

    public function deleteCorrection(WfoCorrection $correction): void
    {
        $this->remove($correction);
    }
}
