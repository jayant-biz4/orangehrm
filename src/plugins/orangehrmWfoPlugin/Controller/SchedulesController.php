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

namespace OrangeHRM\Wfo\Controller;

use OrangeHRM\Core\Controller\AbstractVueController;
use OrangeHRM\Core\Traits\Auth\AuthUserTrait;
use OrangeHRM\Core\Vue\Component;
use OrangeHRM\Core\Vue\Prop;
use OrangeHRM\Framework\Http\Request;
use OrangeHRM\Wfo\Dao\WfoEmployeeSetupDao;
use OrangeHRM\Wfo\Traits\Service\WfoRoleResolverTrait;

/**
 * Fork patch (WFO)
 * Needs Setup links here with ?empNumber= to open the employee's setup
 */
class SchedulesController extends AbstractVueController
{
    use AuthUserTrait;
    use WfoRoleResolverTrait;

    /**
     * @inheritDoc
     */
    public function preRender(Request $request): void
    {
        $component = new Component('wfo-schedules');
        $empNumber = $request->query->get('empNumber');
        if (is_string($empNumber) && ctype_digit($empNumber) && (int)$empNumber > 0) {
            $employee = (new WfoEmployeeSetupDao())->getEmployee((int)$empNumber);
            if ($employee !== null) {
                $component->addProp(new Prop('emp-number', Prop::TYPE_NUMBER, $employee->getEmpNumber()));
                $component->addProp(
                    new Prop('emp-name', Prop::TYPE_STRING, $employee->getDecorator()->getFirstAndLastNames())
                );
            }
        }
        // WFO HR sets schedules; a WFO Planner reads them and uploads
        $userId = $this->getAuthUser()->getUserId();
        $component->addProp(new Prop(
            'can-edit',
            Prop::TYPE_BOOLEAN,
            $userId !== null && $this->getWfoRoleResolver()->isHr($userId)
        ));
        // The Daily Report screen is granted to WFO HR and Viewer only
        $component->addProp(new Prop(
            'can-view-daily-report',
            Prop::TYPE_BOOLEAN,
            $userId !== null
            && ($this->getWfoRoleResolver()->isHr($userId) || $this->getWfoRoleResolver()->isViewer($userId))
        ));
        $this->setComponent($component);
    }
}
