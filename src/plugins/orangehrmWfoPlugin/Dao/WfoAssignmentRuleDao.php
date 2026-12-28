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
use OrangeHRM\Entity\EmpLocations;
use OrangeHRM\Entity\Employee;
use OrangeHRM\Entity\Subunit;
use OrangeHRM\Entity\WfoAssignment;
use OrangeHRM\Entity\WfoAssignmentRule;

/**
 * Fork patch (WFO)
 */
class WfoAssignmentRuleDao extends BaseDao
{
    /**
     * @return WfoAssignmentRule[] by sort order
     */
    public function getRules(): array
    {
        return $this->createQueryBuilder(WfoAssignmentRule::class, 'rule')
            ->leftJoin('rule.policy', 'policy')
            ->addSelect('policy')
            ->addOrderBy('rule.sortOrder', 'ASC')
            ->addOrderBy('rule.id', 'ASC')
            ->getQuery()
            ->execute();
    }

    public function getRuleById(int $id): ?WfoAssignmentRule
    {
        return $this->getRepository(WfoAssignmentRule::class)->find($id);
    }

    public function getMaxSortOrder(): int
    {
        return (int)$this->createQueryBuilder(WfoAssignmentRule::class, 'rule')
            ->select('MAX(rule.sortOrder)')
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function saveRule(WfoAssignmentRule $rule): WfoAssignmentRule
    {
        $this->persist($rule);
        return $rule;
    }

    public function deleteRule(WfoAssignmentRule $rule): void
    {
        $this->remove($rule);
    }

    /**
     * Which of the ids exist as rows of the entity (soft-deleted rows count)
     * @param class-string $entityClass
     * @param int[] $ids
     * @return int[]
     */
    public function getExistingIds(string $entityClass, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $q = $this->createQueryBuilder($entityClass, 'entity')->select('entity.id AS id');
        $q->andWhere($q->expr()->in('entity.id', ':ids'))->setParameter('ids', $ids);
        return array_map('intval', array_column($q->getQuery()->getArrayResult(), 'id'));
    }

    /**
     * Name ("First Last") and whether the employee is terminated, for the employees that exist
     * @param int[] $empNumbers
     * @return array<int, array{name: string, isPastEmployee: bool}> by employee number, ascending
     */
    public function getEmployeeSummaries(array $empNumbers): array
    {
        if ($empNumbers === []) {
            return [];
        }
        $q = $this->createQueryBuilder(Employee::class, 'employee')
            ->select(
                'employee.empNumber AS empNumber',
                'employee.firstName AS firstName',
                'employee.lastName AS lastName',
                'IDENTITY(employee.employeeTerminationRecord) AS terminationId'
            )
            ->orderBy('employee.empNumber', 'ASC');
        $q->andWhere($q->expr()->in('employee.empNumber', ':empNumbers'))->setParameter('empNumbers', $empNumbers);
        $summaries = [];
        foreach ($q->getQuery()->getArrayResult() as $row) {
            $summaries[(int)$row['empNumber']] = [
                'name' => trim($row['firstName'] . ' ' . $row['lastName']),
                'isPastEmployee' => $row['terminationId'] !== null,
            ];
        }
        return $summaries;
    }

    /**
     * @return array<int, array{lft: int, rgt: int}> by sub-unit id
     */
    public function getSubunitBounds(): array
    {
        $rows = $this->createQueryBuilder(Subunit::class, 'subunit')
            ->select('subunit.id AS id', 'subunit.lft AS lft', 'subunit.rgt AS rgt')
            ->getQuery()
            ->getArrayResult();
        $bounds = [];
        foreach ($rows as $row) {
            $bounds[(int)$row['id']] = ['lft' => (int)$row['lft'], 'rgt' => (int)$row['rgt']];
        }
        return $bounds;
    }

    /**
     * What the rules match on, for one employee, or for every current (not terminated) employee when null.
     * locationIds holds all of the employee's locations.
     *
     * @return array<int, array{empNumber: int, subunitLft: ?int, subunitRgt: ?int, jobTitleId: ?int,
     *     locationIds: int[]}> by employee number
     */
    public function getEmployeeFacts(?int $empNumber = null): array
    {
        $q = $this->createQueryBuilder(Employee::class, 'employee')
            ->leftJoin('employee.subDivision', 'subunit')
            ->select(
                'employee.empNumber AS empNumber',
                'subunit.lft AS subunitLft',
                'subunit.rgt AS subunitRgt',
                'IDENTITY(employee.jobTitle) AS jobTitleId'
            );
        if ($empNumber === null) {
            $q->andWhere('employee.employeeTerminationRecord IS NULL');
        } else {
            $q->andWhere('employee.empNumber = :empNumber')->setParameter('empNumber', $empNumber);
        }
        $toInt = fn ($value) => $value === null ? null : (int)$value;
        $facts = [];
        foreach ($q->getQuery()->getArrayResult() as $row) {
            $facts[(int)$row['empNumber']] = [
                'empNumber' => (int)$row['empNumber'],
                'subunitLft' => $toInt($row['subunitLft']),
                'subunitRgt' => $toInt($row['subunitRgt']),
                'jobTitleId' => $toInt($row['jobTitleId']),
                'locationIds' => [],
            ];
        }
        if ($facts === []) {
            return [];
        }

        $q = $this->createQueryBuilder(EmpLocations::class, 'empLocation')
            ->select('IDENTITY(empLocation.employee) AS empNumber', 'IDENTITY(empLocation.location) AS locationId');
        if ($empNumber !== null) {
            $q->andWhere('empLocation.employee = :empNumber')->setParameter('empNumber', $empNumber);
        }
        foreach ($q->getQuery()->getArrayResult() as $row) {
            if (isset($facts[(int)$row['empNumber']])) {
                $facts[(int)$row['empNumber']]['locationIds'][] = (int)$row['locationId'];
            }
        }
        return $facts;
    }

    /**
     * Every current (not terminated) employee, by last then first name
     * @return array<int, array{employeeId: ?string, name: string, subunit: ?string, jobTitle: ?string,
     *     joinedDate: ?string}> by employee number; joinedDate is Y-m-d
     */
    public function getCurrentEmployeeDetails(): array
    {
        $rows = $this->createQueryBuilder(Employee::class, 'employee')
            ->leftJoin('employee.subDivision', 'subunit')
            ->leftJoin('employee.jobTitle', 'jobTitle')
            ->select(
                'employee.empNumber AS empNumber',
                'employee.employeeId AS employeeId',
                'employee.firstName AS firstName',
                'employee.lastName AS lastName',
                'employee.joinedDate AS joinedDate',
                'subunit.name AS subunitName',
                'jobTitle.jobTitleName AS jobTitleName'
            )
            ->andWhere('employee.employeeTerminationRecord IS NULL')
            ->addOrderBy('employee.lastName', 'ASC')
            ->addOrderBy('employee.firstName', 'ASC')
            ->addOrderBy('employee.empNumber', 'ASC')
            ->getQuery()
            ->getArrayResult();
        $employees = [];
        foreach ($rows as $row) {
            $employees[(int)$row['empNumber']] = [
                'employeeId' => $row['employeeId'],
                'name' => $row['firstName'] . ' ' . $row['lastName'],
                'subunit' => $row['subunitName'],
                'jobTitle' => $row['jobTitleName'],
                'joinedDate' => $row['joinedDate'] === null ? null : $row['joinedDate']->format('Y-m-d'),
            ];
        }
        return $employees;
    }

    /**
     * How each assignment was made, from its latest history entry: 'rule' or 'default' when the assignment rules
     * made it (Apply Rules, a new employee's automatic policy), another source, or null when set by hand
     * @param int[] $assignmentIds
     * @return array<int, ?string> by assignment id; an id with no history is absent
     */
    public function getAssignmentSources(array $assignmentIds): array
    {
        if ($assignmentIds === []) {
            return [];
        }
        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            "SELECT history.entity_id AS id, JSON_UNQUOTE(JSON_EXTRACT(history.new_value, '$.source')) AS source
             FROM ohrm_wfo_history history
             JOIN (
                 SELECT MAX(latest.id) AS id FROM ohrm_wfo_history latest
                 WHERE latest.entity = 'assignment' AND latest.entity_id IN (:ids) AND latest.new_value IS NOT NULL
                 GROUP BY latest.entity_id
             ) newest ON newest.id = history.id",
            ['ids' => array_values($assignmentIds)],
            ['ids' => Connection::PARAM_INT_ARRAY]
        );
        $sources = [];
        foreach ($rows as $row) {
            $source = $row['source'];
            $sources[(int)$row['id']] = $source === null || $source === 'null' ? null : $source;
        }
        return $sources;
    }

    /**
     * Every assignment of the current employees, ascending by date
     * @return array<int, array{date: string, policyId: ?int, policyName: ?string}[]> by employee number; date is
     *     Y-m-d, a null policy is Exempt
     */
    public function getCurrentAssignments(): array
    {
        $rows = $this->createQueryBuilder(WfoAssignment::class, 'assignment')
            ->innerJoin('assignment.employee', 'employee')
            ->leftJoin('assignment.policy', 'policy')
            ->select(
                'employee.empNumber AS empNumber',
                'assignment.id AS id',
                'assignment.effectiveFrom AS effectiveFrom',
                'policy.id AS policyId',
                'policy.name AS policyName'
            )
            ->andWhere('employee.employeeTerminationRecord IS NULL')
            ->addOrderBy('assignment.effectiveFrom', 'ASC')
            ->getQuery()
            ->getArrayResult();
        $assignments = [];
        foreach ($rows as $row) {
            $assignments[(int)$row['empNumber']][] = [
                'id' => (int)$row['id'],
                'date' => $row['effectiveFrom']->format('Y-m-d'),
                'policyId' => $row['policyId'] === null ? null : (int)$row['policyId'],
                'policyName' => $row['policyName'],
            ];
        }
        return $assignments;
    }
}
