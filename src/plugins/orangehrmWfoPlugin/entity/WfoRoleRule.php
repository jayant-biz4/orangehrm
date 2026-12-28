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

use Doctrine\ORM\Mapping as ORM;
use OrangeHRM\Wfo\Traits\Entity\WfoAuditTrait;

/**
 * Fork patch (WFO)
 *
 * @ORM\Table(name="ohrm_wfo_role_rule")
 * @ORM\Entity
 */
class WfoRoleRule
{
    use WfoAuditTrait;

    public const ROLE_HR = 'HR';
    public const ROLE_VIEWER = 'VIEWER';
    public const ROLE_PLANNER = 'PLANNER';
    public const RULE_TYPE_SUBUNIT = 'SUBUNIT';
    public const RULE_TYPE_JOB_TITLE = 'JOB_TITLE';
    public const RULE_TYPE_USER = 'USER';

    /**
     * @ORM\Column(name="id", type="integer")
     * @ORM\Id
     * @ORM\GeneratedValue(strategy="AUTO")
     */
    private ?int $id = null;

    /**
     * @ORM\Column(name="role", type="string", length=16)
     */
    private string $role;

    /**
     * @ORM\Column(name="rule_type", type="string", length=16)
     */
    private string $ruleType;

    /**
     * @ORM\Column(name="ref_id", type="integer")
     */
    private int $refId;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getRole(): string
    {
        return $this->role;
    }

    public function setRole(string $role): self
    {
        $this->role = $role;
        return $this;
    }

    public function getRuleType(): string
    {
        return $this->ruleType;
    }

    public function setRuleType(string $ruleType): self
    {
        $this->ruleType = $ruleType;
        return $this;
    }

    public function getRefId(): int
    {
        return $this->refId;
    }

    public function setRefId(int $refId): self
    {
        $this->refId = $refId;
        return $this;
    }
}
