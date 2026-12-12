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
}
