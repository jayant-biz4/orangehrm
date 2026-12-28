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
 * Fork patch (WFO): one assignment rule. The first rule by sort order that matches an employee gives the policy.
 * Each empty id list means "any".
 *
 * @ORM\Table(name="ohrm_wfo_assignment_rule")
 * @ORM\Entity
 */
class WfoAssignmentRule
{
    use WfoAuditTrait;

    public const JOB_TITLES_ANY = 'ANY';
    public const JOB_TITLES_ONLY = 'ONLY';
    public const JOB_TITLES_EXCEPT = 'EXCEPT';

    /**
     * @ORM\Column(name="id", type="integer")
     * @ORM\Id
     * @ORM\GeneratedValue(strategy="AUTO")
     */
    private ?int $id = null;

    /**
     * @ORM\Column(name="sort_order", type="integer")
     */
    private int $sortOrder;

    /**
     * NULL = Exempt
     *
     * @ORM\ManyToOne(targetEntity="OrangeHRM\Entity\WfoPolicy")
     * @ORM\JoinColumn(name="policy_id", referencedColumnName="id", nullable=true)
     */
    private ?WfoPolicy $policy = null;

    /**
     * @var int[]
     *
     * @ORM\Column(name="subunit_ids", type="json")
     */
    private array $subunitIds = [];

    /**
     * @ORM\Column(name="include_children", type="boolean", options={"default" : 1})
     */
    private bool $includeChildren = true;

    /**
     * @ORM\Column(name="job_title_mode", type="string", length=16)
     */
    private string $jobTitleMode = self::JOB_TITLES_ANY;

    /**
     * @var int[]
     *
     * @ORM\Column(name="job_title_ids", type="json")
     */
    private array $jobTitleIds = [];

    /**
     * @var int[]
     *
     * @ORM\Column(name="location_ids", type="json")
     */
    private array $locationIds = [];

    /**
     * Always []: employment status is no longer a criterion. Kept mapped for rollback (the column is NOT NULL).
     * @var int[]
     *
     * @ORM\Column(name="emp_status_ids", type="json")
     */
    private array $empStatusIds = [];

    /**
     * NULL = an organisation rule (sub-units, job titles, locations); a list = a rule naming these employees only
     * @var int[]|null
     * @ORM\Column(name="emp_numbers", type="json", nullable=true)
     */
    private ?array $empNumbers = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getSortOrder(): int
    {
        return $this->sortOrder;
    }

    public function setSortOrder(int $sortOrder): self
    {
        $this->sortOrder = $sortOrder;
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

    /**
     * @return int[]
     */
    public function getSubunitIds(): array
    {
        return $this->subunitIds;
    }

    /**
     * @param int[] $subunitIds
     */
    public function setSubunitIds(array $subunitIds): self
    {
        $this->subunitIds = $subunitIds;
        return $this;
    }

    public function isIncludeChildren(): bool
    {
        return $this->includeChildren;
    }

    public function setIncludeChildren(bool $includeChildren): self
    {
        $this->includeChildren = $includeChildren;
        return $this;
    }

    public function getJobTitleMode(): string
    {
        return $this->jobTitleMode;
    }

    public function setJobTitleMode(string $jobTitleMode): self
    {
        $this->jobTitleMode = $jobTitleMode;
        return $this;
    }

    /**
     * @return int[]
     */
    public function getJobTitleIds(): array
    {
        return $this->jobTitleIds;
    }

    /**
     * @param int[] $jobTitleIds
     */
    public function setJobTitleIds(array $jobTitleIds): self
    {
        $this->jobTitleIds = $jobTitleIds;
        return $this;
    }

    /**
     * @return int[]
     */
    public function getLocationIds(): array
    {
        return $this->locationIds;
    }

    /**
     * @param int[] $locationIds
     */
    public function setLocationIds(array $locationIds): self
    {
        $this->locationIds = $locationIds;
        return $this;
    }

    /**
     * @return int[]|null
     */
    public function getEmpNumbers(): ?array
    {
        return $this->empNumbers;
    }

    /**
     * @param int[]|null $empNumbers
     */
    public function setEmpNumbers(?array $empNumbers): self
    {
        $this->empNumbers = $empNumbers;
        return $this;
    }

    /**
     * Whether the rule names employees instead of matching on organisation criteria
     */
    public function isNamed(): bool
    {
        return $this->empNumbers !== null;
    }
}
