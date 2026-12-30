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

use OrangeHRM\Core\Api\V2\Serializer\Normalizable;

/**
 * A holiday group: the lowest-id row's fields (no single location), its ids and its locations.
 * @OA\Schema(
 *     schema="Leave-HolidayGroupModel",
 *     type="object",
 *     @OA\Property(property="id", type="integer", description="Lowest id of the group"),
 *     @OA\Property(property="name", type="string"),
 *     @OA\Property(property="date", type="string", format="date"),
 *     @OA\Property(property="recurring", type="boolean"),
 *     @OA\Property(property="length", type="string", enum={ 0, 4}),
 *     @OA\Property(property="lengthName", type="string", enum={ "Full Day", "Half Day"}),
 *     @OA\Property(property="ids", type="array", @OA\Items(type="integer")),
 *     @OA\Property(
 *         property="locations",
 *         type="array",
 *         description="Sorted by name; empty = organization-wide",
 *         @OA\Items(
 *             type="object",
 *             @OA\Property(property="id", type="integer"),
 *             @OA\Property(property="name", type="string")
 *         )
 *     )
 * )
 */
class HolidayGroupModel implements Normalizable
{
    /**
     * @param array{rows: array, ids: int[], locations: array} $group a HolidayGroup::group() entry
     */
    public function __construct(private array $group)
    {
    }

    /**
     * @inheritDoc
     */
    public function toArray(): array
    {
        $array = (new HolidayModel($this->group['rows'][0]))->toArray();
        unset($array['location']);
        $array['ids'] = $this->group['ids'];
        $array['locations'] = $this->group['locations'];
        return $array;
    }
}
