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

use DateTime;

/**
 * Fork patch (attendance sources): when a source's module was switched on or off
 */
class SourceStatusChange
{
    private bool $enabled;
    private DateTime $changedAt;

    public function __construct(bool $enabled, DateTime $changedAt)
    {
        $this->enabled = $enabled;
        $this->changedAt = clone $changedAt;
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    /**
     * @return DateTime UTC
     */
    public function getChangedAt(): DateTime
    {
        return clone $this->changedAt;
    }
}
