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

namespace OrangeHRM\Attendance\Source;

/**
 * Fork patch (attendance sources): a source as other plugins see it. Its label is the lang string
 * `attendance.source_<key>`.
 */
class AttendanceSourceView
{
    private string $key;
    private bool $officePresence;
    private bool $active;
    private string $dayStart;

    public function __construct(string $key, bool $officePresence, bool $active, string $dayStart)
    {
        $this->key = $key;
        $this->officePresence = $officePresence;
        $this->active = $active;
        $this->dayStart = $dayStart;
    }

    public function getKey(): string
    {
        return $this->key;
    }

    public function isOfficePresence(): bool
    {
        return $this->officePresence;
    }

    public function isActive(): bool
    {
        return $this->active;
    }

    /**
     * @return string H:i
     */
    public function getDayStart(): string
    {
        return $this->dayStart;
    }
}
