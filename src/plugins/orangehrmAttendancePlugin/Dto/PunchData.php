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
use DateTimeZone;

/**
 * Fork patch (attendance sources): one punch, as a source plugin gives it to AttendancePunchService.
 * A null note keeps the record's current note when the punch replaces an existing one.
 */
class PunchData
{
    private int $empNumber;
    private DateTime $userTime;
    private DateTimeZone $timezone;
    private ?string $note;

    /**
     * @param DateTime $userTime the punch time in $timezone
     */
    public function __construct(int $empNumber, DateTime $userTime, DateTimeZone $timezone, ?string $note = null)
    {
        $this->empNumber = $empNumber;
        $this->userTime = new DateTime($userTime->format('Y-m-d H:i:s'), $timezone);
        $this->timezone = $timezone;
        $this->note = $note;
    }

    public function getEmpNumber(): int
    {
        return $this->empNumber;
    }

    public function getUserTime(): DateTime
    {
        return clone $this->userTime;
    }

    public function getUtcTime(): DateTime
    {
        return (clone $this->userTime)->setTimezone(new DateTimeZone('UTC'));
    }

    /**
     * @return string hours from UTC, as the web punch stores it, e.g. "5.5"
     */
    public function getTimezoneOffset(): string
    {
        return (string)($this->userTime->getOffset() / 3600);
    }

    public function getTimezoneName(): string
    {
        return $this->timezone->getName();
    }

    public function getNote(): ?string
    {
        return $this->note;
    }
}
