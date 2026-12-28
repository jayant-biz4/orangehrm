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
use OrangeHRM\Entity\WfoRoleRule;
use OrangeHRM\Wfo\Api\Model\WfoRoleRuleModel;
use OrangeHRM\Wfo\Dto\WfoRoleRuleSearchFilterParams;
use OrangeHRM\Wfo\Service\WfoRoleRuleService;

/**
 * Fork patch (WFO)
 * Admin and WfoHr reach this endpoint (data group apiv2_wfo_role_rules); WfoRoleRuleService enforces who may
 * change which rule.
 */
class WfoRoleRuleAPI extends Endpoint implements CollectionEndpoint
{
    public const PARAMETER_ROLE = 'role';
    public const PARAMETER_RULE_TYPE = 'ruleType';
    public const PARAMETER_REF_ID = 'refId';
    public const META_HR_BOOTSTRAP_OPEN = 'hrBootstrapOpen';

    public const ROLES = [WfoRoleRule::ROLE_HR, WfoRoleRule::ROLE_VIEWER, WfoRoleRule::ROLE_PLANNER];
    public const RULE_TYPES = [
        WfoRoleRule::RULE_TYPE_SUBUNIT,
        WfoRoleRule::RULE_TYPE_JOB_TITLE,
        WfoRoleRule::RULE_TYPE_USER,
    ];

    private ?WfoRoleRuleService $wfoRoleRuleService = null;

    public function getWfoRoleRuleService(): WfoRoleRuleService
    {
        return $this->wfoRoleRuleService ??= new WfoRoleRuleService();
    }

    /**
     * @OA\Get(
     *     path="/api/v2/wfo/role-rules",
     *     tags={"WFO/Role Rules"},
     *     summary="List WFO role rules",
     *     operationId="list-wfo-role-rules",
     *     @OA\Parameter(name="role", in="query", required=false, @OA\Schema(type="string", enum={"HR", "VIEWER", "PLANNER"})),
     *     @OA\Parameter(name="sortField", in="query", required=false, @OA\Schema(type="string", enum={"roleRule.id"})),
     *     @OA\Parameter(ref="#/components/parameters/sortOrder"),
     *     @OA\Parameter(ref="#/components/parameters/limit"),
     *     @OA\Parameter(ref="#/components/parameters/offset"),
     *     @OA\Response(
     *         response="200",
     *         description="Success",
     *         @OA\JsonContent(
     *             @OA\Property(property="data", type="array", @OA\Items(ref="#/components/schemas/Wfo-RoleRuleModel")),
     *             @OA\Property(property="meta", type="object", @OA\Property(property="total", type="integer"),
     *             @OA\Property(property="hrBootstrapOpen", type="boolean"))
     *         )
     *     )
     * )
     *
     * @inheritDoc
     */
    public function getAll(): EndpointCollectionResult
    {
        $filterParams = new WfoRoleRuleSearchFilterParams();
        $this->setSortingAndPaginationParams($filterParams);
        $filterParams->setRole(
            $this->getRequestParams()->getStringOrNull(RequestParams::PARAM_TYPE_QUERY, self::PARAMETER_ROLE)
        );
        return new EndpointCollectionResult(
            WfoRoleRuleModel::class,
            $this->getWfoRoleRuleService()->getRoleRuleRows($filterParams),
            new ParameterBag([
                CommonParams::PARAMETER_TOTAL => $this->getWfoRoleRuleService()->getRoleRuleRowCount($filterParams),
                self::META_HR_BOOTSTRAP_OPEN => $this->getWfoRoleRuleService()->isHrBootstrapOpen(),
            ])
        );
    }

    public function getValidationRuleForGetAll(): ParamRuleCollection
    {
        return new ParamRuleCollection(
            $this->getValidationDecorator()->notRequiredParamRule(
                new ParamRule(self::PARAMETER_ROLE, new Rule(Rules::IN, [self::ROLES]))
            ),
            ...$this->getSortingAndPaginationParamsRules(WfoRoleRuleSearchFilterParams::ALLOWED_SORT_FIELDS)
        );
    }

    /**
     * @OA\Post(
     *     path="/api/v2/wfo/role-rules",
     *     tags={"WFO/Role Rules"},
     *     summary="Add a WFO role rule",
     *     description="HR rules: WfoHr, or Admin while no HR rule exists. VIEWER and PLANNER rules: Admin.",
     *     operationId="add-wfo-role-rule",
     *     @OA\RequestBody(
     *         @OA\JsonContent(
     *             type="object",
     *             required={"role", "ruleType", "refId"},
     *             @OA\Property(property="role", type="string", enum={"HR", "VIEWER", "PLANNER"}),
     *             @OA\Property(property="ruleType", type="string", enum={"SUBUNIT", "JOB_TITLE", "USER"}),
     *             @OA\Property(property="refId", type="integer")
     *         )
     *     ),
     *     @OA\Response(
     *         response="200",
     *         description="Success",
     *         @OA\JsonContent(
     *             @OA\Property(property="data", ref="#/components/schemas/Wfo-RoleRuleModel"),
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
        $rule = $this->getWfoRoleRuleService()->addRule(
            $params->getString($body, self::PARAMETER_ROLE),
            $params->getString($body, self::PARAMETER_RULE_TYPE),
            $params->getInt($body, self::PARAMETER_REF_ID)
        );
        return new EndpointResourceResult(
            WfoRoleRuleModel::class,
            $this->getWfoRoleRuleService()->getRoleRuleRow($rule->getId())
        );
    }

    public function getValidationRuleForCreate(): ParamRuleCollection
    {
        return new ParamRuleCollection(
            $this->getValidationDecorator()->requiredParamRule(
                new ParamRule(self::PARAMETER_ROLE, new Rule(Rules::IN, [self::ROLES]))
            ),
            $this->getValidationDecorator()->requiredParamRule(
                new ParamRule(self::PARAMETER_RULE_TYPE, new Rule(Rules::IN, [self::RULE_TYPES]))
            ),
            $this->getValidationDecorator()->requiredParamRule(
                new ParamRule(self::PARAMETER_REF_ID, new Rule(Rules::POSITIVE))
            ),
        );
    }

    /**
     * @OA\Delete(
     *     path="/api/v2/wfo/role-rules",
     *     tags={"WFO/Role Rules"},
     *     summary="Delete WFO role rules",
     *     description="All or none. The last HR rule can't be deleted (422).",
     *     operationId="delete-wfo-role-rules",
     *     @OA\RequestBody(ref="#/components/requestBodies/DeleteRequestBody"),
     *     @OA\Response(response="200", ref="#/components/responses/DeleteResponse"),
     *     @OA\Response(response="403", ref="#/components/responses/ForbiddenResponse"),
     *     @OA\Response(response="404", ref="#/components/responses/RecordNotFound")
     * )
     *
     * @inheritDoc
     */
    public function delete(): EndpointResourceResult
    {
        $ids = $this->getRequestParams()->getArray(RequestParams::PARAM_TYPE_BODY, CommonParams::PARAMETER_IDS);
        $this->getWfoRoleRuleService()->deleteRules($ids);
        return new EndpointResourceResult(ArrayModel::class, $ids);
    }

    public function getValidationRuleForDelete(): ParamRuleCollection
    {
        return new ParamRuleCollection(
            new ParamRule(CommonParams::PARAMETER_IDS, new Rule(Rules::INT_ARRAY)),
        );
    }
}
