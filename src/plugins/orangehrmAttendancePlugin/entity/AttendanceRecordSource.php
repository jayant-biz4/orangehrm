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
use Doctrine\ORM\Mapping as ORM;

/**
 * Fork patch (attendance sources): the source of an attendance record's punch in and punch out.
 * A record without a row reads as source `unknown`. See docs/fork-attendance-sources.md
 *
 * @ORM\Table(name="ohrm_attendance_record_source")
 * @ORM\Entity
 */
class AttendanceRecordSource
{
    /**
     * @ORM\Id
     * @ORM\OneToOne(targetEntity="OrangeHRM\Entity\AttendanceRecord")
     * @ORM\JoinColumn(name="attendance_record_id", referencedColumnName="id")
     */
    private AttendanceRecord $attendanceRecord;

    /**
     * @ORM\ManyToOne(targetEntity="OrangeHRM\Entity\AttendanceSource")
     * @ORM\JoinColumn(name="punch_in_source_id", referencedColumnName="id", nullable=false)
     */
    private AttendanceSource $punchInSource;

    /**
     * @ORM\ManyToOne(targetEntity="OrangeHRM\Entity\AttendanceSource")
     * @ORM\JoinColumn(name="punch_out_source_id", referencedColumnName="id", nullable=true)
     */
    private ?AttendanceSource $punchOutSource = null;

    /**
     * @ORM\Column(name="punch_in_edited_at", type="datetime", nullable=true)
     */
    private ?DateTime $punchInEditedAt = null;

    /**
     * @ORM\Column(name="punch_out_edited_at", type="datetime", nullable=true)
     */
    private ?DateTime $punchOutEditedAt = null;

    /**
     * OAuth client (ohrm_oauth2_client.id) that sent the punch; null for a browser session
     * @ORM\Column(name="punch_in_client_id", type="integer", nullable=true)
     */
    private ?int $punchInClientId = null;

    /**
     * @ORM\Column(name="punch_out_client_id", type="integer", nullable=true)
     */
    private ?int $punchOutClientId = null;

    public function getAttendanceRecord(): AttendanceRecord
    {
        return $this->attendanceRecord;
    }

    public function setAttendanceRecord(AttendanceRecord $attendanceRecord): void
    {
        $this->attendanceRecord = $attendanceRecord;
    }

    public function getPunchInSource(): AttendanceSource
    {
        return $this->punchInSource;
    }

    public function setPunchInSource(AttendanceSource $punchInSource): void
    {
        $this->punchInSource = $punchInSource;
    }

    public function getPunchOutSource(): ?AttendanceSource
    {
        return $this->punchOutSource;
    }

    public function setPunchOutSource(?AttendanceSource $punchOutSource): void
    {
        $this->punchOutSource = $punchOutSource;
    }

    public function getPunchInEditedAt(): ?DateTime
    {
        return $this->punchInEditedAt;
    }

    public function setPunchInEditedAt(?DateTime $punchInEditedAt): void
    {
        $this->punchInEditedAt = $punchInEditedAt;
    }

    public function getPunchOutEditedAt(): ?DateTime
    {
        return $this->punchOutEditedAt;
    }

    public function setPunchOutEditedAt(?DateTime $punchOutEditedAt): void
    {
        $this->punchOutEditedAt = $punchOutEditedAt;
    }

    public function getPunchInClientId(): ?int
    {
        return $this->punchInClientId;
    }

    public function setPunchInClientId(?int $punchInClientId): void
    {
        $this->punchInClientId = $punchInClientId;
    }

    public function getPunchOutClientId(): ?int
    {
        return $this->punchOutClientId;
    }

    public function setPunchOutClientId(?int $punchOutClientId): void
    {
        $this->punchOutClientId = $punchOutClientId;
    }
}
