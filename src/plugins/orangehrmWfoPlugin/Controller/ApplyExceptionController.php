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
use OrangeHRM\Wfo\Service\AttachmentService;
use OrangeHRM\Wfo\Traits\Service\ExceptionServiceTrait;

/**
 * Fork patch (WFO): the employee applies for an exception (FR-7.1–7.3); Exempt employees see that they can't
 */
class ApplyExceptionController extends AbstractVueController
{
    use AuthUserTrait;
    use ExceptionServiceTrait;

    /**
     * @inheritDoc
     */
    public function preRender(Request $request): void
    {
        $component = new Component('wfo-apply-exception');
        $empNumber = $this->getAuthUser()->getEmpNumber();
        $service = $this->getExceptionService();
        $exempt = $empNumber !== null && $service->isExempt($empNumber);
        $dates = $empNumber === null || $exempt ? [] : $service->getApplicableDates($empNumber);
        $component->addProp(new Prop('exempt', Prop::TYPE_BOOLEAN, $exempt));
        $component->addProp(new Prop('dates', Prop::TYPE_ARRAY, $dates));
        $component->addProp(new Prop('max-file-size', Prop::TYPE_NUMBER, (new AttachmentService())->getMaxBytes()));
        $this->setComponent($component);
    }
}
