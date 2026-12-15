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
use OrangeHRM\Entity\EmpLocations;
use OrangeHRM\Entity\Employee;
use OrangeHRM\Entity\Subunit;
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
     * An employee with several locations is matched on the lowest location id.
     *
     * @return array<int, array{subunitLft: ?int, subunitRgt: ?int, jobTitleId: ?int, locationId: ?int, empStatusId: ?int}>
     *     by employee number
     */
    public function getEmployeeFacts(?int $empNumber = null): array
    {
        $q = $this->createQueryBuilder(Employee::class, 'employee')
            ->leftJoin('employee.subDivision', 'subunit')
            ->select(
                'employee.empNumber AS empNumber',
                'subunit.lft AS subunitLft',
                'subunit.rgt AS subunitRgt',
                'IDENTITY(employee.jobTitle) AS jobTitleId',
                'IDENTITY(employee.empStatus) AS empStatusId'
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
                'subunitLft' => $toInt($row['subunitLft']),
                'subunitRgt' => $toInt($row['subunitRgt']),
                'jobTitleId' => $toInt($row['jobTitleId']),
                'locationId' => null,
                'empStatusId' => $toInt($row['empStatusId']),
            ];
        }
        if ($facts === []) {
            return [];
        }

        $q = $this->createQueryBuilder(EmpLocations::class, 'empLocation')
            ->innerJoin('empLocation.location', 'location')
            ->select('IDENTITY(empLocation.employee) AS empNumber', 'MIN(location.id) AS locationId')
            ->groupBy('empLocation.employee');
        if ($empNumber !== null) {
            $q->andWhere('empLocation.employee = :empNumber')->setParameter('empNumber', $empNumber);
        }
        foreach ($q->getQuery()->getArrayResult() as $row) {
            if (isset($facts[(int)$row['empNumber']])) {
                $facts[(int)$row['empNumber']]['locationId'] = (int)$row['locationId'];
            }
        }
        return $facts;
    }
}
