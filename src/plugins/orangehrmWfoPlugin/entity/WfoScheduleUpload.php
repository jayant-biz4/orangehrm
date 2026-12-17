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
 * Fork patch (WFO): one saved schedule upload, scoped to a location + sub-unit (the root sub-unit = all).
 * rows: list of {line, employeeId, empNumber|null, name|null, weekdays: string[]|null, error: string|null}
 *
 * @ORM\Table(name="ohrm_wfo_schedule_upload")
 * @ORM\Entity
 */
class WfoScheduleUpload
{
    use WfoAuditTrait;

    /**
     * @ORM\Column(name="id", type="integer")
     * @ORM\Id
     * @ORM\GeneratedValue(strategy="AUTO")
     */
    private ?int $id = null;

    /**
     * @ORM\ManyToOne(targetEntity="OrangeHRM\Entity\Location")
     * @ORM\JoinColumn(name="location_id", referencedColumnName="id", nullable=true, onDelete="SET NULL")
     */
    private ?Location $location = null;

    /**
     * @ORM\ManyToOne(targetEntity="OrangeHRM\Entity\Subunit")
     * @ORM\JoinColumn(name="subunit_id", referencedColumnName="id", nullable=true, onDelete="SET NULL")
     */
    private ?Subunit $subunit = null;

    /**
     * @ORM\Column(name="effective_from", type="date")
     */
    private DateTimeInterface $effectiveFrom;

    /**
     * @ORM\Column(name="file_name", type="string", length=100)
     */
    private string $fileName;

    /**
     * @ORM\Column(name="stored_name", type="string", length=36, options={"fixed" : true})
     */
    private string $storedName;

    /**
     * @ORM\Column(name="row_count", type="smallint")
     */
    private int $rowCount = 0;

    /**
     * @ORM\Column(name="saved_count", type="smallint")
     */
    private int $savedCount = 0;

    /**
     * @ORM\Column(name="failed_count", type="smallint")
     */
    private int $failedCount = 0;

    /**
     * @ORM\Column(name="`rows`", type="json")
     */
    private array $rows = [];

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getLocation(): ?Location
    {
        return $this->location;
    }

    public function setLocation(Location $location): self
    {
        $this->location = $location;
        return $this;
    }

    public function getSubunit(): ?Subunit
    {
        return $this->subunit;
    }

    public function setSubunit(Subunit $subunit): self
    {
        $this->subunit = $subunit;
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

    public function getFileName(): string
    {
        return $this->fileName;
    }

    public function setFileName(string $fileName): self
    {
        $this->fileName = $fileName;
        return $this;
    }

    public function getStoredName(): string
    {
        return $this->storedName;
    }

    public function setStoredName(string $storedName): self
    {
        $this->storedName = $storedName;
        return $this;
    }

    public function getRowCount(): int
    {
        return $this->rowCount;
    }

    public function setRowCount(int $rowCount): self
    {
        $this->rowCount = $rowCount;
        return $this;
    }

    public function getSavedCount(): int
    {
        return $this->savedCount;
    }

    public function setSavedCount(int $savedCount): self
    {
        $this->savedCount = $savedCount;
        return $this;
    }

    public function getFailedCount(): int
    {
        return $this->failedCount;
    }

    public function setFailedCount(int $failedCount): self
    {
        $this->failedCount = $failedCount;
        return $this;
    }

    public function getRows(): array
    {
        return $this->rows;
    }

    public function setRows(array $rows): self
    {
        $this->rows = $rows;
        return $this;
    }
}
