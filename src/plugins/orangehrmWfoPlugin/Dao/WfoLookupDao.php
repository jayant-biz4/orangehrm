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
use OrangeHRM\Entity\EmploymentStatus;
use OrangeHRM\Entity\JobTitle;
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
     * @return array{id: int, name: string}[]
     */
    public function getJobTitles(): array
    {
        return $this->createQueryBuilder(JobTitle::class, 'jobTitle')
            ->select('jobTitle.id AS id', 'jobTitle.jobTitleName AS name')
            ->andWhere('jobTitle.isDeleted = :deleted')
            ->setParameter('deleted', false)
            ->addOrderBy('jobTitle.jobTitleName', 'ASC')
            ->getQuery()
            ->getArrayResult();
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
}
