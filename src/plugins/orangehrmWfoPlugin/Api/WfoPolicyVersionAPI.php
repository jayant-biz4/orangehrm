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
use OrangeHRM\Core\Api\V2\CollectionEndpoint;
use OrangeHRM\Core\Api\V2\Endpoint;
use OrangeHRM\Core\Api\V2\EndpointCollectionResult;
use OrangeHRM\Core\Api\V2\EndpointResourceResult;
use OrangeHRM\Core\Api\V2\Model\ArrayModel;
use OrangeHRM\Core\Api\V2\ParameterBag;
use OrangeHRM\Core\Api\V2\RequestParams;
use OrangeHRM\Core\Api\V2\Validator\ParamRule;
use OrangeHRM\Core\Api\V2\Validator\ParamRuleCollection;
use OrangeHRM\Core\Api\V2\Validator\Rule;
use OrangeHRM\Core\Api\V2\Validator\Rules;
use OrangeHRM\Entity\WfoPolicyVersion;
use OrangeHRM\Wfo\Api\Model\WfoPolicyVersionModel;
use OrangeHRM\Wfo\Traits\Service\PolicyServiceTrait;

/**
 * Fork patch (WFO)
 * A version can't be edited. A version that has not started can be deleted.
 */
class WfoPolicyVersionAPI extends Endpoint implements CollectionEndpoint
{
    use PolicyServiceTrait;

    public const PARAMETER_POLICY_ID = 'policyId';
    public const PARAMETER_EFFECTIVE_FROM = 'effectiveFrom';
    public const PARAMETER_PERIOD = 'period';
    public const PARAMETER_SCHEDULE_TYPE = 'scheduleType';
    public const PARAMETER_REQUIRED_DAYS = 'requiredDays';

    /**
     * @OA\Get(
     *     path="/api/v2/wfo/policies/{policyId}/versions",
     *     tags={"WFO/Policies"},
     *     summary="List the versions of a WFO policy, latest first",
     *     operationId="list-wfo-policy-versions",
     *     @OA\PathParameter(name="policyId", @OA\Schema(type="integer")),
     *     @OA\Response(
     *         response="200",
     *         description="Success",
     *         @OA\JsonContent(
     *             @OA\Property(property="data", type="array", @OA\Items(ref="#/components/schemas/Wfo-PolicyVersionModel")),
     *             @OA\Property(property="meta", type="object", @OA\Property(property="total", type="integer"))
     *         )
     *     ),
     *     @OA\Response(response="404", ref="#/components/responses/RecordNotFound")
     * )
     *
     * @inheritDoc
     */
    public function getAll(): EndpointCollectionResult
    {
        $versions = $this->getPolicyService()->getPolicyVersions($this->getPolicyId());
        return new EndpointCollectionResult(
            WfoPolicyVersionModel::class,
            $versions,
            new ParameterBag([CommonParams::PARAMETER_TOTAL => count($versions)])
        );
    }

    public function getValidationRuleForGetAll(): ParamRuleCollection
    {
        return new ParamRuleCollection($this->getPolicyIdRule());
    }

    /**
     * @OA\Post(
     *     path="/api/v2/wfo/policies/{policyId}/versions",
     *     tags={"WFO/Policies"},
     *     summary="Add a version to a WFO policy",
     *     description="FIXED needs W (1-7 days). FLEX takes W (1-7), M (1-31) or Q (1-92). BLOCK takes M or Q with at least blockMinDays. effectiveFrom must start a period (Monday, 1st of month, 1st of quarter).",
     *     operationId="create-wfo-policy-version",
     *     @OA\PathParameter(name="policyId", @OA\Schema(type="integer")),
     *     @OA\RequestBody(
     *         @OA\JsonContent(
     *             type="object",
     *             required={"effectiveFrom", "period", "scheduleType", "requiredDays"},
     *             @OA\Property(property="effectiveFrom", type="string", format="date"),
     *             @OA\Property(property="period", type="string", enum={"W", "M", "Q"}),
     *             @OA\Property(property="scheduleType", type="string", enum={"FIXED", "FLEX", "BLOCK"}),
     *             @OA\Property(property="requiredDays", type="integer")
     *         )
     *     ),
     *     @OA\Response(
     *         response="200",
     *         description="Success",
     *         @OA\JsonContent(
     *             @OA\Property(property="data", ref="#/components/schemas/Wfo-PolicyVersionModel"),
     *             @OA\Property(property="meta", type="object")
     *         )
     *     ),
     *     @OA\Response(response="404", ref="#/components/responses/RecordNotFound")
     * )
     *
     * @inheritDoc
     */
    public function create(): EndpointResourceResult
    {
        $body = RequestParams::PARAM_TYPE_BODY;
        $params = $this->getRequestParams();
        $version = $this->getPolicyService()->saveVersion(
            $this->getPolicyId(),
            $params->getString($body, self::PARAMETER_PERIOD),
            $params->getString($body, self::PARAMETER_SCHEDULE_TYPE),
            $params->getInt($body, self::PARAMETER_REQUIRED_DAYS),
            $params->getDateTime($body, self::PARAMETER_EFFECTIVE_FROM)
        );
        return new EndpointResourceResult(WfoPolicyVersionModel::class, $version);
    }

    public function getValidationRuleForCreate(): ParamRuleCollection
    {
        $decorator = $this->getValidationDecorator();
        return new ParamRuleCollection(
            $this->getPolicyIdRule(),
            $decorator->requiredParamRule(new ParamRule(self::PARAMETER_EFFECTIVE_FROM, new Rule(Rules::API_DATE))),
            $decorator->requiredParamRule(
                new ParamRule(
                    self::PARAMETER_PERIOD,
                    new Rule(Rules::IN, [[
                        WfoPolicyVersion::PERIOD_WEEKLY,
                        WfoPolicyVersion::PERIOD_MONTHLY,
                        WfoPolicyVersion::PERIOD_QUARTERLY,
                    ]])
                )
            ),
            $decorator->requiredParamRule(
                new ParamRule(
                    self::PARAMETER_SCHEDULE_TYPE,
                    new Rule(Rules::IN, [[
                        WfoPolicyVersion::SCHEDULE_TYPE_FIXED,
                        WfoPolicyVersion::SCHEDULE_TYPE_FLEX,
                        WfoPolicyVersion::SCHEDULE_TYPE_BLOCK,
                    ]])
                )
            ),
            $decorator->requiredParamRule(
                new ParamRule(self::PARAMETER_REQUIRED_DAYS, new Rule(Rules::INT_TYPE), new Rule(Rules::POSITIVE))
            ),
        );
    }

    /**
     * @OA\Delete(
     *     path="/api/v2/wfo/policies/{policyId}/versions",
     *     tags={"WFO/Policies"},
     *     summary="Delete WFO policy versions that have not started",
     *     description="All or none. A version effective before today, or the last version of an active policy, can't be deleted (422).",
     *     operationId="delete-wfo-policy-versions",
     *     @OA\PathParameter(name="policyId", @OA\Schema(type="integer")),
     *     @OA\RequestBody(ref="#/components/requestBodies/DeleteRequestBody"),
     *     @OA\Response(response="200", ref="#/components/responses/DeleteResponse"),
     *     @OA\Response(response="404", ref="#/components/responses/RecordNotFound")
     * )
     *
     * @inheritDoc
     */
    public function delete(): EndpointResourceResult
    {
        $ids = $this->getRequestParams()->getArray(RequestParams::PARAM_TYPE_BODY, CommonParams::PARAMETER_IDS);
        $this->getPolicyService()->deleteVersions($this->getPolicyId(), $ids);
        return new EndpointResourceResult(ArrayModel::class, $ids);
    }

    public function getValidationRuleForDelete(): ParamRuleCollection
    {
        return new ParamRuleCollection(
            $this->getPolicyIdRule(),
            new ParamRule(CommonParams::PARAMETER_IDS, new Rule(Rules::INT_ARRAY))
        );
    }

    private function getPolicyId(): int
    {
        return $this->getRequestParams()->getInt(RequestParams::PARAM_TYPE_ATTRIBUTE, self::PARAMETER_POLICY_ID);
    }

    private function getPolicyIdRule(): ParamRule
    {
        return new ParamRule(self::PARAMETER_POLICY_ID, new Rule(Rules::POSITIVE));
    }
}
