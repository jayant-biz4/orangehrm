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
 * Fork patch (WFO): the compliance report's filters (plan ruling 6). Location, sub-unit (with the ones below it)
 * and job title match each day's snapshot. No employment status filter (ruling B). A limit of 0 means every row.
 */
class WfoComplianceReportSearchFilterParams extends FilterParams
{
    private string $fromDate;
    private string $toDate;
    private ?int $locationId = null;
    private ?int $subunitId = null;
    private ?int $jobTitleId = null;
    private ?int $policyId = null;
    private ?int $empNumber = null;
    private bool $includePastEmployees = false;
    private bool $onlyWithViolations = false;

    /**
     * @return string 'Y-m-d', inclusive
     */
    public function getFromDate(): string
    {
        return $this->fromDate;
    }

    public function setFromDate(string $fromDate): void
    {
        $this->fromDate = $fromDate;
    }

    /**
     * @return string 'Y-m-d', inclusive
     */
    public function getToDate(): string
    {
        return $this->toDate;
    }

    public function setToDate(string $toDate): void
    {
        $this->toDate = $toDate;
    }

    public function getLocationId(): ?int
    {
        return $this->locationId;
    }

    public function setLocationId(?int $locationId): void
    {
        $this->locationId = $locationId;
    }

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

    public function getEmpNumber(): ?int
    {
        return $this->empNumber;
    }

    public function setEmpNumber(?int $empNumber): void
    {
        $this->empNumber = $empNumber;
    }

    public function isIncludePastEmployees(): bool
    {
        return $this->includePastEmployees;
    }

    public function setIncludePastEmployees(bool $includePastEmployees): void
    {
        $this->includePastEmployees = $includePastEmployees;
    }

    public function isOnlyWithViolations(): bool
    {
        return $this->onlyWithViolations;
    }

    public function setOnlyWithViolations(bool $onlyWithViolations): void
    {
        $this->onlyWithViolations = $onlyWithViolations;
    }
}
