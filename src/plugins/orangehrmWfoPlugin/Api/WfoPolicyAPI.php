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
use OrangeHRM\Core\Api\V2\CrudEndpoint;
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
use OrangeHRM\Wfo\Api\Model\WfoPolicyModel;
use OrangeHRM\Wfo\Traits\Service\PolicyServiceTrait;

/**
 * Fork patch (WFO)
 */
class WfoPolicyAPI extends Endpoint implements CrudEndpoint
{
    use PolicyServiceTrait;

    public const PARAMETER_NAME = 'name';
    public const PARAMETER_DESCRIPTION = 'description';
    public const PARAMETER_IS_ACTIVE = 'isActive';

    public const PARAM_RULE_NAME_MAX_LENGTH = 100;
    public const PARAM_RULE_DESCRIPTION_MAX_LENGTH = 1000;

    /**
     * @OA\Get(
     *     path="/api/v2/wfo/policies",
     *     tags={"WFO/Policies"},
     *     summary="List WFO policies",
     *     operationId="list-wfo-policies",
     *     @OA\Response(
     *         response="200",
     *         description="Success",
     *         @OA\JsonContent(
     *             @OA\Property(property="data", type="array", @OA\Items(ref="#/components/schemas/Wfo-PolicyModel")),
     *             @OA\Property(property="meta", type="object", @OA\Property(property="total", type="integer"))
     *         )
     *     )
     * )
     *
     * @inheritDoc
     */
    public function getAll(): EndpointCollectionResult
    {
        $policies = $this->getPolicyService()->getPolicies();
        return new EndpointCollectionResult(
            WfoPolicyModel::class,
            $policies,
            new ParameterBag([CommonParams::PARAMETER_TOTAL => count($policies)])
        );
    }

    public function getValidationRuleForGetAll(): ParamRuleCollection
    {
        return new ParamRuleCollection();
    }

    /**
     * @OA\Post(
     *     path="/api/v2/wfo/policies",
     *     tags={"WFO/Policies"},
     *     summary="Create a WFO policy",
     *     description="The policy starts inactive; add a version, then activate it. Duplicate name: 422.",
     *     operationId="create-wfo-policy",
     *     @OA\RequestBody(
     *         @OA\JsonContent(
     *             type="object",
     *             required={"name"},
     *             @OA\Property(property="name", type="string"),
     *             @OA\Property(property="description", type="string", nullable=true)
     *         )
     *     ),
     *     @OA\Response(
     *         response="200",
     *         description="Success",
     *         @OA\JsonContent(
     *             @OA\Property(property="data", ref="#/components/schemas/Wfo-PolicyModel"),
     *             @OA\Property(property="meta", type="object")
     *         )
     *     )
     * )
     *
     * @inheritDoc
     */
    public function create(): EndpointResourceResult
    {
        $body = RequestParams::PARAM_TYPE_BODY;
        $policy = $this->getPolicyService()->createPolicy(
            $this->getRequestParams()->getString($body, self::PARAMETER_NAME),
            $this->getRequestParams()->getStringOrNull($body, self::PARAMETER_DESCRIPTION)
        );
        return new EndpointResourceResult(WfoPolicyModel::class, $policy);
    }

    public function getValidationRuleForCreate(): ParamRuleCollection
    {
        return new ParamRuleCollection(...$this->getNameAndDescriptionRules());
    }

    /**
     * @OA\Get(
     *     path="/api/v2/wfo/policies/{id}",
     *     tags={"WFO/Policies"},
     *     summary="Get a WFO policy",
     *     operationId="get-wfo-policy",
     *     @OA\PathParameter(name="id", @OA\Schema(type="integer")),
     *     @OA\Response(
     *         response="200",
     *         description="Success",
     *         @OA\JsonContent(
     *             @OA\Property(property="data", ref="#/components/schemas/Wfo-PolicyModel"),
     *             @OA\Property(property="meta", type="object")
     *         )
     *     ),
     *     @OA\Response(response="404", ref="#/components/responses/RecordNotFound")
     * )
     *
     * @inheritDoc
     */
    public function getOne(): EndpointResourceResult
    {
        return new EndpointResourceResult(
            WfoPolicyModel::class,
            $this->getPolicyService()->getPolicy($this->getAttributeId())
        );
    }

    public function getValidationRuleForGetOne(): ParamRuleCollection
    {
        return new ParamRuleCollection(new ParamRule(CommonParams::PARAMETER_ID, new Rule(Rules::POSITIVE)));
    }

    /**
     * @OA\Put(
     *     path="/api/v2/wfo/policies/{id}",
     *     tags={"WFO/Policies"},
     *     summary="Update a WFO policy",
     *     description="Activating a policy without a version, or a duplicate name: 422.",
     *     operationId="update-wfo-policy",
     *     @OA\PathParameter(name="id", @OA\Schema(type="integer")),
     *     @OA\RequestBody(
     *         @OA\JsonContent(
     *             type="object",
     *             required={"name", "isActive"},
     *             @OA\Property(property="name", type="string"),
     *             @OA\Property(property="description", type="string", nullable=true),
     *             @OA\Property(property="isActive", type="boolean")
     *         )
     *     ),
     *     @OA\Response(
     *         response="200",
     *         description="Success",
     *         @OA\JsonContent(
     *             @OA\Property(property="data", ref="#/components/schemas/Wfo-PolicyModel"),
     *             @OA\Property(property="meta", type="object")
     *         )
     *     ),
     *     @OA\Response(response="404", ref="#/components/responses/RecordNotFound")
     * )
     *
     * @inheritDoc
     */
    public function update(): EndpointResourceResult
    {
        $body = RequestParams::PARAM_TYPE_BODY;
        $id = $this->getAttributeId();
        $service = $this->getPolicyService();
        $policy = $service->updatePolicy(
            $id,
            $this->getRequestParams()->getString($body, self::PARAMETER_NAME),
            $this->getRequestParams()->getStringOrNull($body, self::PARAMETER_DESCRIPTION)
        );
        $service->setActive($id, $this->getRequestParams()->getBoolean($body, self::PARAMETER_IS_ACTIVE));
        return new EndpointResourceResult(WfoPolicyModel::class, $policy);
    }

    public function getValidationRuleForUpdate(): ParamRuleCollection
    {
        return new ParamRuleCollection(
            new ParamRule(CommonParams::PARAMETER_ID, new Rule(Rules::POSITIVE)),
            ...$this->getNameAndDescriptionRules(),
            ...[
                $this->getValidationDecorator()->requiredParamRule(
                    new ParamRule(self::PARAMETER_IS_ACTIVE, new Rule(Rules::BOOL_TYPE))
                ),
            ]
        );
    }

    /**
     * @OA\Delete(
     *     path="/api/v2/wfo/policies",
     *     tags={"WFO/Policies"},
     *     summary="Delete WFO policies",
     *     description="All or none. A policy that assignments or job title defaults use can't be deleted (422).",
     *     operationId="delete-wfo-policies",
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
        $this->getPolicyService()->deletePolicies($ids);
        return new EndpointResourceResult(ArrayModel::class, $ids);
    }

    public function getValidationRuleForDelete(): ParamRuleCollection
    {
        return new ParamRuleCollection(new ParamRule(CommonParams::PARAMETER_IDS, new Rule(Rules::INT_ARRAY)));
    }

    /**
     * @return ParamRule[]
     */
    private function getNameAndDescriptionRules(): array
    {
        return [
            $this->getValidationDecorator()->requiredParamRule(
                new ParamRule(
                    self::PARAMETER_NAME,
                    new Rule(Rules::STRING_TYPE),
                    new Rule(Rules::LENGTH, [1, self::PARAM_RULE_NAME_MAX_LENGTH])
                )
            ),
            $this->getValidationDecorator()->notRequiredParamRule(
                new ParamRule(
                    self::PARAMETER_DESCRIPTION,
                    new Rule(Rules::STRING_TYPE),
                    new Rule(Rules::LENGTH, [null, self::PARAM_RULE_DESCRIPTION_MAX_LENGTH])
                ),
                true
            ),
        ];
    }
}
