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

use DateTime;
use DateTimeInterface;
use Doctrine\ORM\Mapping as ORM;

/**
 * Fork patch (eSSL device), see docs/fork-essl-device.md.
 * The first and last device punch of an employee's work day: office presence even when the day's attendance
 * record belongs to another source. Written by the device import (raw SQL); mapped for the GDPR purge.
 * Times are stored like attendance records: UTC, and the wall-clock time with its offset.
 *
 * @ORM\Table(name="ohrm_attendance_device_presence")
 * @ORM\Entity
 */
class AttendanceDevicePresence
{
    /**
     * @ORM\Column(name="id", type="integer")
     * @ORM\Id
     * @ORM\GeneratedValue(strategy="AUTO")
     */
    private int $id;

    /**
     * @ORM\ManyToOne(targetEntity="OrangeHRM\Entity\Employee")
     * @ORM\JoinColumn(name="emp_number", referencedColumnName="emp_number", nullable=false, onDelete="CASCADE")
     */
    private Employee $employee;

    /**
     * @ORM\ManyToOne(targetEntity="OrangeHRM\Entity\AttendanceSource")
     * @ORM\JoinColumn(name="source_id", referencedColumnName="id", nullable=false)
     */
    private AttendanceSource $source;

    /**
     * @ORM\Column(name="work_date", type="date")
     */
    private DateTimeInterface $workDate;

    /**
     * @ORM\Column(name="first_utc", type="datetime")
     */
    private DateTime $firstUtc;

    /**
     * @ORM\Column(name="last_utc", type="datetime")
     */
    private DateTime $lastUtc;

    /**
     * @ORM\Column(name="first_user_time", type="datetime")
     */
    private DateTime $firstUserTime;

    /**
     * @ORM\Column(name="last_user_time", type="datetime")
     */
    private DateTime $lastUserTime;

    /**
     * @ORM\Column(name="timezone_offset", type="string", length=8)
     */
    private string $timezoneOffset;

    /**
     * @ORM\Column(name="timezone_name", type="string", length=64)
     */
    private string $timezoneName;

    /**
     * @ORM\Column(name="updated_at", type="datetime")
     */
    private DateTime $updatedAt;

    public function getId(): int
    {
        return $this->id;
    }

    public function getEmployee(): Employee
    {
        return $this->employee;
    }

    public function getSource(): AttendanceSource
    {
        return $this->source;
    }

    public function getWorkDate(): DateTimeInterface
    {
        return $this->workDate;
    }

    public function getFirstUserTime(): DateTime
    {
        return $this->firstUserTime;
    }

    public function getLastUserTime(): DateTime
    {
        return $this->lastUserTime;
    }
}
