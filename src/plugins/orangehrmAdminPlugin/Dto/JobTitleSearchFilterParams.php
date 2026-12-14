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

namespace OrangeHRM\Admin\Dto;

use OrangeHRM\Core\Dto\FilterParams;

class JobTitleSearchFilterParams extends FilterParams
{
    public const ALLOWED_SORT_FIELDS = ['jt.jobTitleName','jt.jobDescription'];

    private ?bool $activeOnly = null;

    // Fork patch (job title sub-units): job titles used in this sub-unit, including those used everywhere
    private ?int $subunitId = null;

    public function __construct()
    {
        $this->setSortField('jt.jobTitleName');
    }

    /**
     * @return bool|null
     */
    public function getActiveOnly(): ?bool
    {
        return $this->activeOnly;
    }

    /**
     * @param bool|null $activeOnly
     */
    public function setActiveOnly(?bool $activeOnly): void
    {
        $this->activeOnly = $activeOnly;
    }

    public function getSubunitId(): ?int
    {
        return $this->subunitId;
    }

    public function setSubunitId(?int $subunitId): void
    {
        $this->subunitId = $subunitId;
    }
}
