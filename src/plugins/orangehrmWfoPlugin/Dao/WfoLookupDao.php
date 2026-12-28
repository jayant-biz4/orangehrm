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
use OrangeHRM\Entity\EmploymentStatus;
use OrangeHRM\Entity\JobTitle;
use OrangeHRM\Entity\JobTitleSubunit;
use OrangeHRM\Entity\Location;
use OrangeHRM\Entity\OAuthClient;
use OrangeHRM\Entity\Subunit;
use OrangeHRM\Entity\User;

/**
 * Fork patch (WFO)
 * Read-only lists for the WFO pages, so WfoHr doesn't need access to the Admin and PIM APIs
 */
class WfoLookupDao extends BaseDao
{
    /**
     * With the sub-units each job title is used in (fork "job titles by sub-unit"); none means every sub-unit
     * @return array{id: int, name: string, subunitIds: int[]}[]
     */
    public function getJobTitles(): array
    {
        $jobTitles = $this->createQueryBuilder(JobTitle::class, 'jobTitle')
            ->select('jobTitle.id AS id', 'jobTitle.jobTitleName AS name')
            ->andWhere('jobTitle.isDeleted = :deleted')
            ->setParameter('deleted', false)
            ->addOrderBy('jobTitle.jobTitleName', 'ASC')
            ->getQuery()
            ->getArrayResult();
        $links = $this->createQueryBuilder(JobTitleSubunit::class, 'link')
            ->select('IDENTITY(link.jobTitle) AS jobTitleId', 'IDENTITY(link.subunit) AS subunitId')
            ->addOrderBy('subunitId', 'ASC')
            ->getQuery()
            ->getArrayResult();
        $subunitIds = [];
        foreach ($links as $link) {
            $subunitIds[(int)$link['jobTitleId']][] = (int)$link['subunitId'];
        }
        return array_map(
            fn (array $jobTitle) => $jobTitle + ['subunitIds' => $subunitIds[$jobTitle['id']] ?? []],
            $jobTitles
        );
    }

    /**
     * Tree order
     * @return array{id: int, name: string, level: int}[]
     */
    public function getSubunits(): array
    {
        return $this->createQueryBuilder(Subunit::class, 'subunit')
            ->select('subunit.id AS id', 'subunit.name AS name', 'subunit.level AS level')
            ->addOrderBy('subunit.lft', 'ASC')
            ->getQuery()
            ->getArrayResult();
    }

    /**
     * @return array{id: int, name: string}[]
     */
    public function getEmploymentStatuses(): array
    {
        return $this->createQueryBuilder(EmploymentStatus::class, 'status')
            ->select('status.id AS id', 'status.name AS name')
            ->addOrderBy('status.name', 'ASC')
            ->getQuery()
            ->getArrayResult();
    }

    /**
     * @return array{id: int, name: string}[]
     */
    public function getLocations(): array
    {
        return $this->createQueryBuilder(Location::class, 'location')
            ->select('location.id AS id', 'location.name AS name')
            ->addOrderBy('location.name', 'ASC')
            ->getQuery()
            ->getArrayResult();
    }

    /**
     * Employee number => user id, for users that can hold a WFO role: not deleted, not the service account of an
     * OAuth client. Only for the employees given, or for every employee when null.
     *
     * @param int[]|null $empNumbers
     * @return array<int, int>
     */
    public function getUserIdsByEmpNumber(?array $empNumbers = null): array
    {
        if ($empNumbers === []) {
            return [];
        }
        $q = $this->createQueryBuilder(User::class, 'user')
            ->select('IDENTITY(user.employee) AS empNumber', 'MIN(user.id) AS userId')
            ->andWhere('user.deleted = :deleted')
            ->setParameter('deleted', false)
            ->andWhere('user.employee IS NOT NULL')
            ->andWhere(
                'user.id NOT IN (SELECT client.clientCredentialsUserId FROM ' . OAuthClient::class
                . ' client WHERE client.clientCredentialsUserId IS NOT NULL)'
            )
            ->groupBy('user.employee');
        if ($empNumbers !== null) {
            $q->andWhere($q->expr()->in('user.employee', ':empNumbers'))
                ->setParameter('empNumbers', $empNumbers);
        }
        $map = [];
        foreach ($q->getQuery()->getArrayResult() as $row) {
            $map[(int)$row['empNumber']] = (int)$row['userId'];
        }
        return $map;
    }

    /**
     * Current employees matching every non-empty list; the ids inside one list are alternatives. A sub-unit includes
     * the sub-units below it.
     *
     * withoutSubunit: with subunitIds, also the employees that have no sub-unit (for the root sub-unit = all)
     *
     * @param array{subunitIds?: int[], jobTitleIds?: int[], empStatusIds?: int[], locationIds?: int[], withoutSubunit?: bool} $filters
     * @return int[] employee numbers, ascending
     */
    public function getCurrentEmpNumbersMatching(array $filters): array
    {
        $q = $this->createQueryBuilder(Employee::class, 'employee')
            ->select('DISTINCT employee.empNumber AS empNumber')
            ->andWhere('employee.employeeTerminationRecord IS NULL')
            ->addOrderBy('employee.empNumber', 'ASC');
        if (!empty($filters['subunitIds'])) {
            $q->leftJoin('employee.subDivision', 'subunit')
                ->andWhere(
                    ($filters['withoutSubunit'] ?? false ? 'subunit.id IS NULL OR ' : '')
                    . 'EXISTS (SELECT parent.id FROM ' . Subunit::class . ' parent WHERE parent.id IN (:subunitIds)'
                    . ' AND subunit.lft BETWEEN parent.lft AND parent.rgt)'
                )
                ->setParameter('subunitIds', $filters['subunitIds']);
        }
        if (!empty($filters['jobTitleIds'])) {
            $q->andWhere($q->expr()->in('IDENTITY(employee.jobTitle)', ':jobTitleIds'))
                ->setParameter('jobTitleIds', $filters['jobTitleIds']);
        }
        if (!empty($filters['empStatusIds'])) {
            $q->andWhere($q->expr()->in('IDENTITY(employee.empStatus)', ':empStatusIds'))
                ->setParameter('empStatusIds', $filters['empStatusIds']);
        }
        if (!empty($filters['locationIds'])) {
            $q->innerJoin('employee.locations', 'location')
                ->andWhere($q->expr()->in('location.id', ':locationIds'))
                ->setParameter('locationIds', $filters['locationIds']);
        }
        return array_map('intval', array_column($q->getQuery()->getArrayResult(), 'empNumber'));
    }
}
