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

namespace OrangeHRM\Wfo\Subscriber;

use Doctrine\ORM\Event\LifecycleEventArgs;
use OrangeHRM\Core\Traits\LoggerTrait;
use OrangeHRM\Core\Traits\ServiceContainerTrait;
use OrangeHRM\Entity\Employee;
use OrangeHRM\Framework\Event\AbstractEventSubscriber;
use OrangeHRM\Framework\Services;
use OrangeHRM\Pim\Event\EmployeeEvents;
use OrangeHRM\Pim\Event\EmployeeSavedEvent;
use OrangeHRM\Wfo\Service\WfoNewEmployees;
use OrangeHRM\Wfo\Traits\Service\AssignmentServiceTrait;
use Throwable;

/**
 * Fork patch (WFO)
 * Gives every new employee, however created (Add Employee, the PIM API, CSV import), their first WFO assignment.
 * Doctrine's postPersist (inserts only) marks an employee as new; PIM's saved/added event, which comes after the
 * insert is flushed, then assigns. Edits to existing employees never assign anything.
 */
class WfoNewEmployeeSubscriber extends AbstractEventSubscriber
{
    use AssignmentServiceTrait;
    use LoggerTrait;
    use ServiceContainerTrait;

    /**
     * @inheritDoc
     */
    public static function getSubscribedEvents(): array
    {
        return [
            EmployeeEvents::EMPLOYEE_SAVED => [['onEmployeeSaved', 0]],
            // Add Employee with a picture saves through the picture, without EMPLOYEE_SAVED
            EmployeeEvents::EMPLOYEE_ADDED => [['onEmployeeSaved', 0]],
        ];
    }

    /**
     * Doctrine listener
     */
    public function postPersist(LifecycleEventArgs $args): void
    {
        $entity = $args->getObject();
        if ($entity instanceof Employee && $entity->getEmpNumber() !== null) {
            $this->getNewEmployees()->add($entity->getEmpNumber());
        }
    }

    public function onEmployeeSaved(EmployeeSavedEvent $event): void
    {
        $empNumber = $event->getEmployee()->getEmpNumber();
        if ($empNumber === null || !$this->getNewEmployees()->take($empNumber)) {
            return;
        }
        $choice = $this->getNewEmployees()->takeChoice();
        if ($choice['chosen']) {
            // Checked by the Add Employee API before the employee was saved: a failure here is an error
            $this->getAssignmentService()->assignNewEmployee($empNumber, true, $choice['policyId']);
            return;
        }
        try {
            $this->getAssignmentService()->assignNewEmployee($empNumber);
        } catch (Throwable $e) {
            // The employee is saved either way; without a policy they show in Needs Setup
            $this->getLogger()->error('WFO: default policy not assigned to new employee ' . $empNumber);
            $this->getLogger()->error($e->getMessage());
        }
    }

    private function getNewEmployees(): WfoNewEmployees
    {
        return $this->getContainer()->get(Services::WFO_NEW_EMPLOYEES);
    }
}
