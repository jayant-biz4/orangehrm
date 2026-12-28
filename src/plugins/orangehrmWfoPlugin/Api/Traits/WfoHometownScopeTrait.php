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

namespace OrangeHRM\Wfo\Api\Traits;

use OrangeHRM\Core\Api\V2\Exception\RecordNotFoundException;
use OrangeHRM\Core\Traits\Auth\AuthUserTrait;
use OrangeHRM\Entity\WfoHometownRequest;
use OrangeHRM\Wfo\Traits\Service\HometownServiceTrait;
use OrangeHRM\Wfo\Traits\Service\WfoRoleResolverTrait;

/**
 * Fork patch (WFO)
 * Whose home-town requests the caller of the non-/my endpoints sees (spec "Roles and visibility"): WFO HR and WFO
 * Viewers see all; anyone else (the Supervisor role) only the employees reporting directly to them in PIM, not
 * terminated, never the chain below. Decided here, not by the core Supervisor role's accessible employees.
 */
trait WfoHometownScopeTrait
{
    use AuthUserTrait;
    use HometownServiceTrait;
    use WfoRoleResolverTrait;

    /**
     * @return int[]|null null: everyone; []: no one
     */
    protected function getVisibleEmpNumbers(): ?array
    {
        $authUser = $this->getAuthUser();
        $userId = $authUser->getUserId();
        $resolver = $this->getWfoRoleResolver();
        if ($userId !== null && ($resolver->isHr($userId) || $resolver->isViewer($userId))) {
            return null;
        }
        $empNumber = $authUser->getEmpNumber();
        return $empNumber === null
            ? []
            : $this->getHometownService()->getWfoHometownDao()->getDirectReporteeEmpNumbers($empNumber);
    }

    /**
     * A request outside the caller's scope is not found, as a missing one
     * @throws RecordNotFoundException
     */
    protected function getVisibleRequest(int $id): WfoHometownRequest
    {
        $request = $this->getHometownService()->getRequest($id);
        $scope = $this->getVisibleEmpNumbers();
        if ($scope !== null && !in_array($request->getEmployee()->getEmpNumber(), $scope, true)) {
            throw new RecordNotFoundException();
        }
        return $request;
    }
}
