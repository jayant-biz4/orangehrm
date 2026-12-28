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
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

/**
 * Fork patch (WFO): one bulk assign run. Filters keep the names they had when it ran. created_at is UTC.
 *
 * @ORM\Table(name="ohrm_wfo_bulk_assignment")
 * @ORM\Entity
 */
class WfoBulkAssignment
{
    /**
     * @ORM\Column(name="id", type="integer")
     * @ORM\Id
     * @ORM\GeneratedValue(strategy="AUTO")
     */
    private ?int $id = null;

    /**
     * null = Exempt
     *
     * @ORM\ManyToOne(targetEntity="OrangeHRM\Entity\WfoPolicy")
     * @ORM\JoinColumn(name="policy_id", referencedColumnName="id", nullable=true)
     */
    private ?WfoPolicy $policy = null;

    /**
     * @ORM\Column(name="effective_from", type="date")
     */
    private DateTimeInterface $effectiveFrom;

    /**
     * filter key => [{id, name}]
     *
     * @ORM\Column(name="filters", type="json")
     */
    private array $filters = [];

    /**
     * @ORM\Column(name="assigned_count", type="integer")
     */
    private int $assignedCount = 0;

    /**
     * @ORM\Column(name="skipped_count", type="integer")
     */
    private int $skippedCount = 0;

    /**
     * @ORM\ManyToOne(targetEntity="OrangeHRM\Entity\User")
     * @ORM\JoinColumn(name="created_by", referencedColumnName="id", nullable=true)
     */
    private ?User $createdBy = null;

    /**
     * @ORM\Column(name="created_at", type="datetime")
     */
    private DateTimeInterface $createdAt;

    /**
     * @var Collection<int, WfoBulkAssignmentSkip>
     *
     * @ORM\OneToMany(targetEntity="OrangeHRM\Entity\WfoBulkAssignmentSkip", mappedBy="bulkAssignment")
     */
    private Collection $skips;

    public function __construct()
    {
        $this->skips = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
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

    public function getFilters(): array
    {
        return $this->filters;
    }

    public function setFilters(array $filters): self
    {
        $this->filters = $filters;
        return $this;
    }

    public function getAssignedCount(): int
    {
        return $this->assignedCount;
    }

    public function setAssignedCount(int $assignedCount): self
    {
        $this->assignedCount = $assignedCount;
        return $this;
    }

    public function getSkippedCount(): int
    {
        return $this->skippedCount;
    }

    public function setSkippedCount(int $skippedCount): self
    {
        $this->skippedCount = $skippedCount;
        return $this;
    }

    public function getCreatedBy(): ?User
    {
        return $this->createdBy;
    }

    public function setCreatedBy(?User $createdBy): self
    {
        $this->createdBy = $createdBy;
        return $this;
    }

    public function getCreatedAt(): DateTimeInterface
    {
        return $this->createdAt;
    }

    public function setCreatedAt(DateTimeInterface $createdAt): self
    {
        $this->createdAt = $createdAt;
        return $this;
    }

    /**
     * @return Collection<int, WfoBulkAssignmentSkip>
     */
    public function getSkips(): Collection
    {
        return $this->skips;
    }
}
