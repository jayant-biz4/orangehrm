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

use InvalidArgumentException;
use OrangeHRM\Core\Api\CommonParams;
use OrangeHRM\Core\Api\V2\CollectionEndpoint;
use OrangeHRM\Core\Api\V2\Endpoint;
use OrangeHRM\Core\Api\V2\EndpointCollectionResult;
use OrangeHRM\Core\Api\V2\EndpointResourceResult;
use OrangeHRM\Core\Api\V2\Exception\InvalidParamException;
use OrangeHRM\Core\Api\V2\Exception\NotImplementedException;
use OrangeHRM\Core\Api\V2\ParameterBag;
use OrangeHRM\Core\Api\V2\RequestParams;
use OrangeHRM\Core\Api\V2\Validator\ParamRule;
use OrangeHRM\Core\Api\V2\Validator\ParamRuleCollection;
use OrangeHRM\Core\Api\V2\Validator\Rule;
use OrangeHRM\Core\Api\V2\Validator\Rules;
use OrangeHRM\Wfo\Api\Model\WfoAssignmentListModel;
use OrangeHRM\Wfo\Api\Model\WfoAssignmentModel;
use OrangeHRM\Wfo\Dto\WfoAssignmentSearchFilterParams;
use OrangeHRM\Wfo\Traits\Service\AssignmentServiceTrait;

/**
 * Fork patch (WFO)
 * WfoHr only (data group apiv2_wfo_assignments). AssignmentService refuses changes to the caller's own record.
 * Assigning many employees at once is done by the assignment rules (WfoAssignmentRuleApplyAPI).
 */
class WfoAssignmentAPI extends Endpoint implements CollectionEndpoint
{
    use AssignmentServiceTrait;

    public const PARAMETER_EMP_NUMBER = 'empNumber';
    public const PARAMETER_POLICY_ID = 'policyId';
    public const PARAMETER_EFFECTIVE_FROM = 'effectiveFrom';

    /**
     * @OA\Get(
     *     path="/api/v2/wfo/assignments",
     *     tags={"WFO/Assignments"},
     *     summary="List an employee's WFO policy assignments, newest first; without empNumber, every current employee's (paged, by name)",
     *     operationId="list-wfo-assignments",
     *     @OA\Parameter(name="empNumber", in="query", required=false, @OA\Schema(type="integer")),
     *     @OA\Parameter(ref="#/components/parameters/limit"),
     *     @OA\Parameter(ref="#/components/parameters/offset"),
     *     @OA\Response(
     *         response="200",
     *         description="Success",
     *         @OA\JsonContent(
     *             @OA\Property(
     *                 property="data",
     *                 type="array",
     *                 @OA\Items(oneOf={
     *                     @OA\Schema(ref="#/components/schemas/Wfo-AssignmentModel"),
     *                     @OA\Schema(ref="#/components/schemas/Wfo-AssignmentListModel")
     *                 })
     *             ),
     *             @OA\Property(property="meta", type="object", @OA\Property(property="total", type="integer"))
     *         )
     *     )
     * )
     *
     * @inheritDoc
     */
    public function getAll(): EndpointCollectionResult
    {
        $empNumber = $this->getRequestParams()->getIntOrNull(RequestParams::PARAM_TYPE_QUERY, self::PARAMETER_EMP_NUMBER);
        if ($empNumber === null) {
            $filterParams = new WfoAssignmentSearchFilterParams();
            $this->setSortingAndPaginationParams($filterParams);
            return new EndpointCollectionResult(
                WfoAssignmentListModel::class,
                $this->getAssignmentService()->getAssignmentList($filterParams),
                new ParameterBag([
                    CommonParams::PARAMETER_TOTAL => $this->getAssignmentService()->getAssignmentListCount($filterParams),
                ])
            );
        }
        $assignments = $this->getAssignmentService()->getAssignments($empNumber);
        return new EndpointCollectionResult(
            WfoAssignmentModel::class,
            $assignments,
            new ParameterBag([CommonParams::PARAMETER_TOTAL => count($assignments)])
        );
    }

    public function getValidationRuleForGetAll(): ParamRuleCollection
    {
        return new ParamRuleCollection(
            $this->getValidationDecorator()->notRequiredParamRule(
                new ParamRule(self::PARAMETER_EMP_NUMBER, new Rule(Rules::POSITIVE))
            ),
            ...$this->getSortingAndPaginationParamsRules([], true)
        );
    }

    /**
     * @OA\Post(
     *     path="/api/v2/wfo/assignments",
     *     tags={"WFO/Assignments"},
     *     summary="Assign a WFO policy to one employee",
     *     description="policyId null means Exempt. effectiveFrom must start a period of the policy (an employee's first assignment may also start on the joined or go-live date). Your own record: 403. To assign many employees, apply the assignment rules (POST /api/v2/wfo/assignment-rule-runs).",
     *     operationId="create-wfo-assignment",
     *     @OA\RequestBody(
     *         @OA\JsonContent(
     *             type="object",
     *             required={"empNumber", "policyId", "effectiveFrom"},
     *             @OA\Property(property="empNumber", type="integer"),
     *             @OA\Property(property="policyId", type="integer", nullable=true),
     *             @OA\Property(property="effectiveFrom", type="string", format="date")
     *         )
     *     ),
     *     @OA\Response(
     *         response="200",
     *         description="Success",
     *         @OA\JsonContent(
     *             @OA\Property(property="data", ref="#/components/schemas/Wfo-AssignmentModel"),
     *             @OA\Property(property="meta", type="object")
     *         )
     *     ),
     *     @OA\Response(response="403", ref="#/components/responses/ForbiddenResponse")
     * )
     *
     * @inheritDoc
     */
    public function create(): EndpointResourceResult
    {
        $body = RequestParams::PARAM_TYPE_BODY;
        $params = $this->getRequestParams();
        // 0 when not sent: an explicit null is needed for Exempt
        $policyId = $params->getIntOrNull($body, self::PARAMETER_POLICY_ID, 0);
        if ($policyId === 0) {
            throw $this->invalidParam(self::PARAMETER_POLICY_ID, 'Send a policy id, or null for Exempt');
        }
        $assignment = $this->getAssignmentService()->assign(
            $params->getInt($body, self::PARAMETER_EMP_NUMBER),
            $policyId,
            $params->getDateTime($body, self::PARAMETER_EFFECTIVE_FROM)
        );
        return new EndpointResourceResult(WfoAssignmentModel::class, $assignment);
    }

    public function getValidationRuleForCreate(): ParamRuleCollection
    {
        $decorator = $this->getValidationDecorator();
        return new ParamRuleCollection(
            $decorator->requiredParamRule(new ParamRule(self::PARAMETER_EMP_NUMBER, new Rule(Rules::POSITIVE))),
            // null means Exempt; an empty string is validated (and refused), not read as null
            $decorator->notRequiredParamRule(
                new ParamRule(self::PARAMETER_POLICY_ID, new Rule(Rules::POSITIVE)),
                true
            ),
            $decorator->requiredParamRule(new ParamRule(self::PARAMETER_EFFECTIVE_FROM, new Rule(Rules::API_DATE))),
        );
    }

    private function invalidParam(string $key, string $message): InvalidParamException
    {
        return new InvalidParamException([$key => new InvalidArgumentException($message)]);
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
