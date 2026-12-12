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
 * Fork patch (WFO)
 *
 * @ORM\Table(name="ohrm_wfo_policy_version")
 * @ORM\Entity
 */
class WfoPolicyVersion
{
    use WfoAuditTrait;

    public const PERIOD_WEEKLY = 'W';
    public const PERIOD_MONTHLY = 'M';
    public const PERIOD_QUARTERLY = 'Q';
    public const SCHEDULE_TYPE_FIXED = 'FIXED';
    public const SCHEDULE_TYPE_FLEXIBLE = 'FLEXIBLE';
    public const SCHEDULE_TYPE_BLOCK = 'BLOCK';

    /**
     * @ORM\Column(name="id", type="integer")
     * @ORM\Id
     * @ORM\GeneratedValue(strategy="AUTO")
     */
    private ?int $id = null;

    /**
     * @ORM\ManyToOne(targetEntity="OrangeHRM\Entity\WfoPolicy")
     * @ORM\JoinColumn(name="policy_id", referencedColumnName="id", nullable=false)
     */
    private WfoPolicy $policy;

    /**
     * @ORM\Column(name="effective_from", type="date")
     */
    private DateTimeInterface $effectiveFrom;

    /**
     * @ORM\Column(name="period", type="string", length=16)
     */
    private string $period;

    /**
     * @ORM\Column(name="schedule_type", type="string", length=16)
     */
    private string $scheduleType;

    /**
     * @ORM\Column(name="required_days", type="smallint", options={"unsigned" : true})
     */
    private int $requiredDays;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getPolicy(): WfoPolicy
    {
        return $this->policy;
    }

    public function setPolicy(WfoPolicy $policy): self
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

    public function getPeriod(): string
    {
        return $this->period;
    }

    public function setPeriod(string $period): self
    {
        $this->period = $period;
        return $this;
    }

    public function getScheduleType(): string
    {
        return $this->scheduleType;
    }

    public function setScheduleType(string $scheduleType): self
    {
        $this->scheduleType = $scheduleType;
        return $this;
    }

    public function getRequiredDays(): int
    {
        return $this->requiredDays;
    }

    public function setRequiredDays(int $requiredDays): self
    {
        $this->requiredDays = $requiredDays;
        return $this;
    }
}
