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
use OrangeHRM\Entity\WfoPolicy;
use OrangeHRM\Framework\Http\Request;
use OrangeHRM\Wfo\Traits\Service\PolicyServiceTrait;
use OrangeHRM\Wfo\Traits\Service\WfoRoleResolverTrait;

/**
 * Fork patch (WFO): WFO › Daily Report (FR-6) for WfoHr and WfoViewer. Only WfoHr gets the correction actions. The
 * policy filter's options come from here: viewers can't read the policies API
 */
class DailyReportController extends AbstractVueController
{
    use AuthUserTrait;
    use PolicyServiceTrait;
    use WfoRoleResolverTrait;

    /**
     * @inheritDoc
     */
    public function preRender(Request $request): void
    {
        $component = new Component('wfo-daily-report');
        $component->addProp(new Prop(
            'is-hr',
            Prop::TYPE_BOOLEAN,
            $this->getWfoRoleResolver()->isHr($this->getAuthUser()->getUserId())
        ));
        $policies = array_map(
            fn (WfoPolicy $policy) => ['id' => $policy->getId(), 'label' => $policy->getName()],
            $this->getPolicyService()->getPolicies()
        );
        $component->addProp(new Prop('policies', Prop::TYPE_ARRAY, $policies));
        $this->setComponent($component);
    }
}
