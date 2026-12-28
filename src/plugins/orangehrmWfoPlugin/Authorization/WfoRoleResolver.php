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

namespace OrangeHRM\Wfo\Authorization;

use Doctrine\DBAL\Exception\TableNotFoundException;
use OrangeHRM\Admin\Traits\Service\UserServiceTrait;
use OrangeHRM\Entity\User;
use OrangeHRM\Entity\WfoRoleRule;
use OrangeHRM\Wfo\Dao\WfoRoleRuleDao;

/**
 * Resolves the dynamic WFO user roles from ohrm_wfo_role_rule. Results are cached per user id for the request.
 */
class WfoRoleResolver
{
    use UserServiceTrait;

    public const ROLE_HR = 'WfoHr';
    public const ROLE_VIEWER = 'WfoViewer';
    public const ROLE_PLANNER = 'WfoPlanner';

    /**
     * Rule role => user role name, in the order role names are returned
     */
    private const ROLE_NAMES = [
        WfoRoleRule::ROLE_HR => self::ROLE_HR,
        WfoRoleRule::ROLE_VIEWER => self::ROLE_VIEWER,
        WfoRoleRule::ROLE_PLANNER => self::ROLE_PLANNER,
    ];

    private ?WfoRoleRuleDao $wfoRoleRuleDao = null;

    /**
     * @var array<int, string[]>
     */
    private array $roleNames = [];

    public function getWfoRoleRuleDao(): WfoRoleRuleDao
    {
        return $this->wfoRoleRuleDao ??= new WfoRoleRuleDao();
    }

    /**
     * @return string[] subset of [ROLE_HR, ROLE_VIEWER, ROLE_PLANNER]
     */
    public function getRoleNames(User $user): array
    {
        $userId = $user->getId();
        if (!isset($this->roleNames[$userId])) {
            try {
                $this->roleNames[$userId] = $this->resolveRoleNames($user);
            } catch (TableNotFoundException $e) {
                // WFO schema not created yet (`orangehrm:wfo:schema`): grant nothing, and don't cache so it
                // recovers once the tables exist
                return [];
            }
        }
        return $this->roleNames[$userId];
    }

    public function isHr(int $userId): bool
    {
        return $this->hasRole($userId, self::ROLE_HR);
    }

    public function isViewer(int $userId): bool
    {
        return $this->hasRole($userId, self::ROLE_VIEWER);
    }

    public function isPlanner(int $userId): bool
    {
        return $this->hasRole($userId, self::ROLE_PLANNER);
    }

    private function hasRole(int $userId, string $role): bool
    {
        if (!isset($this->roleNames[$userId])) {
            $user = $this->getUserService()->getSystemUser($userId);
            if (!$user instanceof User) {
                return false;
            }
            return in_array($role, $this->getRoleNames($user), true);
        }
        return in_array($role, $this->roleNames[$userId], true);
    }

    /**
     * Forget the cached role names, so later checks in this request see changed role rules
     */
    public function clearCache(): void
    {
        $this->roleNames = [];
    }

    /**
     * @return string[]
     */
    private function resolveRoleNames(User $user): array
    {
        $employee = $user->getEmployee();
        if (
            $user->isDeleted()
            || $employee === null
            || $employee->getEmployeeTerminationRecord() !== null
            || $this->getWfoRoleRuleDao()->isClientCredentialsUser($user->getId())
        ) {
            return [];
        }
        $jobTitle = $employee->getJobTitle();
        $subunit = $employee->getSubDivision();
        $roles = $this->getWfoRoleRuleDao()->getMatchingRoles(
            $user->getId(),
            $jobTitle ? $jobTitle->getId() : null,
            $subunit ? $subunit->getId() : null
        );

        $roleNames = [];
        foreach (self::ROLE_NAMES as $role => $roleName) {
            if (in_array($role, $roles, true)) {
                $roleNames[] = $roleName;
            }
        }
        return $roleNames;
    }
}
