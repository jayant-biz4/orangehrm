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

namespace OrangeHRM\Admin\Controller;

use OrangeHRM\Admin\Service\JobTitleService;
use OrangeHRM\Core\Controller\AbstractVueController;
use OrangeHRM\Core\Vue\Component;
use OrangeHRM\Core\Vue\Prop;
use OrangeHRM\Entity\Employee;
use OrangeHRM\Framework\Http\Request;
use OrangeHRM\Core\Traits\Service\ConfigServiceTrait;

class SaveJobTitleController extends AbstractVueController
{
    use ConfigServiceTrait;

    public function preRender(Request $request): void
    {
        if ($request->attributes->has('id')) {
            $component = new Component('job-title-edit');
            $component->addProp(new Prop('job-title-id', Prop::TYPE_NUMBER, $request->attributes->getInt('id')));
            // Fork patch (job title sub-units): current employees with the job title in a sub-unit it is not used in
            $employees = (new JobTitleService())->getJobTitleSubunitDao()
                ->getEmployeesOutsideSubunits($request->attributes->getInt('id'));
            $component->addProp(new Prop(
                'employees-outside-sub-units',
                Prop::TYPE_ARRAY,
                array_map(fn (Employee $employee) => [
                    'empNumber' => $employee->getEmpNumber(),
                    'name' => trim($employee->getFirstName() . ' ' . $employee->getLastName()),
                    'subunitName' => $employee->getSubDivision()->getName(),
                ], $employees)
            ));
        } else {
            $component = new Component('job-title-save');
        }
        $component->addProp(new Prop('allowed-file-types', Prop::TYPE_ARRAY, $this->getConfigService()->getAllowedFileTypes()));
        $component->addProp(new Prop('max-file-size', Prop::TYPE_NUMBER, $this->getConfigService()->getMaxAttachmentSize()));
        $this->setComponent($component);
    }
}
