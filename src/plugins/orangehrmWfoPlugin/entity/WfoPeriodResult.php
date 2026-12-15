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
 * @ORM\Table(name="ohrm_wfo_period_result")
 * @ORM\Entity
 */
class WfoPeriodResult
{
    public const STATUS_IN_PROGRESS = 'IN_PROGRESS';
    public const STATUS_COMPLIANT = 'COMPLIANT';
    public const STATUS_VIOLATION = 'VIOLATION';
    public const STATUS_NOT_EVALUATED = 'NOT_EVALUATED';
    public const PACE_ON_TRACK = 'ON_TRACK';
    public const PACE_BEHIND = 'BEHIND';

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
     * @ORM\Column(name="period_start", type="date")
     */
    private DateTimeInterface $periodStart;

    /**
     * @ORM\Column(name="period_end", type="date")
     */
    private DateTimeInterface $periodEnd;

    /**
     * @ORM\Column(name="policy_version_id", type="integer", nullable=true)
     */
    private ?int $policyVersionId = null;

    /**
     * @ORM\Column(name="required", type="integer")
     */
    private int $required = 0;

    /**
     * @ORM\Column(name="achieved", type="integer")
     */
    private int $achieved = 0;

    /**
     * @ORM\Column(name="excused", type="integer")
     */
    private int $excused = 0;

    /**
     * @ORM\Column(name="made_up", type="integer")
     */
    private int $madeUp = 0;

    /**
     * @ORM\Column(name="open_misses", type="integer")
     */
    private int $openMisses = 0;

    /**
     * @ORM\Column(name="violations", type="integer")
     */
    private int $violations = 0;

    /**
     * @ORM\Column(name="no_approval_flags", type="integer")
     */
    private int $noApprovalFlags = 0;

    /**
     * @ORM\Column(name="coverage", type="integer", nullable=true)
     */
    private ?int $coverage = null;

    /**
     * @ORM\Column(name="pace", type="string", length=16, nullable=true)
     */
    private ?string $pace = null;

    /**
     * @ORM\Column(name="status", type="string", length=16)
     */
    private string $status;

    /**
     * @ORM\Column(name="is_final", type="boolean")
     */
    private bool $isFinal = false;

    /**
     * @ORM\Column(name="location_id", type="integer", nullable=true)
     */
    private ?int $locationId = null;

    /**
     * @ORM\Column(name="subunit_id", type="integer", nullable=true)
     */
    private ?int $subunitId = null;

    /**
     * @ORM\Column(name="job_title_id", type="integer", nullable=true)
     */
    private ?int $jobTitleId = null;

    /**
     * @ORM\Column(name="evaluated_at", type="datetime")
     */
    private DateTimeInterface $evaluatedAt;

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

    public function getPeriodStart(): DateTimeInterface
    {
        return $this->periodStart;
    }

    public function setPeriodStart(DateTimeInterface $periodStart): self
    {
        $this->periodStart = $periodStart;
        return $this;
    }

    public function getPeriodEnd(): DateTimeInterface
    {
        return $this->periodEnd;
    }

    public function setPeriodEnd(DateTimeInterface $periodEnd): self
    {
        $this->periodEnd = $periodEnd;
        return $this;
    }

    public function getPolicyVersionId(): ?int
    {
        return $this->policyVersionId;
    }

    public function setPolicyVersionId(?int $policyVersionId): self
    {
        $this->policyVersionId = $policyVersionId;
        return $this;
    }

    public function getRequired(): int
    {
        return $this->required;
    }

    public function setRequired(int $required): self
    {
        $this->required = $required;
        return $this;
    }

    public function getAchieved(): int
    {
        return $this->achieved;
    }

    public function setAchieved(int $achieved): self
    {
        $this->achieved = $achieved;
        return $this;
    }

    public function getExcused(): int
    {
        return $this->excused;
    }

    public function setExcused(int $excused): self
    {
        $this->excused = $excused;
        return $this;
    }

    public function getMadeUp(): int
    {
        return $this->madeUp;
    }

    public function setMadeUp(int $madeUp): self
    {
        $this->madeUp = $madeUp;
        return $this;
    }

    public function getOpenMisses(): int
    {
        return $this->openMisses;
    }

    public function setOpenMisses(int $openMisses): self
    {
        $this->openMisses = $openMisses;
        return $this;
    }

    public function getViolations(): int
    {
        return $this->violations;
    }

    public function setViolations(int $violations): self
    {
        $this->violations = $violations;
        return $this;
    }

    public function getNoApprovalFlags(): int
    {
        return $this->noApprovalFlags;
    }

    public function setNoApprovalFlags(int $noApprovalFlags): self
    {
        $this->noApprovalFlags = $noApprovalFlags;
        return $this;
    }

    public function getCoverage(): ?int
    {
        return $this->coverage;
    }

    public function setCoverage(?int $coverage): self
    {
        $this->coverage = $coverage;
        return $this;
    }

    public function getPace(): ?string
    {
        return $this->pace;
    }

    public function setPace(?string $pace): self
    {
        $this->pace = $pace;
        return $this;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function setStatus(string $status): self
    {
        $this->status = $status;
        return $this;
    }

    public function isIsFinal(): bool
    {
        return $this->isFinal;
    }

    public function setIsFinal(bool $isFinal): self
    {
        $this->isFinal = $isFinal;
        return $this;
    }

    public function getLocationId(): ?int
    {
        return $this->locationId;
    }

    public function setLocationId(?int $locationId): self
    {
        $this->locationId = $locationId;
        return $this;
    }

    public function getSubunitId(): ?int
    {
        return $this->subunitId;
    }

    public function setSubunitId(?int $subunitId): self
    {
        $this->subunitId = $subunitId;
        return $this;
    }

    public function getJobTitleId(): ?int
    {
        return $this->jobTitleId;
    }

    public function setJobTitleId(?int $jobTitleId): self
    {
        $this->jobTitleId = $jobTitleId;
        return $this;
    }

    public function getEvaluatedAt(): DateTimeInterface
    {
        return $this->evaluatedAt;
    }

    public function setEvaluatedAt(DateTimeInterface $evaluatedAt): self
    {
        $this->evaluatedAt = $evaluatedAt;
        return $this;
    }
}
