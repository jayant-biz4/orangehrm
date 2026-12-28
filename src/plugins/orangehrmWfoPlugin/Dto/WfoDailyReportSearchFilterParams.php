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

use OrangeHRM\Core\Dto\FilterParams;

/**
 * Fork patch (WFO): the daily report's filters (plan Task 1). A limit of 0 means every row.
 */
class WfoDailyReportSearchFilterParams extends FilterParams
{
    public const TAB_EXPECTED = 'expected';
    public const TAB_EXTRA = 'extra';
    // Expected rows without office presence: every status but attended
    public const TAB_NOT_IN = 'not_in';
    public const TABS = [self::TAB_EXPECTED, self::TAB_EXTRA, self::TAB_NOT_IN];

    private string $date;
    private string $tab = self::TAB_EXPECTED;
    private ?int $locationId = null;
    private ?int $subunitId = null;
    private ?int $jobTitleId = null;
    private ?int $policyId = null;
    private ?string $status = null;

    /**
     * @return string 'Y-m-d'
     */
    public function getDate(): string
    {
        return $this->date;
    }

    public function setDate(string $date): void
    {
        $this->date = $date;
    }

    public function getTab(): string
    {
        return $this->tab;
    }

    public function setTab(string $tab): void
    {
        $this->tab = $tab;
    }

    public function getLocationId(): ?int
    {
        return $this->locationId;
    }

    public function setLocationId(?int $locationId): void
    {
        $this->locationId = $locationId;
    }

    /**
     * Includes the sub-units below it
     */
    public function getSubunitId(): ?int
    {
        return $this->subunitId;
    }

    public function setSubunitId(?int $subunitId): void
    {
        $this->subunitId = $subunitId;
    }

    public function getJobTitleId(): ?int
    {
        return $this->jobTitleId;
    }

    public function setJobTitleId(?int $jobTitleId): void
    {
        $this->jobTitleId = $jobTitleId;
    }

    public function getPolicyId(): ?int
    {
        return $this->policyId;
    }

    public function setPolicyId(?int $policyId): void
    {
        $this->policyId = $policyId;
    }

    /**
     * The status shown, i.e. after the live overlay
     */
    public function getStatus(): ?string
    {
        return $this->status;
    }

    public function setStatus(?string $status): void
    {
        $this->status = $status;
    }
}
