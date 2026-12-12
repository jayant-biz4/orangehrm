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

namespace OrangeHRM\Wfo\Api\Model;

use OpenApi\Annotations as OA;
use OrangeHRM\Core\Api\V2\Serializer\Normalizable;
use OrangeHRM\Entity\WfoPolicyVersion;

/**
 * Fork patch (WFO)
 * @OA\Schema(
 *     schema="Wfo-PolicyVersionModel",
 *     type="object",
 *     @OA\Property(property="id", type="integer"),
 *     @OA\Property(property="effectiveFrom", type="string", format="date"),
 *     @OA\Property(property="period", type="string", enum={"W", "M", "Q"}),
 *     @OA\Property(property="scheduleType", type="string", enum={"FIXED", "FLEX", "BLOCK"}),
 *     @OA\Property(property="requiredDays", type="integer")
 * )
 */
class WfoPolicyVersionModel implements Normalizable
{
    private WfoPolicyVersion $version;

    public function __construct(WfoPolicyVersion $version)
    {
        $this->version = $version;
    }

    public function toArray(): array
    {
        return [
            'id' => $this->version->getId(),
            'effectiveFrom' => $this->version->getEffectiveFrom()->format('Y-m-d'),
            'period' => $this->version->getPeriod(),
            'scheduleType' => $this->version->getScheduleType(),
            'requiredDays' => $this->version->getRequiredDays(),
        ];
    }
}
