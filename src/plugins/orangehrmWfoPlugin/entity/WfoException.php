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
 * An exception for one expected day (FR-7). decided_at is UTC
 *
 * @ORM\Table(name="ohrm_wfo_exception")
 * @ORM\Entity
 */
class WfoException
{
    use WfoAuditTrait;

    public const STATUS_PENDING = 'PENDING';
    public const STATUS_APPROVED_MAKEUP = 'APPROVED_MAKEUP';
    public const STATUS_APPROVED_WAIVED = 'APPROVED_WAIVED';
    public const STATUS_REJECTED = 'REJECTED';
    public const STATUS_CANCELLED = 'CANCELLED';
    /**
     * Statuses that hold the date (and the named make-up date)
     */
    public const ACTIVE_STATUSES = [self::STATUS_PENDING, self::STATUS_APPROVED_MAKEUP, self::STATUS_APPROVED_WAIVED];
    public const APPROVED_STATUSES = [self::STATUS_APPROVED_MAKEUP, self::STATUS_APPROVED_WAIVED];

    public const CATEGORY_PERSONAL = 'PERSONAL';
    public const CATEGORY_ILLNESS = 'ILLNESS';
    public const CATEGORY_OFFICIAL = 'OFFICIAL';
    public const CATEGORY_OTHER = 'OTHER';
    public const CATEGORIES = [
        self::CATEGORY_PERSONAL,
        self::CATEGORY_ILLNESS,
        self::CATEGORY_OFFICIAL,
        self::CATEGORY_OTHER,
    ];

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
     * @ORM\Column(name="date", type="date")
     */
    private DateTimeInterface $date;

    /**
     * @ORM\Column(name="category", type="string", length=32)
     */
    private string $category;

    /**
     * @ORM\Column(name="reason", type="string", length=1000)
     */
    private string $reason;

    /**
     * @ORM\Column(name="makeup_date", type="date", nullable=true)
     */
    private ?DateTimeInterface $makeupDate = null;

    /**
     * @ORM\Column(name="status", type="string", length=32)
     */
    private string $status = self::STATUS_PENDING;

    /**
     * @ORM\Column(name="cancel_reason", type="string", length=1000, nullable=true)
     */
    private ?string $cancelReason = null;

    /**
     * @ORM\Column(name="raised_by_hr", type="boolean")
     */
    private bool $raisedByHr = false;

    /**
     * @ORM\ManyToOne(targetEntity="OrangeHRM\Entity\User")
     * @ORM\JoinColumn(name="decided_by", referencedColumnName="id", nullable=true)
     */
    private ?User $decidedBy = null;

    /**
     * @ORM\Column(name="decided_at", type="datetime", nullable=true)
     */
    private ?DateTimeInterface $decidedAt = null;

    /**
     * @ORM\Column(name="decision_comment", type="string", length=1000, nullable=true)
     */
    private ?string $decisionComment = null;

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

    public function getDate(): DateTimeInterface
    {
        return $this->date;
    }

    public function setDate(DateTimeInterface $date): self
    {
        $this->date = $date;
        return $this;
    }

    public function getCategory(): string
    {
        return $this->category;
    }

    public function setCategory(string $category): self
    {
        $this->category = $category;
        return $this;
    }

    public function getReason(): string
    {
        return $this->reason;
    }

    public function setReason(string $reason): self
    {
        $this->reason = $reason;
        return $this;
    }

    public function getMakeupDate(): ?DateTimeInterface
    {
        return $this->makeupDate;
    }

    public function setMakeupDate(?DateTimeInterface $makeupDate): self
    {
        $this->makeupDate = $makeupDate;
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

    public function getCancelReason(): ?string
    {
        return $this->cancelReason;
    }

    public function setCancelReason(?string $cancelReason): self
    {
        $this->cancelReason = $cancelReason;
        return $this;
    }

    public function isRaisedByHr(): bool
    {
        return $this->raisedByHr;
    }

    public function setRaisedByHr(bool $raisedByHr): self
    {
        $this->raisedByHr = $raisedByHr;
        return $this;
    }

    public function getDecidedBy(): ?User
    {
        return $this->decidedBy;
    }

    public function setDecidedBy(?User $decidedBy): self
    {
        $this->decidedBy = $decidedBy;
        return $this;
    }

    public function getDecidedAt(): ?DateTimeInterface
    {
        return $this->decidedAt;
    }

    public function setDecidedAt(?DateTimeInterface $decidedAt): self
    {
        $this->decidedAt = $decidedAt;
        return $this;
    }

    public function getDecisionComment(): ?string
    {
        return $this->decisionComment;
    }

    public function setDecisionComment(?string $decisionComment): self
    {
        $this->decisionComment = $decisionComment;
        return $this;
    }
}
