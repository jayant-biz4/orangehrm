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
use OrangeHRM\Core\Dao\BaseDao;
use OrangeHRM\Entity\JobTitle;
use OrangeHRM\Entity\WfoAssignment;
use OrangeHRM\Entity\WfoJobTitleDefault;
use OrangeHRM\Entity\WfoPolicy;
use OrangeHRM\Entity\WfoPolicyVersion;

class WfoPolicyDao extends BaseDao
{
    /**
     * @return WfoPolicy[]
     */
    public function getPolicies(bool $activeOnly = false): array
    {
        $q = $this->createQueryBuilder(WfoPolicy::class, 'policy')
            ->addOrderBy('policy.name', 'ASC');
        if ($activeOnly) {
            $q->andWhere('policy.active = :active')
                ->setParameter('active', true);
        }
        return $q->getQuery()->execute();
    }

    /**
     * The version with the greatest effective_from on or before the date
     */
    public function getPolicyVersionOn(int $policyId, DateTimeInterface $date): ?WfoPolicyVersion
    {
        $q = $this->createQueryBuilder(WfoPolicyVersion::class, 'version')
            ->andWhere('version.policy = :policyId')
            ->setParameter('policyId', $policyId)
            ->andWhere('version.effectiveFrom <= :date')
            ->setParameter('date', $date, Types::DATE_MUTABLE)
            ->addOrderBy('version.effectiveFrom', 'DESC')
            ->setMaxResults(1);
        return $q->getQuery()->getOneOrNullResult();
    }

    /**
     * Whether any assignment or job title default refers to the policy
     */
    public function isPolicyInUse(int $policyId): bool
    {
        foreach ([WfoAssignment::class, WfoJobTitleDefault::class] as $entityClass) {
            $count = $this->createQueryBuilder($entityClass, 'entity')
                ->select('COUNT(entity.policy)')
                ->andWhere('entity.policy = :policyId')
                ->setParameter('policyId', $policyId)
                ->getQuery()
                ->getSingleScalarResult();
            if ($count > 0) {
                return true;
            }
        }
        return false;
    }

    public function getPolicyById(int $id): ?WfoPolicy
    {
        return $this->getRepository(WfoPolicy::class)->find($id);
    }

    public function isPolicyNameTaken(string $name, ?int $exceptId = null): bool
    {
        $q = $this->createQueryBuilder(WfoPolicy::class, 'policy')
            ->select('COUNT(policy.id)')
            ->andWhere('policy.name = :name')
            ->setParameter('name', $name);
        if ($exceptId !== null) {
            $q->andWhere('policy.id != :exceptId')->setParameter('exceptId', $exceptId);
        }
        return $q->getQuery()->getSingleScalarResult() > 0;
    }

    public function savePolicy(WfoPolicy $policy): WfoPolicy
    {
        $this->persist($policy);
        return $policy;
    }

    public function deletePolicy(WfoPolicy $policy): void
    {
        $this->remove($policy);
    }

    /**
     * @return WfoPolicyVersion[] latest effective_from first
     */
    public function getPolicyVersions(int $policyId): array
    {
        return $this->createQueryBuilder(WfoPolicyVersion::class, 'version')
            ->andWhere('version.policy = :policyId')
            ->setParameter('policyId', $policyId)
            ->addOrderBy('version.effectiveFrom', 'DESC')
            ->getQuery()
            ->execute();
    }

    /**
     * Fork patch (WFO evaluation): every version of the policies, by policy then effective_from
     * @param int[] $policyIds
     * @return WfoPolicyVersion[]
     */
    public function getPolicyVersionsOf(array $policyIds): array
    {
        if ($policyIds === []) {
            return [];
        }
        $q = $this->createQueryBuilder(WfoPolicyVersion::class, 'version');
        return $q->andWhere($q->expr()->in('version.policy', ':policyIds'))
            ->setParameter('policyIds', array_values($policyIds))
            ->addOrderBy('version.policy', 'ASC')
            ->addOrderBy('version.effectiveFrom', 'ASC')
            ->getQuery()
            ->execute();
    }

    public function getPolicyVersionById(int $id): ?WfoPolicyVersion
    {
        return $this->getRepository(WfoPolicyVersion::class)->find($id);
    }

    public function savePolicyVersion(WfoPolicyVersion $version): WfoPolicyVersion
    {
        $this->persist($version);
        return $version;
    }

    public function deletePolicyVersion(WfoPolicyVersion $version): void
    {
        $this->remove($version);
    }

    public function hasPolicyVersionFrom(int $policyId, DateTimeInterface $effectiveFrom): bool
    {
        return $this->createQueryBuilder(WfoPolicyVersion::class, 'version')
            ->select('COUNT(version.id)')
            ->andWhere('version.policy = :policyId')
            ->andWhere('version.effectiveFrom = :effectiveFrom')
            ->setParameter('policyId', $policyId)
            ->setParameter('effectiveFrom', $effectiveFrom, Types::DATE_MUTABLE)
            ->getQuery()
            ->getSingleScalarResult() > 0;
    }

    public function getPolicyVersionCount(int $policyId): int
    {
        return (int)$this->createQueryBuilder(WfoPolicyVersion::class, 'version')
            ->select('COUNT(version.id)')
            ->andWhere('version.policy = :policyId')
            ->setParameter('policyId', $policyId)
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function getJobTitleDefault(int $jobTitleId): ?WfoJobTitleDefault
    {
        return $this->getRepository(WfoJobTitleDefault::class)->findOneBy(['jobTitle' => $jobTitleId]);
    }

    public function saveJobTitleDefault(WfoJobTitleDefault $default): WfoJobTitleDefault
    {
        $this->persist($default);
        return $default;
    }

    public function deleteJobTitleDefault(WfoJobTitleDefault $default): void
    {
        $this->remove($default);
    }

    public function isJobTitleDefaultPolicy(int $policyId): bool
    {
        return $this->createQueryBuilder(WfoJobTitleDefault::class, 'jobTitleDefault')
            ->select('COUNT(jobTitleDefault.policy)')
            ->andWhere('jobTitleDefault.policy = :policyId')
            ->setParameter('policyId', $policyId)
            ->getQuery()
            ->getSingleScalarResult() > 0;
    }

    public function getJobTitle(int $jobTitleId): ?JobTitle
    {
        return $this->getRepository(JobTitle::class)->find($jobTitleId);
    }

    /**
     * Every live job title with its default policy
     * @return array[] each: jobTitleId, jobTitleName, policyId (null when none), policyName
     */
    public function getJobTitleDefaultRows(): array
    {
        $q = $this->createQueryBuilder(JobTitle::class, 'jobTitle')
            ->select(
                'jobTitle.id AS jobTitleId',
                'jobTitle.jobTitleName AS jobTitleName',
                'policy.id AS policyId',
                'policy.name AS policyName'
            )
            ->leftJoin(WfoJobTitleDefault::class, 'jobTitleDefault', 'WITH', 'jobTitleDefault.jobTitle = jobTitle')
            ->leftJoin('jobTitleDefault.policy', 'policy')
            ->andWhere('jobTitle.isDeleted = :deleted')
            ->setParameter('deleted', false)
            ->addOrderBy('jobTitle.jobTitleName', 'ASC');
        return $q->getQuery()->getArrayResult();
    }
}
