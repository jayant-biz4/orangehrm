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
 *     schema="Wfo-ComplianceReportRowModel",
 *     type="object",
 *     @OA\Property(property="empNumber", type="integer"),
 *     @OA\Property(property="employeeId", type="string", nullable=true),
 *     @OA\Property(property="name", type="string"),
 *     @OA\Property(property="terminationId", type="integer", nullable=true, description="Set for a past employee"),
 *     @OA\Property(property="policy", type="string", description="The range's policies, comma separated"),
 *     @OA\Property(property="required", type="integer", description="Expected days minus excused days"),
 *     @OA\Property(property="attended", type="integer", description="ATTENDED and ATTENDED_MANUAL"),
 *     @OA\Property(property="excused", type="integer", description="EXCUSED and EXCUSED_PENDING"),
 *     @OA\Property(property="madeUp", type="integer"),
 *     @OA\Property(property="open", type="integer", description="Misses whose make-up window is still open"),
 *     @OA\Property(property="violations", type="integer"),
 *     @OA\Property(property="missedWithoutApproval", type="integer"),
 *     @OA\Property(
 *         property="compliance",
 *         type="number",
 *         nullable=true,
 *         description="min(100, (attended + made up) / required) in percent, one decimal; null when required is 0"
 *     )
 * )
 */
class WfoComplianceReportRowModel implements Normalizable
{
    /**
     * @var array see ComplianceReportService::getReportRows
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
