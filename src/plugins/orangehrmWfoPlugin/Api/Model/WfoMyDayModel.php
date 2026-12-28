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

/**
 * Fork patch (WFO)
 * @OA\Schema(
 *     schema="Wfo-MyDayModel",
 *     type="object",
 *     @OA\Property(property="date", type="string", format="date"),
 *     @OA\Property(
 *         property="status",
 *         type="string",
 *         enum={"ATTENDED", "ATTENDED_MANUAL", "EXCUSED", "EXCUSED_PENDING", "MISSED_OPEN", "MADE_UP",
 *         "VIOLATION", "NOT_EVALUATED", "EXTRA", "NOT_YET"}
 *     ),
 *     @OA\Property(property="statusReason", type="string", nullable=true),
 *     @OA\Property(property="deviceIn", type="string", nullable=true, example="09:05"),
 *     @OA\Property(property="deviceOut", type="string", nullable=true, example="18:10"),
 *     @OA\Property(property="windowEnd", type="string", format="date", nullable=true, description="Last day to make up a miss"),
 *     @OA\Property(property="makeupDay", type="string", format="date", nullable=true, description="The day that made up this miss"),
 *     @OA\Property(property="makeupFor", type="string", format="date", nullable=true, description="The miss this day made up"),
 *     @OA\Property(property="final", type="boolean")
 * )
 */
class WfoMyDayModel implements Normalizable
{
    /**
     * @var array see WfoReportDao::getEmployeeDayRows
     */
    private array $row;

    public function __construct(array $row)
    {
        $this->row = $row;
    }

    public function toArray(): array
    {
        return [
            'date' => $this->row['date'],
            'status' => $this->row['status'],
            'statusReason' => $this->row['statusReason'],
            'deviceIn' => $this->row['deviceIn'],
            'deviceOut' => $this->row['deviceOut'],
            'windowEnd' => $this->row['windowEnd'],
            'makeupDay' => $this->row['makeupDay'],
            'makeupFor' => $this->row['makeupFor'],
            'final' => $this->row['final'],
        ];
    }
}
