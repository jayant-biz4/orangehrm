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
use OrangeHRM\Wfo\Traits\Entity\WfoAuditTrait;

/**
 * Fork patch (WFO): a NULL policy means Exempt
 *
 * @ORM\Table(name="ohrm_wfo_assignment")
 * @ORM\Entity
 */
class WfoAssignment
{
    use WfoAuditTrait;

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
     * @ORM\ManyToOne(targetEntity="OrangeHRM\Entity\WfoPolicy")
     * @ORM\JoinColumn(name="policy_id", referencedColumnName="id", nullable=true)
     */
    private ?WfoPolicy $policy = null;

    /**
     * @ORM\Column(name="effective_from", type="date")
     */
    private DateTimeInterface $effectiveFrom;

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

    public function getPolicy(): ?WfoPolicy
    {
        return $this->policy;
    }

    public function setPolicy(?WfoPolicy $policy): self
    {
        $this->policy = $policy;
        return $this;
    }

    public function getEffectiveFrom(): DateTimeInterface
    {
        return $this->effectiveFrom;
    }

    public function setEffectiveFrom(DateTimeInterface $effectiveFrom): self
    {
        $this->effectiveFrom = $effectiveFrom;
        return $this;
    }
}
