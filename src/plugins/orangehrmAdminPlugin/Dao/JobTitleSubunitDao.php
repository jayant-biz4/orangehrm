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

namespace OrangeHRM\Admin\Dao;

use OrangeHRM\Core\Dao\BaseDao;
use OrangeHRM\Entity\Employee;
use OrangeHRM\Entity\JobTitle;
use OrangeHRM\Entity\JobTitleSubunit;
use OrangeHRM\Entity\Subunit;

/**
 * Fork patch (job title sub-units)
 */
class JobTitleSubunitDao extends BaseDao
{
    /**
     * @return Subunit[] the sub-units the job title is linked to, by name
     */
    public function getSubunits(int $jobTitleId): array
    {
        return $this->createQueryBuilder(Subunit::class, 'subunit')
            ->innerJoin(JobTitleSubunit::class, 'link', 'WITH', 'link.subunit = subunit')
            ->andWhere('link.jobTitle = :jobTitleId')
            ->setParameter('jobTitleId', $jobTitleId)
            ->addOrderBy('subunit.name', 'ASC')
            ->getQuery()
            ->execute();
    }

    /**
     * @param int[] $jobTitleIds
     * @return array<int, array{id: int, name: string}[]> for each of the job titles with sub-units, its sub-units by
     *     name
     */
    public function getSubunitsByJobTitle(array $jobTitleIds): array
    {
        if ($jobTitleIds === []) {
            return [];
        }
        $rows = $this->createQueryBuilder(JobTitleSubunit::class, 'link')
            ->select('IDENTITY(link.jobTitle) AS jobTitleId', 'subunit.id AS id', 'subunit.name AS name')
            ->innerJoin('link.subunit', 'subunit')
            ->andWhere('link.jobTitle IN (:jobTitleIds)')
            ->setParameter('jobTitleIds', $jobTitleIds)
            ->addOrderBy('subunit.name', 'ASC')
            ->getQuery()
            ->getArrayResult();
        $subunits = [];
        foreach ($rows as $row) {
            $subunits[(int)$row['jobTitleId']][] = ['id' => (int)$row['id'], 'name' => $row['name']];
        }
        return $subunits;
    }

    /**
     * Saves the job title and, unless $subunitIds is null, replaces its sub-units, in one transaction
     * @param int[]|null $subunitIds
     */
    public function saveJobTitleWithSubunits(JobTitle $jobTitle, ?array $subunitIds): JobTitle
    {
        $this->beginTransaction();
        try {
            $this->persist($jobTitle);
            if ($subunitIds !== null) {
                $this->createQueryBuilder(JobTitleSubunit::class, 'link')
                    ->delete()
                    ->andWhere('link.jobTitle = :jobTitleId')
                    ->setParameter('jobTitleId', $jobTitle->getId())
                    ->getQuery()
                    ->execute();
                foreach (array_unique($subunitIds) as $subunitId) {
                    $link = new JobTitleSubunit();
                    $link->setJobTitle($jobTitle);
                    $link->setSubunit($this->getEntityManager()->getReference(Subunit::class, $subunitId));
                    $this->getEntityManager()->persist($link);
                }
                $this->getEntityManager()->flush();
            }
            $this->commitTransaction();
            return $jobTitle;
        } catch (\Throwable $e) {
            $this->rollBackTransaction();
            throw $e;
        }
    }

    /**
     * Whether the job title is used in the sub-unit: true for a job title without sub-units
     */
    public function isAllowed(int $jobTitleId, int $subunitId): bool
    {
        $allowed = $this->getAllowedSubunitIdsByJobTitle([$jobTitleId])[$jobTitleId] ?? null;
        return $allowed === null || in_array($subunitId, $allowed, true);
    }

    /**
     * @param int[]|null $jobTitleIds null for all
     * @return array<int, int[]> for each job title with sub-units, the ids of those sub-units
     */
    public function getAllowedSubunitIdsByJobTitle(?array $jobTitleIds = null): array
    {
        $q = $this->createQueryBuilder(JobTitleSubunit::class, 'link')
            ->select('IDENTITY(link.jobTitle) AS jobTitleId', 'IDENTITY(link.subunit) AS subunitId');
        if ($jobTitleIds !== null) {
            $q->andWhere('link.jobTitle IN (:jobTitleIds)')
                ->setParameter('jobTitleIds', $jobTitleIds);
        }
        $allowed = [];
        foreach ($q->getQuery()->getArrayResult() as $row) {
            $allowed[(int)$row['jobTitleId']][] = (int)$row['subunitId'];
        }
        return $allowed;
    }

    /**
     * @return Employee[] current employees with the job title whose sub-unit is not allowed for it, by name
     */
    public function getEmployeesOutsideSubunits(int $jobTitleId): array
    {
        $allowed = $this->getAllowedSubunitIdsByJobTitle([$jobTitleId])[$jobTitleId] ?? null;
        if ($allowed === null) {
            return [];
        }
        return $this->createQueryBuilder(Employee::class, 'employee')
            ->andWhere('employee.jobTitle = :jobTitleId')
            ->setParameter('jobTitleId', $jobTitleId)
            ->andWhere('employee.subDivision IS NOT NULL')
            ->andWhere('employee.subDivision NOT IN (:allowed)')
            ->setParameter('allowed', $allowed)
            ->andWhere('employee.employeeTerminationRecord IS NULL')
            ->andWhere('employee.purgedAt IS NULL')
            ->addOrderBy('employee.firstName', 'ASC')
            ->addOrderBy('employee.lastName', 'ASC')
            ->getQuery()
            ->execute();
    }
}
