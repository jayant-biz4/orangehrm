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

namespace OrangeHRM\Wfo\Api;

use OrangeHRM\Core\Api\V2\CollectionEndpoint;
use OrangeHRM\Core\Api\V2\Endpoint;
use OrangeHRM\Core\Api\V2\EndpointResourceResult;
use OrangeHRM\Core\Api\V2\Exception\NotImplementedException;
use OrangeHRM\Core\Api\V2\Model\ArrayModel;
use OrangeHRM\Core\Api\V2\RequestParams;
use OrangeHRM\Core\Api\V2\Validator\ParamRule;
use OrangeHRM\Core\Api\V2\Validator\ParamRuleCollection;
use OrangeHRM\Core\Api\V2\Validator\Rule;
use OrangeHRM\Core\Api\V2\Validator\Rules;
use OrangeHRM\Entity\WfoAssignment;
use OrangeHRM\Wfo\Api\Model\WfoAssignmentModel;
use OrangeHRM\Wfo\Traits\Service\AssignmentRuleServiceTrait;

/**
 * Fork patch (WFO)
 * Preview (GET /api/v2/wfo/assignment-rule-preview) and apply (POST /api/v2/wfo/assignment-rule-runs) the
 * assignment rules to current employees. WfoHr only (data group apiv2_wfo_assignment_rules_apply).
 */
class WfoAssignmentRuleApplyAPI extends Endpoint implements CollectionEndpoint
{
    use AssignmentRuleServiceTrait;

    public const PARAMETER_EFFECTIVE_FROM = 'effectiveFrom';

    /**
     * @OA\Get(
     *     path="/api/v2/wfo/assignment-rule-preview",
     *     tags={"WFO/Assignments"},
     *     summary="What applying the assignment rules from a date would change",
     *     description="Compares each current employee's assignment in force on effectiveFrom with what the rules (then the default policy) give. Lists only the employees who would change, by name. Employees the rules give nothing are left as they are. Your own record, employees with an assignment after effectiveFrom, rules with an inactive policy and employees whose new assignment can't start on its date (effectiveFrom, moved to the policy's first version when that is later; as for one assignment: the first day of a period; a first assignment also on the joined or go-live date; Exempt must not split the current policy's period) are skipped, with the reason. A policy is {id, name}; Exempt has a null id and name. currentPolicy is null without an assignment; rule is {id, sortOrder}, null for the default policy. 422 only for a missing or malformed effectiveFrom.",
     *     operationId="preview-wfo-assignment-rules",
     *     @OA\Parameter(name="effectiveFrom", in="query", required=true, @OA\Schema(type="string", format="date")),
     *     @OA\Response(
     *         response="200",
     *         description="Success",
     *         @OA\JsonContent(
     *             @OA\Property(
     *                 property="data",
     *                 type="object",
     *                 @OA\Property(property="effectiveFrom", type="string", format="date"),
     *                 @OA\Property(
     *                     property="counts",
     *                     type="object",
     *                     @OA\Property(property="total", type="integer"),
     *                     @OA\Property(property="changing", type="integer"),
     *                     @OA\Property(property="unchanged", type="integer"),
     *                     @OA\Property(property="skipped", type="integer")
     *                 ),
     *                 @OA\Property(
     *                     property="employees",
     *                     type="array",
     *                     @OA\Items(
     *                         @OA\Property(property="empNumber", type="integer"),
     *                         @OA\Property(property="employeeId", type="string", nullable=true),
     *                         @OA\Property(property="name", type="string"),
     *                         @OA\Property(property="subunit", type="string", nullable=true),
     *                         @OA\Property(property="jobTitle", type="string", nullable=true),
     *                         @OA\Property(property="currentPolicy", type="object", nullable=true),
     *                         @OA\Property(property="newPolicy", type="object"),
     *                         @OA\Property(property="rule", type="object", nullable=true),
     *                         @OA\Property(property="effectiveFrom", type="string", format="date", description="When this employee's new assignment starts: effectiveFrom, or the policy's first version if later")
     *                     )
     *                 ),
     *                 @OA\Property(
     *                     property="unchanged",
     *                     type="array",
     *                     @OA\Items(
     *                         @OA\Property(property="empNumber", type="integer"),
     *                         @OA\Property(property="employeeId", type="string", nullable=true),
     *                         @OA\Property(property="name", type="string"),
     *                         @OA\Property(property="subunit", type="string", nullable=true),
     *                         @OA\Property(property="jobTitle", type="string", nullable=true),
     *                         @OA\Property(property="currentPolicy", type="object", nullable=true),
     *                         @OA\Property(property="newPolicy", type="object", nullable=true),
     *                         @OA\Property(property="rule", type="object", nullable=true),
     *                         @OA\Property(property="effectiveFrom", type="string", format="date")
     *                     )
     *                 ),
     *                 @OA\Property(
     *                     property="skipped",
     *                     type="array",
     *                     @OA\Items(
     *                         @OA\Property(property="empNumber", type="integer"),
     *                         @OA\Property(property="name", type="string"),
     *                         @OA\Property(property="reason", type="string")
     *                     )
     *                 )
     *             ),
     *             @OA\Property(property="meta", type="object")
     *         )
     *     ),
     *     @OA\Response(response="422", description="effectiveFrom is missing or not a date")
     * )
     *
     * @inheritDoc
     */
    public function getAll(): EndpointResourceResult
    {
        $effectiveFrom = $this->getRequestParams()
            ->getDateTime(RequestParams::PARAM_TYPE_QUERY, self::PARAMETER_EFFECTIVE_FROM);
        $preview = $this->getAssignmentRuleService()->preview($effectiveFrom);
        unset($preview['replaceIds']);
        return new EndpointResourceResult(
            ArrayModel::class,
            array_merge(['effectiveFrom' => $effectiveFrom->format('Y-m-d')], $preview)
        );
    }

    public function getValidationRuleForGetAll(): ParamRuleCollection
    {
        return new ParamRuleCollection($this->getEffectiveFromRule());
    }

    /**
     * @OA\Post(
     *     path="/api/v2/wfo/assignment-rule-runs",
     *     tags={"WFO/Assignments"},
     *     summary="Apply the assignment rules from a date",
     *     description="Assigns the employees the preview lists, as one bulk run (GET /api/v2/wfo/bulk-assignments; its filters are {assignmentRules: true}), and skips those it skips. Returns {bulkAssignmentId, assigned, skipped: [{empNumber, name, reason}]}.",
     *     operationId="apply-wfo-assignment-rules",
     *     @OA\RequestBody(
     *         @OA\JsonContent(
     *             type="object",
     *             required={"effectiveFrom"},
     *             @OA\Property(property="effectiveFrom", type="string", format="date")
     *         )
     *     ),
     *     @OA\Response(
     *         response="200",
     *         description="Success",
     *         @OA\JsonContent(
     *             @OA\Property(
     *                 property="data",
     *                 type="object",
     *                 @OA\Property(property="bulkAssignmentId", type="integer"),
     *                 @OA\Property(
     *                     property="assigned",
     *                     type="array",
     *                     @OA\Items(ref="#/components/schemas/Wfo-AssignmentModel")
     *                 ),
     *                 @OA\Property(
     *                     property="skipped",
     *                     type="array",
     *                     @OA\Items(
     *                         @OA\Property(property="empNumber", type="integer"),
     *                         @OA\Property(property="name", type="string"),
     *                         @OA\Property(property="reason", type="string")
     *                     )
     *                 )
     *             ),
     *             @OA\Property(property="meta", type="object")
     *         )
     *     ),
     *     @OA\Response(response="422", description="effectiveFrom is missing or not a date")
     * )
     *
     * @inheritDoc
     */
    public function create(): EndpointResourceResult
    {
        $effectiveFrom = $this->getRequestParams()
            ->getDateTime(RequestParams::PARAM_TYPE_BODY, self::PARAMETER_EFFECTIVE_FROM);
        $result = $this->getAssignmentRuleService()->apply($effectiveFrom);
        return new EndpointResourceResult(ArrayModel::class, [
            'bulkAssignmentId' => $result['bulkAssignment']->getId(),
            'assigned' => array_map(
                fn (WfoAssignment $assignment) => (new WfoAssignmentModel($assignment))->toArray(),
                $result['assigned']
            ),
            'skipped' => $result['skipped'],
        ]);
    }

    public function getValidationRuleForCreate(): ParamRuleCollection
    {
        return new ParamRuleCollection($this->getEffectiveFromRule());
    }

    private function getEffectiveFromRule(): ParamRule
    {
        return $this->getValidationDecorator()->requiredParamRule(
            new ParamRule(self::PARAMETER_EFFECTIVE_FROM, new Rule(Rules::API_DATE))
        );
    }

    public function delete(): EndpointResourceResult
    {
        throw new NotImplementedException();
    }

    public function getValidationRuleForDelete(): ParamRuleCollection
    {
        throw new NotImplementedException();
    }
}
