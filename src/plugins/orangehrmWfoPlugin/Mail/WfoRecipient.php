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

namespace OrangeHRM\Wfo\Mail;

use OrangeHRM\Core\Mail\AbstractRecipient;
use OrangeHRM\Entity\Employee;

/**
 * Fork patch (WFO): an employee who receives a WFO email at their work email
 */
class WfoRecipient extends AbstractRecipient
{
    private Employee $employee;

    public function __construct(Employee $employee)
    {
        $this->employee = $employee;
    }

    public function getEmailAddress(): string
    {
        return (string)$this->employee->getWorkEmail();
    }

    public function getName(): string
    {
        return $this->employee->getDecorator()->getFirstAndLastNames();
    }

    public function getFirstName(): string
    {
        return $this->employee->getFirstName();
    }

    public function getEmpNumber(): int
    {
        return $this->employee->getEmpNumber();
    }
}
