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

namespace OrangeHRM\Entity;

use DateTimeInterface;
use Doctrine\ORM\Mapping as ORM;

/**
 * Fork patch (WFO)
 *
 * @ORM\Table(name="ohrm_wfo_employment_gap")
 * @ORM\Entity
 */
class WfoEmploymentGap
{
    /**
     * @ORM\Column(name="id", type="integer")
     * @ORM\Id
     * @ORM\GeneratedValue(strategy="AUTO")
     */
    private ?int $id = null;

    /**
     * @ORM\ManyToOne(targetEntity="OrangeHRM\Entity\Employee")
     * @ORM\JoinColumn(name="emp_number", referencedColumnName="emp_number", nullable=false)
     */
    private Employee $employee;

    /**
     * @ORM\Column(name="terminated_on", type="date")
     */
    private DateTimeInterface $terminatedOn;

    /**
     * @ORM\Column(name="reactivated_on", type="date", nullable=true)
     */
    private ?DateTimeInterface $reactivatedOn = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getEmployee(): Employee
    {
        return $this->employee;
    }

    public function setEmployee(Employee $employee): self
    {
        $this->employee = $employee;
        return $this;
    }

    public function getTerminatedOn(): DateTimeInterface
    {
        return $this->terminatedOn;
    }

    public function setTerminatedOn(DateTimeInterface $terminatedOn): self
    {
        $this->terminatedOn = $terminatedOn;
        return $this;
    }

    public function getReactivatedOn(): ?DateTimeInterface
    {
        return $this->reactivatedOn;
    }

    public function setReactivatedOn(?DateTimeInterface $reactivatedOn): self
    {
        $this->reactivatedOn = $reactivatedOn;
        return $this;
    }
}
