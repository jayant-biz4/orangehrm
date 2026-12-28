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
 *
 * @ORM\Table(name="ohrm_wfo_schedule")
 * @ORM\Entity
 */
class WfoSchedule
{
    use WfoAuditTrait;
    public const WEEKDAY_NAMES = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];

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
     * @ORM\Column(name="effective_from", type="date")
     */
    private DateTimeInterface $effectiveFrom;

    /**
     * @ORM\Column(name="weekdays", type="smallint", options={"unsigned" : true})
     */
    private int $weekdays;

    /**
     * The upload that set this schedule (null = an edit, or set up earlier)
     *
     * @ORM\ManyToOne(targetEntity="OrangeHRM\Entity\WfoScheduleUpload")
     * @ORM\JoinColumn(name="upload_id", referencedColumnName="id", nullable=true, onDelete="SET NULL")
     */
    private ?WfoScheduleUpload $upload = null;

    /**
     * @ORM\Column(name="remark", type="string", length=255, nullable=true)
     */
    private ?string $remark = null;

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

    public function getEffectiveFrom(): DateTimeInterface
    {
        return $this->effectiveFrom;
    }

    public function setEffectiveFrom(DateTimeInterface $effectiveFrom): self
    {
        $this->effectiveFrom = $effectiveFrom;
        return $this;
    }

    public function getWeekdays(): int
    {
        return $this->weekdays;
    }

    public function setWeekdays(int $weekdays): self
    {
        $this->weekdays = $weekdays;
        return $this;
    }

    public function getUpload(): ?WfoScheduleUpload
    {
        return $this->upload;
    }

    public function setUpload(?WfoScheduleUpload $upload): self
    {
        $this->upload = $upload;
        return $this;
    }

    public function getRemark(): ?string
    {
        return $this->remark;
    }

    public function setRemark(?string $remark): self
    {
        $this->remark = $remark;
        return $this;
    }

    /**
     * @return string[] e.g. ['Tue', 'Thu']
     */
    public function getWeekdayNames(): array
    {
        $names = [];
        foreach (self::WEEKDAY_NAMES as $bit => $name) {
            if ($this->weekdays & (1 << $bit)) {
                $names[] = $name;
            }
        }
        return $names;
    }

    /**
     * @param string[] $names e.g. ['Tue', 'Thu']
     */
    public static function weekdaysFromNames(array $names): int
    {
        $weekdays = 0;
        foreach ($names as $name) {
            $bit = array_search($name, self::WEEKDAY_NAMES, true);
            if ($bit !== false) {
                $weekdays |= 1 << $bit;
            }
        }
        return $weekdays;
    }
}
