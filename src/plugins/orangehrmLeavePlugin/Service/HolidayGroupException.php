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

namespace OrangeHRM\Leave\Service;

use Exception;

/**
 * A holiday group failed the whole-set check (clash or every location covered).
 */
class HolidayGroupException extends Exception
{
    private string $reason;

    private ?array $location;

    /**
     * @param string $reason HolidayService::VALIDATION_CLASH or HolidayService::VALIDATION_ALL_LOCATIONS
     * @param array{id: int, name: string}|null $location the clashing location, when one is named
     */
    public function __construct(string $reason, ?array $location = null)
    {
        parent::__construct('Holiday group check failed: ' . $reason);
        $this->reason = $reason;
        $this->location = $location;
    }

    /**
     * @return string
     */
    public function getReason(): string
    {
        return $this->reason;
    }

    /**
     * @return array{id: int, name: string}|null
     */
    public function getLocation(): ?array
    {
        return $this->location;
    }
}
