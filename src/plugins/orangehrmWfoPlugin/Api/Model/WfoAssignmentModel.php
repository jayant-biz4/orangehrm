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
use OrangeHRM\Entity\WfoAssignment;

/**
 * Fork patch (WFO)
 * @OA\Schema(
 *     schema="Wfo-AssignmentModel",
 *     type="object",
 *     @OA\Property(property="id", type="integer"),
 *     @OA\Property(property="empNumber", type="integer"),
 *     @OA\Property(
 *         property="policy",
 *         type="object",
 *         nullable=true,
 *         description="null means Exempt",
 *         @OA\Property(property="id", type="integer"),
 *         @OA\Property(property="name", type="string")
 *     ),
 *     @OA\Property(property="effectiveFrom", type="string", format="date")
 * )
 */
class WfoAssignmentModel implements Normalizable
{
    private WfoAssignment $assignment;

    public function __construct(WfoAssignment $assignment)
    {
        $this->assignment = $assignment;
    }

    public function toArray(): array
    {
        $policy = $this->assignment->getPolicy();
        return [
            'id' => $this->assignment->getId(),
            'empNumber' => $this->assignment->getEmployee()->getEmpNumber(),
            'policy' => $policy === null ? null : ['id' => $policy->getId(), 'name' => $policy->getName()],
            'effectiveFrom' => $this->assignment->getEffectiveFrom()->format('Y-m-d'),
        ];
    }
}
