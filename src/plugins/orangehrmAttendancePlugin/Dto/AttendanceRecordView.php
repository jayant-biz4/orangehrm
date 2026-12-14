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

namespace OrangeHRM\Attendance\Dto;

use DateTime;

/**
 * Fork patch (attendance sources): an attendance record as other plugins see it, with the source of each punch.
 * Read only: its times are copies.
 */
class AttendanceRecordView
{
    private int $id;
    private int $empNumber;
    private string $state;
    private DateTime $punchInUserTime;
    private DateTime $punchInUtcTime;
    private ?string $punchInTimezoneName;
    private ?string $punchInNote;
    private ?DateTime $punchOutUserTime;
    private ?DateTime $punchOutUtcTime;
    private ?string $punchOutNote;
    private string $inSource;
    private ?string $outSource;
    private ?DateTime $inEditedAt;
    private ?DateTime $outEditedAt;

    public function __construct(
        int $id,
        int $empNumber,
        string $state,
        DateTime $punchInUserTime,
        DateTime $punchInUtcTime,
        ?string $punchInTimezoneName,
        ?string $punchInNote,
        ?DateTime $punchOutUserTime,
        ?DateTime $punchOutUtcTime,
        ?string $punchOutNote,
        string $inSource,
        ?string $outSource,
        ?DateTime $inEditedAt,
        ?DateTime $outEditedAt
    ) {
        $this->id = $id;
        $this->empNumber = $empNumber;
        $this->state = $state;
        $this->punchInUserTime = clone $punchInUserTime;
        $this->punchInUtcTime = clone $punchInUtcTime;
        $this->punchInTimezoneName = $punchInTimezoneName;
        $this->punchInNote = $punchInNote;
        $this->punchOutUserTime = $punchOutUserTime ? clone $punchOutUserTime : null;
        $this->punchOutUtcTime = $punchOutUtcTime ? clone $punchOutUtcTime : null;
        $this->punchOutNote = $punchOutNote;
        $this->inSource = $inSource;
        $this->outSource = $outSource;
        $this->inEditedAt = $inEditedAt ? clone $inEditedAt : null;
        $this->outEditedAt = $outEditedAt ? clone $outEditedAt : null;
    }

    public function getId(): int
    {
        return $this->id;
    }

    public function getEmpNumber(): int
    {
        return $this->empNumber;
    }

    public function getState(): string
    {
        return $this->state;
    }

    /**
     * @return DateTime wall-clock time of the punch's timezone
     */
    public function getPunchInUserTime(): DateTime
    {
        return clone $this->punchInUserTime;
    }

    public function getPunchInUtcTime(): DateTime
    {
        return clone $this->punchInUtcTime;
    }

    public function getPunchInTimezoneName(): ?string
    {
        return $this->punchInTimezoneName;
    }

    public function getPunchInNote(): ?string
    {
        return $this->punchInNote;
    }

    public function getPunchOutUserTime(): ?DateTime
    {
        return $this->punchOutUserTime ? clone $this->punchOutUserTime : null;
    }

    public function getPunchOutUtcTime(): ?DateTime
    {
        return $this->punchOutUtcTime ? clone $this->punchOutUtcTime : null;
    }

    public function getPunchOutNote(): ?string
    {
        return $this->punchOutNote;
    }

    public function getInSource(): string
    {
        return $this->inSource;
    }

    /**
     * @return string|null null while punched in
     */
    public function getOutSource(): ?string
    {
        return $this->outSource;
    }

    public function getInEditedAt(): ?DateTime
    {
        return $this->inEditedAt ? clone $this->inEditedAt : null;
    }

    public function getOutEditedAt(): ?DateTime
    {
        return $this->outEditedAt ? clone $this->outEditedAt : null;
    }
}
