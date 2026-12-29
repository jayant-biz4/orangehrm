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
use OrangeHRM\Wfo\Traits\Entity\WfoAuditTrait;

/**
 * Fork patch (WFO)
 * A home-town period request (FR-8): from_date/to_date are the dates in force, requested_* what was applied for.
 * decided_at and cancelled_at are UTC
 *
 * @ORM\Table(name="ohrm_wfo_hometown_request")
 * @ORM\Entity
 */
class WfoHometownRequest
{
    use WfoAuditTrait;

    public const STATUS_PENDING = 'PENDING';
    public const STATUS_APPROVED = 'APPROVED';
    public const STATUS_REJECTED = 'REJECTED';
    public const STATUS_CANCELLED = 'CANCELLED';
    public const STATUS_INFO_REQUESTED = 'INFO_REQUESTED';
    /**
     * Statuses that hold the days (a new request can't overlap them)
     */
    public const ACTIVE_STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_INFO_REQUESTED,
        self::STATUS_APPROVED,
    ];

    public const SOURCE_EMPLOYEE = 'EMPLOYEE';
    public const SOURCE_HR = 'HR';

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
     * @ORM\Column(name="requested_from", type="date")
     */
    private DateTimeInterface $requestedFrom;

    /**
     * @ORM\Column(name="requested_to", type="date")
     */
    private DateTimeInterface $requestedTo;

    /**
     * @ORM\Column(name="from_date", type="date")
     */
    private DateTimeInterface $fromDate;

    /**
     * @ORM\Column(name="to_date", type="date")
     */
    private DateTimeInterface $toDate;

    /**
     * @ORM\Column(name="home_town", type="string", length=100)
     */
    private string $homeTown;

    /**
     * @ORM\Column(name="reason", type="text")
     */
    private string $reason;

    /**
     * @ORM\Column(name="status", type="string", length=32)
     */
    private string $status = self::STATUS_PENDING;

    /**
     * @ORM\Column(name="source", type="string", length=32)
     */
    private string $source = self::SOURCE_EMPLOYEE;

    /**
     * @var int[]|null emp numbers of the managers HR consulted
     *
     * @ORM\Column(name="consulted", type="json", nullable=true)
     */
    private ?array $consulted = null;

    /**
     * @ORM\Column(name="manager_comments", type="text", nullable=true)
     */
    private ?string $managerComments = null;

    /**
     * @var Collection<int, WfoHometownNote>
     *
     * @ORM\OneToMany(targetEntity="OrangeHRM\Entity\WfoHometownNote", mappedBy="request")
     * @ORM\OrderBy({"createdAt"="ASC", "id"="ASC"})
     */
    private Collection $notes;

    /**
     * @ORM\Column(name="decision_comment", type="text", nullable=true)
     */
    private ?string $decisionComment = null;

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
     * @ORM\ManyToOne(targetEntity="OrangeHRM\Entity\User")
     * @ORM\JoinColumn(name="cancelled_by", referencedColumnName="id", nullable=true)
     */
    private ?User $cancelledBy = null;

    /**
     * @ORM\Column(name="cancelled_at", type="datetime", nullable=true)
     */
    private ?DateTimeInterface $cancelledAt = null;

    public function __construct()
    {
        $this->notes = new ArrayCollection();
    }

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

    public function getRequestedFrom(): DateTimeInterface
    {
        return $this->requestedFrom;
    }

    public function setRequestedFrom(DateTimeInterface $requestedFrom): self
    {
        $this->requestedFrom = $requestedFrom;
        return $this;
    }

    public function getRequestedTo(): DateTimeInterface
    {
        return $this->requestedTo;
    }

    public function setRequestedTo(DateTimeInterface $requestedTo): self
    {
        $this->requestedTo = $requestedTo;
        return $this;
    }

    public function getFromDate(): DateTimeInterface
    {
        return $this->fromDate;
    }

    public function setFromDate(DateTimeInterface $fromDate): self
    {
        $this->fromDate = $fromDate;
        return $this;
    }

    public function getToDate(): DateTimeInterface
    {
        return $this->toDate;
    }

    public function setToDate(DateTimeInterface $toDate): self
    {
        $this->toDate = $toDate;
        return $this;
    }

    public function getHomeTown(): string
    {
        return $this->homeTown;
    }

    public function setHomeTown(string $homeTown): self
    {
        $this->homeTown = $homeTown;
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

    public function getStatus(): string
    {
        return $this->status;
    }

    public function setStatus(string $status): self
    {
        $this->status = $status;
        return $this;
    }

    public function getSource(): string
    {
        return $this->source;
    }

    public function setSource(string $source): self
    {
        $this->source = $source;
        return $this;
    }

    /**
     * @return int[]|null
     */
    public function getConsulted(): ?array
    {
        return $this->consulted;
    }

    /**
     * @param int[]|null $consulted
     */
    public function setConsulted(?array $consulted): self
    {
        $this->consulted = $consulted;
        return $this;
    }

    public function getManagerComments(): ?string
    {
        return $this->managerComments;
    }

    public function setManagerComments(?string $managerComments): self
    {
        $this->managerComments = $managerComments;
        return $this;
    }

    public function addNote(WfoHometownNote $note): self
    {
        $note->setRequest($this);
        $this->notes->add($note);
        return $this;
    }

    /**
     * @return WfoHometownNote[] oldest first
     */
    public function getNotes(): array
    {
        return $this->notes->toArray();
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

    public function getCancelledBy(): ?User
    {
        return $this->cancelledBy;
    }

    public function setCancelledBy(?User $cancelledBy): self
    {
        $this->cancelledBy = $cancelledBy;
        return $this;
    }

    public function getCancelledAt(): ?DateTimeInterface
    {
        return $this->cancelledAt;
    }

    public function setCancelledAt(?DateTimeInterface $cancelledAt): self
    {
        $this->cancelledAt = $cancelledAt;
        return $this;
    }
}
