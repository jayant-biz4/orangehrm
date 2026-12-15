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
 * @ORM\Table(name="ohrm_wfo_day_result")
 * @ORM\Entity
 */
class WfoDayResult
{
    public const STATUS_ATTENDED = 'ATTENDED';
    public const STATUS_ATTENDED_MANUAL = 'ATTENDED_MANUAL';
    public const STATUS_EXCUSED = 'EXCUSED';
    public const STATUS_EXCUSED_PENDING = 'EXCUSED_PENDING';
    public const STATUS_MISSED_OPEN = 'MISSED_OPEN';
    public const STATUS_MADE_UP = 'MADE_UP';
    public const STATUS_VIOLATION = 'VIOLATION';
    public const STATUS_NOT_EVALUATED = 'NOT_EVALUATED';
    public const STATUS_EXTRA = 'EXTRA';
    public const STATUS_NOT_YET = 'NOT_YET';
    public const REASON_HOLIDAY = 'HOLIDAY';
    public const REASON_LEAVE = 'LEAVE';
    public const REASON_HOMETOWN = 'HOMETOWN';
    public const REASON_WAIVED = 'WAIVED';
    public const REASON_CLIENT_POSTING = 'CLIENT_POSTING';
    public const REASON_NO_SCHEDULE = 'NO_SCHEDULE';
    public const REASON_TERMINATED = 'TERMINATED';
    public const REASON_NO_PRESENCE_SOURCE = 'NO_PRESENCE_SOURCE';
    public const EXPECTED_NONE = 'NONE';
    public const EXPECTED_SCHEDULED = 'SCHEDULED';
    public const EXPECTED_BLOCK = 'BLOCK';
    public const SOURCE_DEVICE = 'DEVICE';
    public const SOURCE_MANUAL = 'MANUAL';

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
     * @ORM\Column(name="policy_version_id", type="integer", nullable=true)
     */
    private ?int $policyVersionId = null;

    /**
     * @ORM\Column(name="expected", type="string", length=16)
     */
    private string $expected;

    /**
     * @ORM\Column(name="makeup_named", type="boolean")
     */
    private bool $makeupNamed = false;

    /**
     * @ORM\Column(name="status", type="string", length=16)
     */
    private string $status;

    /**
     * @ORM\Column(name="reason", type="string", length=16, nullable=true)
     */
    private ?string $reason = null;

    /**
     * @ORM\Column(name="present_source", type="string", length=16, nullable=true)
     */
    private ?string $presentSource = null;

    /**
     * @ORM\Column(name="web_punch_only", type="boolean")
     */
    private bool $webPunchOnly = false;

    /**
     * @ORM\Column(name="device_in", type="time", nullable=true)
     */
    private ?DateTimeInterface $deviceIn = null;

    /**
     * @ORM\Column(name="device_out", type="time", nullable=true)
     */
    private ?DateTimeInterface $deviceOut = null;

    /**
     * @ORM\Column(name="makeup_day", type="date", nullable=true)
     */
    private ?DateTimeInterface $makeupDay = null;

    /**
     * @ORM\Column(name="makeup_for", type="date", nullable=true)
     */
    private ?DateTimeInterface $makeupFor = null;

    /**
     * @ORM\Column(name="window_end", type="date", nullable=true)
     */
    private ?DateTimeInterface $windowEnd = null;

    /**
     * @ORM\Column(name="flag_no_approval", type="boolean")
     */
    private bool $flagNoApproval = false;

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

    public function getDate(): DateTimeInterface
    {
        return $this->date;
    }

    public function setDate(DateTimeInterface $date): self
    {
        $this->date = $date;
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

    public function getExpected(): string
    {
        return $this->expected;
    }

    public function setExpected(string $expected): self
    {
        $this->expected = $expected;
        return $this;
    }

    public function isMakeupNamed(): bool
    {
        return $this->makeupNamed;
    }

    public function setMakeupNamed(bool $makeupNamed): self
    {
        $this->makeupNamed = $makeupNamed;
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

    public function getReason(): ?string
    {
        return $this->reason;
    }

    public function setReason(?string $reason): self
    {
        $this->reason = $reason;
        return $this;
    }

    public function getPresentSource(): ?string
    {
        return $this->presentSource;
    }

    public function setPresentSource(?string $presentSource): self
    {
        $this->presentSource = $presentSource;
        return $this;
    }

    public function isWebPunchOnly(): bool
    {
        return $this->webPunchOnly;
    }

    public function setWebPunchOnly(bool $webPunchOnly): self
    {
        $this->webPunchOnly = $webPunchOnly;
        return $this;
    }

    public function getDeviceIn(): ?DateTimeInterface
    {
        return $this->deviceIn;
    }

    public function setDeviceIn(?DateTimeInterface $deviceIn): self
    {
        $this->deviceIn = $deviceIn;
        return $this;
    }

    public function getDeviceOut(): ?DateTimeInterface
    {
        return $this->deviceOut;
    }

    public function setDeviceOut(?DateTimeInterface $deviceOut): self
    {
        $this->deviceOut = $deviceOut;
        return $this;
    }

    public function getMakeupDay(): ?DateTimeInterface
    {
        return $this->makeupDay;
    }

    public function setMakeupDay(?DateTimeInterface $makeupDay): self
    {
        $this->makeupDay = $makeupDay;
        return $this;
    }

    public function getMakeupFor(): ?DateTimeInterface
    {
        return $this->makeupFor;
    }

    public function setMakeupFor(?DateTimeInterface $makeupFor): self
    {
        $this->makeupFor = $makeupFor;
        return $this;
    }

    public function getWindowEnd(): ?DateTimeInterface
    {
        return $this->windowEnd;
    }

    public function setWindowEnd(?DateTimeInterface $windowEnd): self
    {
        $this->windowEnd = $windowEnd;
        return $this;
    }

    public function isFlagNoApproval(): bool
    {
        return $this->flagNoApproval;
    }

    public function setFlagNoApproval(bool $flagNoApproval): self
    {
        $this->flagNoApproval = $flagNoApproval;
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
