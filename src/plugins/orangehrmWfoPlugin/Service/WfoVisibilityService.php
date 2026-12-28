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

namespace OrangeHRM\Wfo\Service;

use Doctrine\DBAL\Exception\TableNotFoundException;
use OrangeHRM\Admin\Traits\Service\UserServiceTrait;
use OrangeHRM\Core\Traits\ORM\EntityManagerHelperTrait;
use OrangeHRM\Entity\User;
use OrangeHRM\Wfo\Traits\Service\HometownServiceTrait;
use OrangeHRM\Wfo\Traits\Service\WfoClockTrait;
use OrangeHRM\Wfo\Traits\Service\WfoRoleResolverTrait;

/**
 * Fork patch (WFO): who sees the WFO module (side panel item, pages and APIs). Answers are kept per user for the request.
 *
 * A user sees it when they are an Admin, WFO HR or WFO Viewer, or their employee's policy has started: the assignment in
 * force today names a policy (not Exempt) and that policy has a version in force today. Before the policy starts
 * (a later assignment, or a policy whose first version is later) the employee does not see it yet.
 * A supervisor with at least one active direct reportee sees it too, even when Exempt, to read their reportees'
 * home-town requests (WFO > Requests).
 */
class WfoVisibilityService
{
    use UserServiceTrait;
    use WfoRoleResolverTrait;
    use WfoClockTrait;
    use EntityManagerHelperTrait;
    use HometownServiceTrait;

    public const ADMIN_ROLE_NAME = 'Admin';

    /**
     * @var array<int, bool>
     */
    private array $visible = [];

    public function canSeeWfo(int $userId): bool
    {
        return $this->visible[$userId] ??= $this->resolve($userId);
    }

    private function resolve(int $userId): bool
    {
        $user = $this->getUserService()->getSystemUser($userId);
        if (!$user instanceof User || $user->isDeleted()) {
            return false;
        }
        if ($user->getUserRole()->getName() === self::ADMIN_ROLE_NAME) {
            return true;
        }
        $resolver = $this->getWfoRoleResolver();
        if ($resolver->isHr($userId) || $resolver->isViewer($userId) || $resolver->isPlanner($userId)) {
            return true;
        }
        $employee = $user->getEmployee();
        return $employee !== null
            && ($this->hasPolicyInForce($employee->getEmpNumber()) || $this->hasDirectReportee($employee->getEmpNumber()));
    }

    private function hasDirectReportee(int $empNumber): bool
    {
        return $this->getHometownService()->getWfoHometownDao()->getDirectReporteeEmpNumbers($empNumber) !== [];
    }

    private function hasPolicyInForce(int $empNumber): bool
    {
        $today = $this->getWfoClock()->today()->format('Y-m-d');
        $connection = $this->getEntityManager()->getConnection();
        try {
            $policyId = $connection->fetchOne(
                'SELECT policy_id FROM ohrm_wfo_assignment WHERE emp_number = :empNumber AND effective_from <= :today
                 ORDER BY effective_from DESC, id DESC LIMIT 1',
                ['empNumber' => $empNumber, 'today' => $today]
            );
            if ($policyId === false || $policyId === null) {
                return false;
            }
            return (bool)$connection->fetchOne(
                'SELECT 1 FROM ohrm_wfo_policy_version WHERE policy_id = :policyId AND effective_from <= :today LIMIT 1',
                ['policyId' => $policyId, 'today' => $today]
            );
        } catch (TableNotFoundException $e) {
            // WFO schema not created yet
            return false;
        }
    }
}
