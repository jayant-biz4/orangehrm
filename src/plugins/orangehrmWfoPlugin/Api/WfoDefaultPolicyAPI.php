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

use OrangeHRM\Core\Api\CommonParams;
use OrangeHRM\Core\Api\V2\Endpoint;
use OrangeHRM\Core\Api\V2\EndpointResourceResult;
use OrangeHRM\Core\Api\V2\EndpointResult;
use OrangeHRM\Core\Api\V2\Model\ArrayModel;
use OrangeHRM\Core\Api\V2\RequestParams;
use OrangeHRM\Core\Api\V2\ResourceEndpoint;
use OrangeHRM\Core\Api\V2\Validator\ParamRule;
use OrangeHRM\Core\Api\V2\Validator\ParamRuleCollection;
use OrangeHRM\Core\Api\V2\Validator\Rule;
use OrangeHRM\Core\Api\V2\Validator\Rules;
use OrangeHRM\Wfo\Traits\Service\AssignmentRuleServiceTrait;
use OrangeHRM\Wfo\Traits\Service\PolicyServiceTrait;

/**
 * Fork patch (WFO)
 * The policy new employees get. Admin and WfoHr read and set it (data group apiv2_wfo_default_policy).
 */
class WfoDefaultPolicyAPI extends Endpoint implements ResourceEndpoint
{
    use AssignmentRuleServiceTrait;
    use PolicyServiceTrait;

    public const PARAMETER_POLICY_ID = 'policyId';
    public const PARAMETER_EXEMPT = 'exempt';

    /**
     * @OA\Get(
     *     path="/api/v2/wfo/default-policy",
     *     tags={"WFO/Policies"},
     *     summary="The policy new employees get",
     *     operationId="get-wfo-default-policy",
     *     @OA\Response(
     *         response="200",
     *         description="Success",
     *         @OA\JsonContent(
     *             @OA\Property(
     *                 property="data",
     *                 type="object",
     *                 @OA\Property(property="set", type="boolean", description="false: new employees get no policy"),
     *                 @OA\Property(property="exempt", type="boolean"),
     *                 @OA\Property(
     *                     property="policy",
     *                     type="object",
     *                     nullable=true,
     *                     @OA\Property(property="id", type="integer"),
     *                     @OA\Property(property="name", type="string")
     *                 ),
     *                 @OA\Property(
     *                     property="matches",
     *                     type="integer",
     *                     nullable=true,
     *                     description="Current employees no rule matches; null while nothing is set"
     *                 )
     *             )
     *         )
     *     )
     * )
     *
     * @inheritDoc
     */
    public function getOne(): EndpointResourceResult
    {
        return new EndpointResourceResult(ArrayModel::class, $this->getDefaultPolicyArray());
    }

    public function getValidationRuleForGetOne(): ParamRuleCollection
    {
        // `id` comes from the route's defaults
        return new ParamRuleCollection(new ParamRule(CommonParams::PARAMETER_ID));
    }

    /**
     * @OA\Put(
     *     path="/api/v2/wfo/default-policy",
     *     tags={"WFO/Policies"},
     *     summary="Set the policy new employees get",
     *     description="An active policy, Exempt (exempt true, no policyId) or none (neither). Audited.",
     *     operationId="update-wfo-default-policy",
     *     @OA\RequestBody(
     *         @OA\JsonContent(
     *             type="object",
     *             @OA\Property(property="policyId", type="integer", nullable=true),
     *             @OA\Property(property="exempt", type="boolean")
     *         )
     *     ),
     *     @OA\Response(response="200", description="Success, the new default as for GET"),
     *     @OA\Response(response="422", description="Inactive policy, or both a policy and Exempt")
     * )
     *
     * @inheritDoc
     */
    public function update(): EndpointResourceResult
    {
        $params = $this->getRequestParams();
        $this->getPolicyService()->setDefaultPolicy(
            $params->getIntOrNull(RequestParams::PARAM_TYPE_BODY, self::PARAMETER_POLICY_ID),
            $params->getBoolean(RequestParams::PARAM_TYPE_BODY, self::PARAMETER_EXEMPT, false)
        );
        return new EndpointResourceResult(ArrayModel::class, $this->getDefaultPolicyArray());
    }

    public function getValidationRuleForUpdate(): ParamRuleCollection
    {
        $decorator = $this->getValidationDecorator();
        return new ParamRuleCollection(
            new ParamRule(CommonParams::PARAMETER_ID),
            $decorator->notRequiredParamRule(new ParamRule(self::PARAMETER_POLICY_ID, new Rule(Rules::POSITIVE)), true),
            $decorator->notRequiredParamRule(new ParamRule(self::PARAMETER_EXEMPT, new Rule(Rules::BOOL_TYPE))),
        );
    }

    /**
     * @return array{set: bool, exempt: bool, policy: array{id: int, name: string}|null}
     */
    private function getDefaultPolicyArray(): array
    {
        $default = $this->getPolicyService()->getDefaultPolicy();
        $policy = $default['policy'];
        return [
            'set' => $default['set'],
            'exempt' => $default['set'] && $policy === null,
            'policy' => $policy === null ? null : ['id' => $policy->getId(), 'name' => $policy->getName()],
            'matches' => $this->getAssignmentRuleService()->getDefaultMatchCount(),
        ];
    }

    public function delete(): EndpointResult
    {
        throw $this->getNotImplementedException();
    }

    public function getValidationRuleForDelete(): ParamRuleCollection
    {
        throw $this->getNotImplementedException();
    }
}
