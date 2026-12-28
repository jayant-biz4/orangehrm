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

namespace OrangeHRM\Wfo\Dto;

use DateTimeInterface;
use OrangeHRM\Core\Dto\FilterParams;

/**
 * Fork patch (WFO): home-town request lists, newest from date first
 */
class WfoHometownSearchFilterParams extends FilterParams
{
    public const ALLOWED_SORT_FIELDS = ['request.fromDate'];

    private ?int $empNumber = null;
    /**
     * @var int[]|null the employees the caller may see; null = all, [] = none
     */
    private ?array $empNumbers = null;
    private ?string $status = null;
    private ?DateTimeInterface $fromDate = null;
    private ?DateTimeInterface $toDate = null;
    private ?int $locationId = null;
    private bool $pendingFirst = false;

    public function __construct()
    {
        $this->setSortField('request.fromDate');
        $this->setSortOrder('DESC');
    }

    public function getEmpNumber(): ?int
    {
        return $this->empNumber;
    }

    public function setEmpNumber(?int $empNumber): void
    {
        $this->empNumber = $empNumber;
    }

    /**
     * @return int[]|null
     */
    public function getEmpNumbers(): ?array
    {
        return $this->empNumbers;
    }

    /**
     * @param int[]|null $empNumbers null = all employees, [] = none visible
     */
    public function setEmpNumbers(?array $empNumbers): void
    {
        $this->empNumbers = $empNumbers;
    }

    public function getStatus(): ?string
    {
        return $this->status;
    }

    public function setStatus(?string $status): void
    {
        $this->status = $status;
    }

    /**
     * Start of the range: requests whose period reaches it
     */
    public function getFromDate(): ?DateTimeInterface
    {
        return $this->fromDate;
    }

    public function setFromDate(?DateTimeInterface $fromDate): void
    {
        $this->fromDate = $fromDate;
    }

    /**
     * End of the range: requests whose period starts on or before it
     */
    public function getToDate(): ?DateTimeInterface
    {
        return $this->toDate;
    }

    public function setToDate(?DateTimeInterface $toDate): void
    {
        $this->toDate = $toDate;
    }

    /**
     * The employee's current location
     */
    public function getLocationId(): ?int
    {
        return $this->locationId;
    }

    public function setLocationId(?int $locationId): void
    {
        $this->locationId = $locationId;
    }

    /**
     * Pending requests before the others, each part in the sort order
     */
    public function isPendingFirst(): bool
    {
        return $this->pendingFirst;
    }

    public function setPendingFirst(bool $pendingFirst): void
    {
        $this->pendingFirst = $pendingFirst;
    }
}
