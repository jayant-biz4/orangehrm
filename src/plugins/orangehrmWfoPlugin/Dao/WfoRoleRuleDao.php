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

use Doctrine\ORM\QueryBuilder;
use OrangeHRM\Core\Dao\BaseDao;
use OrangeHRM\Entity\Employee;
use OrangeHRM\Entity\JobTitle;
use OrangeHRM\Entity\OAuthClient;
use OrangeHRM\Entity\Subunit;
use OrangeHRM\Entity\User;
use OrangeHRM\Entity\WfoRoleRule;
use OrangeHRM\Wfo\Dto\WfoRoleRuleSearchFilterParams;

class WfoRoleRuleDao extends BaseDao
{
    /**
     * MySQL named lock taken while role rules change (see acquireLock)
     */
    public const LOCK_NAME = 'ohrm_wfo_role_rule';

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
     * Whether any active user resolves to this role: user not deleted, has an employee who isn't terminated, isn't
     * a client-credentials user, and matches a rule of the role the same way getMatchingRoles does (USER, JOB_TITLE,
     * or SUBUNIT including descendants). One query; stops at the first match.
     */
    public function hasActiveUserWithRole(string $role): bool
    {
        $q = $this->createQueryBuilder(User::class, 'user')
            ->select('user.id')
            ->innerJoin('user.employee', 'employee')
            ->leftJoin('employee.jobTitle', 'jobTitle')
            ->leftJoin('employee.subDivision', 'empSubunit')
            ->andWhere('user.deleted = :deleted')
            ->andWhere('employee.employeeTerminationRecord IS NULL')
            ->andWhere(
                'NOT EXISTS (SELECT client.id FROM ' . OAuthClient::class . ' client'
                . ' WHERE client.clientCredentialsUserId = user.id)'
            )
            ->andWhere(
                'EXISTS (SELECT roleRule.id FROM ' . WfoRoleRule::class . ' roleRule'
                . ' LEFT JOIN ' . Subunit::class . ' ruleSubunit'
                . ' WITH roleRule.ruleType = :subunitType AND ruleSubunit.id = roleRule.refId'
                . ' WHERE roleRule.role = :role AND ('
                . '(roleRule.ruleType = :userType AND roleRule.refId = user.id)'
                . ' OR (roleRule.ruleType = :jobTitleType AND roleRule.refId = jobTitle.id)'
                . ' OR (ruleSubunit.lft <= empSubunit.lft AND ruleSubunit.rgt >= empSubunit.rgt)))'
            )
            ->setParameter('deleted', false)
            ->setParameter('role', $role)
            ->setParameter('userType', WfoRoleRule::RULE_TYPE_USER)
            ->setParameter('jobTitleType', WfoRoleRule::RULE_TYPE_JOB_TITLE)
            ->setParameter('subunitType', WfoRoleRule::RULE_TYPE_SUBUNIT)
            ->setMaxResults(1);
        return $q->getQuery()->getArrayResult() !== [];
    }

    /**
     * Employees with a work email who resolve to this role through an active user, matched the same way as
     * hasActiveUserWithRole: user not deleted, employee not terminated, no client-credentials user, and a USER,
     * JOB_TITLE or SUBUNIT (with descendants) rule. Each employee once, however many users or rules match
     *
     * @param bool $requireWorkEmail false to list the role holders whether or not they have a work email
     * @return Employee[]
     */
    public function getEmployeesWithRole(string $role, bool $requireWorkEmail = true): array
    {
        $q = $this->createQueryBuilder(Employee::class, 'employee')
            ->leftJoin('employee.jobTitle', 'jobTitle')
            ->leftJoin('employee.subDivision', 'empSubunit')
            ->andWhere('employee.employeeTerminationRecord IS NULL')
            ->andWhere(
                'EXISTS (SELECT user.id FROM ' . User::class . ' user'
                . ' WHERE user.employee = employee AND user.deleted = :deleted'
                . ' AND NOT EXISTS (SELECT client.id FROM ' . OAuthClient::class . ' client'
                . ' WHERE client.clientCredentialsUserId = user.id)'
                . ' AND EXISTS (SELECT roleRule.id FROM ' . WfoRoleRule::class . ' roleRule'
                . ' LEFT JOIN ' . Subunit::class . ' ruleSubunit'
                . ' WITH roleRule.ruleType = :subunitType AND ruleSubunit.id = roleRule.refId'
                . ' WHERE roleRule.role = :role AND ('
                . '(roleRule.ruleType = :userType AND roleRule.refId = user.id)'
                . ' OR (roleRule.ruleType = :jobTitleType AND roleRule.refId = jobTitle.id)'
                . ' OR (ruleSubunit.lft <= empSubunit.lft AND ruleSubunit.rgt >= empSubunit.rgt))))'
            )
            ->setParameter('deleted', false)
            ->setParameter('role', $role)
            ->setParameter('userType', WfoRoleRule::RULE_TYPE_USER)
            ->setParameter('jobTitleType', WfoRoleRule::RULE_TYPE_JOB_TITLE)
            ->setParameter('subunitType', WfoRoleRule::RULE_TYPE_SUBUNIT)
            ->addOrderBy('employee.empNumber', 'ASC');
        if ($requireWorkEmail) {
            $q->andWhere('employee.workEmail IS NOT NULL')
                ->andWhere("employee.workEmail <> ''");
        }
        return $q->getQuery()->execute();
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

    /**
     * Rule rows with a readable name for the ref: id, role, ruleType, refId, subunitName, jobTitleName,
     * userName, empFirstName, empLastName
     *
     * @return array[]
     */
    public function getRoleRuleRows(WfoRoleRuleSearchFilterParams $filterParams): array
    {
        $q = $this->getRoleRuleRowsQueryBuilder($filterParams);
        $this->setSortingAndPaginationParams($q, $filterParams);
        return $q->getQuery()->getArrayResult();
    }

    public function getRoleRuleRowCount(WfoRoleRuleSearchFilterParams $filterParams): int
    {
        $q = $this->createQueryBuilder(WfoRoleRule::class, 'roleRule')
            ->select('COUNT(roleRule.id)');
        if ($filterParams->getRole() !== null) {
            $q->andWhere('roleRule.role = :role')
                ->setParameter('role', $filterParams->getRole());
        }
        return (int)$q->getQuery()->getSingleScalarResult();
    }

    /**
     * @see getRoleRuleRows
     */
    public function getRoleRuleRow(int $id): ?array
    {
        $q = $this->getRoleRuleRowsQueryBuilder(new WfoRoleRuleSearchFilterParams())
            ->andWhere('roleRule.id = :id')
            ->setParameter('id', $id);
        return $q->getQuery()->getArrayResult()[0] ?? null;
    }

    private function getRoleRuleRowsQueryBuilder(WfoRoleRuleSearchFilterParams $filterParams): QueryBuilder
    {
        $q = $this->createQueryBuilder(WfoRoleRule::class, 'roleRule')
            ->select(
                'roleRule.id, roleRule.role, roleRule.ruleType, roleRule.refId',
                'subunit.name AS subunitName',
                'jobTitle.jobTitleName AS jobTitleName',
                'user.userName AS userName',
                'employee.firstName AS empFirstName',
                'employee.lastName AS empLastName'
            )
            ->leftJoin(
                Subunit::class,
                'subunit',
                'WITH',
                'roleRule.ruleType = :subunitType AND subunit.id = roleRule.refId'
            )
            ->leftJoin(
                JobTitle::class,
                'jobTitle',
                'WITH',
                'roleRule.ruleType = :jobTitleType AND jobTitle.id = roleRule.refId'
            )
            ->leftJoin(User::class, 'user', 'WITH', 'roleRule.ruleType = :userType AND user.id = roleRule.refId')
            ->leftJoin('user.employee', 'employee')
            ->setParameter('subunitType', WfoRoleRule::RULE_TYPE_SUBUNIT)
            ->setParameter('jobTitleType', WfoRoleRule::RULE_TYPE_JOB_TITLE)
            ->setParameter('userType', WfoRoleRule::RULE_TYPE_USER);
        if ($filterParams->getRole() !== null) {
            $q->andWhere('roleRule.role = :role')
                ->setParameter('role', $filterParams->getRole());
        }
        return $q;
    }

    /**
     * @param int[] $ids
     * @return WfoRoleRule[]
     */
    public function getRoleRulesByIds(array $ids): array
    {
        $q = $this->createQueryBuilder(WfoRoleRule::class, 'roleRule')
            ->andWhere('roleRule.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->addOrderBy('roleRule.id', 'ASC');
        return $q->getQuery()->execute();
    }

    public function getRoleRuleCount(string $role): int
    {
        $q = $this->createQueryBuilder(WfoRoleRule::class, 'roleRule')
            ->select('COUNT(roleRule.id)')
            ->andWhere('roleRule.role = :role')
            ->setParameter('role', $role);
        return (int)$q->getQuery()->getSingleScalarResult();
    }

    public function hasRoleRule(string $role, string $ruleType, int $refId): bool
    {
        $q = $this->createQueryBuilder(WfoRoleRule::class, 'roleRule')
            ->select('COUNT(roleRule.id)')
            ->andWhere('roleRule.role = :role')
            ->andWhere('roleRule.ruleType = :ruleType')
            ->andWhere('roleRule.refId = :refId')
            ->setParameter('role', $role)
            ->setParameter('ruleType', $ruleType)
            ->setParameter('refId', $refId);
        return (int)$q->getQuery()->getSingleScalarResult() > 0;
    }

    /**
     * Whether the ref exists for its rule type: any sub-unit, a job title that isn't deleted, a user that
     * isn't deleted
     */
    public function isValidRef(string $ruleType, int $refId): bool
    {
        switch ($ruleType) {
            case WfoRoleRule::RULE_TYPE_SUBUNIT:
                return $this->getRepository(Subunit::class)->find($refId) instanceof Subunit;
            case WfoRoleRule::RULE_TYPE_JOB_TITLE:
                $jobTitle = $this->getRepository(JobTitle::class)->find($refId);
                return $jobTitle instanceof JobTitle && !$jobTitle->isDeleted();
            case WfoRoleRule::RULE_TYPE_USER:
                $user = $this->getRepository(User::class)->find($refId);
                return $user instanceof User && !$user->isDeleted();
        }
        return false;
    }

    public function saveRoleRule(WfoRoleRule $roleRule): WfoRoleRule
    {
        $this->persist($roleRule);
        return $roleRule;
    }

    public function deleteRoleRule(WfoRoleRule $roleRule): void
    {
        $this->remove($roleRule);
    }

    /**
     * Take the MySQL named lock that serialises role rule changes (held by the DB session, not the
     * transaction). Two requests can't both pass the "last HR rule" or "no HR rule yet" checks.
     */
    public function acquireLock(): bool
    {
        return (int)$this->getEntityManager()->getConnection()->fetchOne(
            'SELECT GET_LOCK(?, ?)',
            [self::LOCK_NAME, $this->getLockTimeout()]
        ) === 1;
    }

    public function releaseLock(): void
    {
        $this->getEntityManager()->getConnection()->fetchOne('SELECT RELEASE_LOCK(?)', [self::LOCK_NAME]);
    }

    /**
     * Seconds to wait for the lock
     */
    public function getLockTimeout(): int
    {
        return 10;
    }
}
