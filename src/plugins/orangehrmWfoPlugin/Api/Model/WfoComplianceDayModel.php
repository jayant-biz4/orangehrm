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
 *     schema="Wfo-ComplianceDayModel",
 *     type="object",
 *     @OA\Property(property="empNumber", type="integer"),
 *     @OA\Property(property="employeeId", type="string", nullable=true),
 *     @OA\Property(property="name", type="string"),
 *     @OA\Property(property="date", type="string", format="date"),
 *     @OA\Property(property="location", type="string", nullable=true, description="Snapshot of the day"),
 *     @OA\Property(property="subunit", type="string", nullable=true, description="Snapshot of the day"),
 *     @OA\Property(property="jobTitle", type="string", nullable=true, description="Snapshot of the day"),
 *     @OA\Property(property="policy", type="string", nullable=true),
 *     @OA\Property(property="expected", type="string", enum={"SCHEDULED", "BLOCK", "NONE"}),
 *     @OA\Property(
 *         property="status",
 *         type="string",
 *         enum={"ATTENDED", "ATTENDED_MANUAL", "EXCUSED", "EXCUSED_PENDING", "MISSED_OPEN", "MADE_UP",
 *         "VIOLATION", "NOT_EVALUATED", "EXTRA", "NOT_YET"}
 *     ),
 *     @OA\Property(property="statusReason", type="string", nullable=true),
 *     @OA\Property(property="webPunchOnly", type="boolean"),
 *     @OA\Property(property="deviceIn", type="string", nullable=true, example="09:05"),
 *     @OA\Property(property="deviceOut", type="string", nullable=true, example="18:10"),
 *     @OA\Property(property="windowEnd", type="string", format="date", nullable=true),
 *     @OA\Property(property="makeupDay", type="string", format="date", nullable=true),
 *     @OA\Property(property="makeupFor", type="string", format="date", nullable=true),
 *     @OA\Property(property="makeupNamed", type="boolean"),
 *     @OA\Property(property="flagNoApproval", type="boolean"),
 *     @OA\Property(property="final", type="boolean"),
 *     @OA\Property(
 *         property="correction",
 *         type="object",
 *         nullable=true,
 *         @OA\Property(property="id", type="integer"),
 *         @OA\Property(property="present", type="boolean"),
 *         @OA\Property(property="reason", type="string")
 *     ),
 *     @OA\Property(
 *         property="exception",
 *         type="object",
 *         nullable=true,
 *         description="The day's active exception, else its latest",
 *         @OA\Property(property="id", type="integer"),
 *         @OA\Property(property="status", type="string"),
 *         @OA\Property(property="category", type="string"),
 *         @OA\Property(property="makeupDate", type="string", format="date", nullable=true)
 *     )
 * )
 */
class WfoComplianceDayModel implements Normalizable
{
    /**
     * @var array see WfoComplianceDao::getDayRows
     */
    private array $row;

    public function __construct(array $row)
    {
        $this->row = $row;
    }

    public function toArray(): array
    {
        return $this->row;
    }
}
