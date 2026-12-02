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

namespace OrangeHRM\Leave\Api\Model;

use OrangeHRM\Core\Api\V2\Serializer\ModelTrait;
use OrangeHRM\Core\Api\V2\Serializer\Normalizable;
use OrangeHRM\Entity\OptionalHoliday;

/**
 * @OA\Schema(
 *     schema="Leave-OptionalHolidayModel",
 *     type="object",
 *     @OA\Property(property="id", type="integer"),
 *     @OA\Property(property="name", type="string"),
 *     @OA\Property(property="date", type="string", format="date"),
 *     @OA\Property(
 *         property="location",
 *         type="object",
 *         nullable=true,
 *         description="null = organization-wide",
 *         @OA\Property(property="id", type="integer"),
 *         @OA\Property(property="name", type="string")
 *     )
 * )
 */
class OptionalHolidayModel implements Normalizable
{
    use ModelTrait {
        toArray as private baseToArray;
    }

    public function __construct(OptionalHoliday $optionalHoliday)
    {
        $this->setEntity($optionalHoliday);
        $this->setFilters(['id', 'name', ['getDecorator', 'getDate']]);
        $this->setAttributeNames(['id', 'name', 'date']);
    }

    /**
     * @inheritDoc
     */
    public function toArray(): array
    {
        $array = $this->baseToArray();
        $array['location'] = $this->getEntity()->getDecorator()->getLocationArray();
        return $array;
    }
}
