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

use OrangeHRM\Core\Traits\LoggerTrait;
use OrangeHRM\Framework\Event\AbstractEventSubscriber;
use OrangeHRM\Pim\Event\EmployeeEvents;
use OrangeHRM\Pim\Event\EmployeeSavedEvent;
use OrangeHRM\Wfo\Service\WfoEmploymentGapService;
use Throwable;

/**
 * Fork patch (WFO)
 * Records termination and re-activation (FR-5.10). PIM dispatches EMPLOYEE_SAVED after both: the termination API
 * saves the employee with the termination record set, and deleting that record (re-activation) saves them with it
 * cleared. Editing a termination date alone does not dispatch it; the nightly run repairs that.
 */
class WfoEmploymentSubscriber extends AbstractEventSubscriber
{
    use LoggerTrait;

    private ?WfoEmploymentGapService $gapService = null;

    public function getGapService(): WfoEmploymentGapService
    {
        return $this->gapService ??= new WfoEmploymentGapService();
    }

    /**
     * @inheritDoc
     */
    public static function getSubscribedEvents(): array
    {
        return [
            EmployeeEvents::EMPLOYEE_SAVED => [['onEmployeeSaved', 0]],
        ];
    }

    public function onEmployeeSaved(EmployeeSavedEvent $event): void
    {
        $empNumber = $event->getEmployee()->getEmpNumber();
        if ($empNumber === null) {
            return;
        }
        try {
            $this->getGapService()->onEmployeeSaved($empNumber);
        } catch (Throwable $e) {
            // The employee is saved either way; the nightly run repairs the gaps
            $this->getLogger()->error('WFO: employment gaps not updated for employee ' . $empNumber);
            $this->getLogger()->error($e->getMessage());
        }
    }
}
