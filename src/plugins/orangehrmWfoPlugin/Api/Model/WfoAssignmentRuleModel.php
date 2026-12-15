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
use OrangeHRM\Entity\WfoAssignmentRule;

/**
 * Fork patch (WFO)
 * @OA\Schema(
 *     schema="Wfo-AssignmentRuleModel",
 *     type="object",
 *     @OA\Property(property="id", type="integer"),
 *     @OA\Property(property="sortOrder", type="integer"),
 *     @OA\Property(
 *         property="policy",
 *         type="object",
 *         nullable=true,
 *         description="null = Exempt",
 *         @OA\Property(property="id", type="integer"),
 *         @OA\Property(property="name", type="string"),
 *         @OA\Property(property="isActive", type="boolean")
 *     ),
 *     @OA\Property(property="subunitIds", type="array", @OA\Items(type="integer")),
 *     @OA\Property(property="includeChildren", type="boolean"),
 *     @OA\Property(property="jobTitleMode", type="string", enum={"ANY", "ONLY", "EXCEPT"}),
 *     @OA\Property(property="jobTitleIds", type="array", @OA\Items(type="integer")),
 *     @OA\Property(property="locationIds", type="array", @OA\Items(type="integer")),
 *     @OA\Property(property="empStatusIds", type="array", @OA\Items(type="integer")),
 *     @OA\Property(property="matches", type="integer", description="Current employees this rule decides")
 * )
 */
class WfoAssignmentRuleModel implements Normalizable
{
    private WfoAssignmentRule $rule;
    private int $matches;

    /**
     * @param array{0: WfoAssignmentRule, 1: int} $ruleAndMatches
     */
    public function __construct(array $ruleAndMatches)
    {
        [$this->rule, $this->matches] = $ruleAndMatches;
    }

    public function toArray(): array
    {
        $policy = $this->rule->getPolicy();
        return [
            'id' => $this->rule->getId(),
            'sortOrder' => $this->rule->getSortOrder(),
            'policy' => $policy === null
                ? null
                : ['id' => $policy->getId(), 'name' => $policy->getName(), 'isActive' => $policy->isActive()],
            'subunitIds' => $this->rule->getSubunitIds(),
            'includeChildren' => $this->rule->isIncludeChildren(),
            'jobTitleMode' => $this->rule->getJobTitleMode(),
            'jobTitleIds' => $this->rule->getJobTitleIds(),
            'locationIds' => $this->rule->getLocationIds(),
            'empStatusIds' => $this->rule->getEmpStatusIds(),
            'matches' => $this->matches,
        ];
    }
}
