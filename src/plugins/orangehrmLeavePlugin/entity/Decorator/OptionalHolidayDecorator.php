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

namespace OrangeHRM\Entity\Decorator;

use OrangeHRM\Core\Traits\ORM\EntityManagerHelperTrait;
use OrangeHRM\Core\Traits\Service\DateTimeHelperTrait;
use OrangeHRM\Entity\Location;
use OrangeHRM\Entity\OptionalHoliday;

class OptionalHolidayDecorator
{
    use DateTimeHelperTrait;
    use EntityManagerHelperTrait;

    protected OptionalHoliday $optionalHoliday;

    /**
     * @param OptionalHoliday $optionalHoliday
     */
    public function __construct(OptionalHoliday $optionalHoliday)
    {
        $this->optionalHoliday = $optionalHoliday;
    }

    /**
     * @return string
     */
    public function getDate(): string
    {
        return $this->getDateTimeHelper()->formatDate($this->optionalHoliday->getDate());
    }

    /**
     * @return bool
     */
    public function isOrgWide(): bool
    {
        return $this->optionalHoliday->getLocation() === null;
    }

    /**
     * @return array|null {id, name}, null = org-wide
     */
    public function getLocationArray(): ?array
    {
        $location = $this->optionalHoliday->getLocation();
        return $location === null ? null : ['id' => $location->getId(), 'name' => $location->getName()];
    }

    /**
     * @param int|null $id null = org-wide
     */
    public function setLocationById(?int $id): void
    {
        $location = $id === null ? null : $this->getReference(Location::class, $id);
        $this->optionalHoliday->setLocation($location);
    }
}
