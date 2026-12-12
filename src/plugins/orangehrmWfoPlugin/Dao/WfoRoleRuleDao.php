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
use OrangeHRM\Entity\OAuthClient;
use OrangeHRM\Entity\Subunit;
use OrangeHRM\Entity\WfoRoleRule;

class WfoRoleRuleDao extends BaseDao
{
    /**
     * @return WfoRoleRule[]
     */
    public function getRoleRules(string $role, ?string $ruleType = null): array
    {
        $q = $this->createQueryBuilder(WfoRoleRule::class, 'roleRule')
            ->andWhere('roleRule.role = :role')
            ->setParameter('role', $role)
            ->addOrderBy('roleRule.ruleType', 'ASC')
            ->addOrderBy('roleRule.refId', 'ASC');
        if ($ruleType !== null) {
            $q->andWhere('roleRule.ruleType = :ruleType')
                ->setParameter('ruleType', $ruleType);
        }
        return $q->getQuery()->execute();
    }

    /**
     * Roles (WfoRoleRule::ROLE_*) granted by USER, JOB_TITLE and SUBUNIT rules. A SUBUNIT rule matches
     * its own sub-unit and every descendant (nested set lft/rgt).
     *
     * @return string[]
     */
    public function getMatchingRoles(int $userId, ?int $jobTitleId, ?int $subunitId): array
    {
        $roles = $this->getRolesByRef(WfoRoleRule::RULE_TYPE_USER, $userId);
        if ($jobTitleId !== null) {
            $roles = array_merge($roles, $this->getRolesByRef(WfoRoleRule::RULE_TYPE_JOB_TITLE, $jobTitleId));
        }
        if ($subunitId !== null) {
            $q = $this->createQueryBuilder(WfoRoleRule::class, 'roleRule')
                ->select('DISTINCT roleRule.role')
                ->innerJoin(Subunit::class, 'ruleSubunit', 'WITH', 'ruleSubunit.id = roleRule.refId')
                ->innerJoin(Subunit::class, 'empSubunit', 'WITH', 'empSubunit.id = :subunitId')
                ->andWhere('roleRule.ruleType = :ruleType')
                ->andWhere('ruleSubunit.lft <= empSubunit.lft')
                ->andWhere('ruleSubunit.rgt >= empSubunit.rgt')
                ->setParameter('ruleType', WfoRoleRule::RULE_TYPE_SUBUNIT)
                ->setParameter('subunitId', $subunitId);
            $roles = array_merge($roles, array_column($q->getQuery()->getArrayResult(), 'role'));
        }
        return array_values(array_unique($roles));
    }

    /**
     * @return string[]
     */
    private function getRolesByRef(string $ruleType, int $refId): array
    {
        $q = $this->createQueryBuilder(WfoRoleRule::class, 'roleRule')
            ->select('DISTINCT roleRule.role')
            ->andWhere('roleRule.ruleType = :ruleType')
            ->andWhere('roleRule.refId = :refId')
            ->setParameter('ruleType', $ruleType)
            ->setParameter('refId', $refId);
        return array_column($q->getQuery()->getArrayResult(), 'role');
    }

    /**
     * Whether any OAuth client (enabled or not) runs its client-credentials grant as this user
     */
    public function isClientCredentialsUser(int $userId): bool
    {
        $q = $this->createQueryBuilder(OAuthClient::class, 'client')
            ->select('COUNT(client.id)')
            ->andWhere('client.clientCredentialsUserId = :userId')
            ->setParameter('userId', $userId);
        return (int)$q->getQuery()->getSingleScalarResult() > 0;
    }
}
