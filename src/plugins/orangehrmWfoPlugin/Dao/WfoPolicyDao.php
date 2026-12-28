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
use OrangeHRM\Entity\WfoAssignment;
use OrangeHRM\Entity\WfoAssignmentRule;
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
     * Whether any assignment or assignment rule refers to the policy
     */
    public function isPolicyInUse(int $policyId): bool
    {
        foreach ([WfoAssignment::class, WfoAssignmentRule::class] as $entityClass) {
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
     * Legacy job title defaults keep a RESTRICT foreign key to the policy; nothing reads them now
     */
    public function deleteJobTitleDefaults(int $policyId): void
    {
        $this->createQueryBuilder(WfoJobTitleDefault::class, 'jobTitleDefault')
            ->delete()
            ->andWhere('jobTitleDefault.policy = :policyId')
            ->setParameter('policyId', $policyId)
            ->getQuery()
            ->execute();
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

    /**
     * Fork patch (WFO assignment rules): whether an assignment rule gives the policy
     */
    public function isAssignmentRulePolicy(int $policyId): bool
    {
        return $this->createQueryBuilder(WfoAssignmentRule::class, 'rule')
            ->select('COUNT(rule.id)')
            ->andWhere('rule.policy = :policyId')
            ->setParameter('policyId', $policyId)
            ->getQuery()
            ->getSingleScalarResult() > 0;
    }
}
