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

use OrangeHRM\Core\Api\V2\Serializer\Normalizable;
use OrangeHRM\Entity\WfoBulkAssignment;

/**
 * Fork patch (WFO)
 * @OA\Schema(
 *     schema="Wfo-BulkAssignmentModel",
 *     type="object",
 *     @OA\Property(property="id", type="integer"),
 *     @OA\Property(
 *         property="policy",
 *         type="object",
 *         nullable=true,
 *         description="null means Exempt, or a run of the assignment rules (see filters)",
 *         @OA\Property(property="id", type="integer"),
 *         @OA\Property(property="name", type="string")
 *     ),
 *     @OA\Property(property="effectiveFrom", type="string", format="date"),
 *     @OA\Property(
 *         property="filters",
 *         type="object",
 *         description="For a run of the former bulk assign form: filter key (subunitIds, jobTitleIds, empStatusIds, locationIds) => [{id, name}] with the names they had when the run was made; no key means not filtered. {assignmentRules: true} for a run of the assignment rules (POST /api/v2/wfo/assignment-rule-runs): each employee got the policy of their own rule, so policy is null"
 *     ),
 *     @OA\Property(property="assignedCount", type="integer"),
 *     @OA\Property(property="skippedCount", type="integer"),
 *     @OA\Property(
 *         property="createdBy",
 *         type="object",
 *         nullable=true,
 *         @OA\Property(property="userName", type="string"),
 *         @OA\Property(property="employeeName", type="string", nullable=true)
 *     ),
 *     @OA\Property(property="createdAt", type="string", description="UTC, ISO 8601")
 * )
 */
class WfoBulkAssignmentModel implements Normalizable
{
    private WfoBulkAssignment $bulkAssignment;

    public function __construct(WfoBulkAssignment $bulkAssignment)
    {
        $this->bulkAssignment = $bulkAssignment;
    }

    public function toArray(): array
    {
        $run = $this->bulkAssignment;
        $policy = $run->getPolicy();
        $user = $run->getCreatedBy();
        $employee = $user === null ? null : $user->getEmployee();
        return [
            'id' => $run->getId(),
            'policy' => $policy === null ? null : ['id' => $policy->getId(), 'name' => $policy->getName()],
            'effectiveFrom' => $run->getEffectiveFrom()->format('Y-m-d'),
            'filters' => (object)$run->getFilters(),
            'assignedCount' => $run->getAssignedCount(),
            'skippedCount' => $run->getSkippedCount(),
            'createdBy' => $user === null ? null : [
                'userName' => $user->getUserName(),
                'employeeName' => $employee === null ? null : $employee->getDecorator()->getFirstAndLastNames(),
            ],
            'createdAt' => $run->getCreatedAt()->format('Y-m-d\\TH:i:s\\Z'),
        ];
    }
}
