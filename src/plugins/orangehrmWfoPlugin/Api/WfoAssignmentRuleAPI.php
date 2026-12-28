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
use OrangeHRM\Core\Api\V2\CrudEndpoint;
use OrangeHRM\Core\Api\V2\Endpoint;
use OrangeHRM\Core\Api\V2\EndpointCollectionResult;
use OrangeHRM\Core\Api\V2\EndpointResourceResult;
use OrangeHRM\Core\Api\V2\EndpointResult;
use OrangeHRM\Core\Api\V2\Exception\InvalidParamException;
use OrangeHRM\Core\Api\V2\Exception\NotImplementedException;
use OrangeHRM\Core\Api\V2\Model\ArrayModel;
use OrangeHRM\Core\Api\V2\ParameterBag;
use OrangeHRM\Core\Api\V2\RequestParams;
use OrangeHRM\Core\Api\V2\Validator\ParamRule;
use OrangeHRM\Core\Api\V2\Validator\ParamRuleCollection;
use OrangeHRM\Core\Api\V2\Validator\Rule;
use OrangeHRM\Core\Api\V2\Validator\Rules;
use OrangeHRM\Entity\WfoAssignmentRule;
use OrangeHRM\Wfo\Api\Model\WfoAssignmentRuleModel;
use OrangeHRM\Wfo\Service\AssignmentRuleService;
use OrangeHRM\Wfo\Traits\Service\AssignmentRuleServiceTrait;

/**
 * Fork patch (WFO)
 * Assignment rules, edited by Admin and WfoHr. PUT with an id updates a rule; PUT /order (no id) renumbers them.
 */
class WfoAssignmentRuleAPI extends Endpoint implements CrudEndpoint
{
    use AssignmentRuleServiceTrait;

    public const PARAMETER_POLICY_ID = 'policyId';
    public const PARAMETER_SUBUNIT_IDS = 'subunitIds';
    public const PARAMETER_INCLUDE_CHILDREN = 'includeChildren';
    public const PARAMETER_JOB_TITLE_MODE = 'jobTitleMode';
    public const PARAMETER_JOB_TITLE_IDS = 'jobTitleIds';
    public const PARAMETER_LOCATION_IDS = 'locationIds';
    public const PARAMETER_EMP_NUMBERS = 'empNumbers';

    private const ID_LIST_PARAMETERS = [
        self::PARAMETER_SUBUNIT_IDS,
        self::PARAMETER_JOB_TITLE_IDS,
        self::PARAMETER_LOCATION_IDS,
    ];

    /**
     * @OA\Get(
     *     path="/api/v2/wfo/assignment-rules",
     *     tags={"WFO/Policies"},
     *     summary="List WFO assignment rules in order",
     *     operationId="list-wfo-assignment-rules",
     *     @OA\Response(
     *         response="200",
     *         description="Success",
     *         @OA\JsonContent(
     *             @OA\Property(property="data", type="array", @OA\Items(ref="#/components/schemas/Wfo-AssignmentRuleModel")),
     *             @OA\Property(property="meta", type="object", @OA\Property(property="total", type="integer"))
     *         )
     *     )
     * )
     *
     * @inheritDoc
     */
    public function getAll(): EndpointCollectionResult
    {
        $rows = $this->getRuleRows($this->getAssignmentRuleService()->getRules());
        return new EndpointCollectionResult(
            WfoAssignmentRuleModel::class,
            $rows,
            new ParameterBag([CommonParams::PARAMETER_TOTAL => count($rows)])
        );
    }

    public function getValidationRuleForGetAll(): ParamRuleCollection
    {
        return new ParamRuleCollection();
    }

    /**
     * @OA\Post(
     *     path="/api/v2/wfo/assignment-rules",
     *     tags={"WFO/Policies"},
     *     summary="Add a WFO assignment rule as the last rule",
     *     description="The policy must be active (422); every id must exist (422); jobTitleIds may be empty only
     *         when jobTitleMode is ANY (422).",
     *     operationId="create-wfo-assignment-rule",
     *     @OA\RequestBody(ref="#/components/requestBodies/Wfo-AssignmentRuleBody"),
     *     @OA\Response(
     *         response="200",
     *         description="Success",
     *         @OA\JsonContent(
     *             @OA\Property(property="data", ref="#/components/schemas/Wfo-AssignmentRuleModel"),
     *             @OA\Property(property="meta", type="object")
     *         )
     *     )
     * )
     *
     * @OA\RequestBody(
     *     request="Wfo-AssignmentRuleBody",
     *     @OA\JsonContent(
     *         type="object",
     *         required={"policyId", "jobTitleMode"},
     *         @OA\Property(property="policyId", type="integer", nullable=true, description="null = Exempt"),
     *         @OA\Property(property="subunitIds", type="array", @OA\Items(type="integer")),
     *         @OA\Property(property="includeChildren", type="boolean", default=true),
     *         @OA\Property(property="jobTitleMode", type="string", enum={"ANY", "ONLY", "EXCEPT"}),
     *         @OA\Property(property="jobTitleIds", type="array", @OA\Items(type="integer")),
     *         @OA\Property(property="locationIds", type="array", @OA\Items(type="integer")),
     *         @OA\Property(
     *             property="empNumbers",
     *             type="array",
     *             nullable=true,
     *             @OA\Items(type="integer"),
     *             description="null: an organisation rule (absent: an organisation rule on create, the rule's
     *                 current kind on update). A list (1-500): a rule naming these employees
     *                 only; the other id lists must then be empty and jobTitleMode ANY. New names must be current
     *                 employees, never the caller (422)."
     *         )
     *     )
     * )
     *
     * @inheritDoc
     */
    public function create(): EndpointResourceResult
    {
        $rule = $this->getAssignmentRuleService()->createRule($this->getRuleValues());
        return new EndpointResourceResult(WfoAssignmentRuleModel::class, $this->getRuleRows([$rule])[0]);
    }

    public function getValidationRuleForCreate(): ParamRuleCollection
    {
        return new ParamRuleCollection(...$this->getRuleParamRules());
    }

    /**
     * @OA\Put(
     *     path="/api/v2/wfo/assignment-rules/{id}",
     *     tags={"WFO/Policies"},
     *     summary="Update a WFO assignment rule",
     *     description="Keeps its place. A changed policy must be active; an inactive policy the rule already has
     *         may stay.",
     *     operationId="update-wfo-assignment-rule",
     *     @OA\PathParameter(name="id", @OA\Schema(type="integer")),
     *     @OA\RequestBody(ref="#/components/requestBodies/Wfo-AssignmentRuleBody"),
     *     @OA\Response(
     *         response="200",
     *         description="Success",
     *         @OA\JsonContent(
     *             @OA\Property(property="data", ref="#/components/schemas/Wfo-AssignmentRuleModel"),
     *             @OA\Property(property="meta", type="object")
     *         )
     *     ),
     *     @OA\Response(response="404", ref="#/components/responses/RecordNotFound")
     * )
     *
     * @OA\Put(
     *     path="/api/v2/wfo/assignment-rules/order",
     *     tags={"WFO/Policies"},
     *     summary="Reorder the WFO assignment rules",
     *     description="ids must name every rule once (422). The rules are renumbered 1..n in this order.",
     *     operationId="reorder-wfo-assignment-rules",
     *     @OA\RequestBody(
     *         @OA\JsonContent(
     *             type="object",
     *             required={"ids"},
     *             @OA\Property(property="ids", type="array", @OA\Items(type="integer"))
     *         )
     *     ),
     *     @OA\Response(
     *         response="200",
     *         description="Success",
     *         @OA\JsonContent(
     *             @OA\Property(property="data", type="array", @OA\Items(ref="#/components/schemas/Wfo-AssignmentRuleModel")),
     *             @OA\Property(property="meta", type="object")
     *         )
     *     )
     * )
     *
     * @inheritDoc
     */
    public function update(): EndpointResult
    {
        if (!$this->isReorder()) {
            $rule = $this->getAssignmentRuleService()->updateRule($this->getAttributeId(), $this->getRuleValues());
            return new EndpointResourceResult(WfoAssignmentRuleModel::class, $this->getRuleRows([$rule])[0]);
        }
        $ids = $this->getRequestParams()->getArray(RequestParams::PARAM_TYPE_BODY, CommonParams::PARAMETER_IDS);
        return new EndpointCollectionResult(
            WfoAssignmentRuleModel::class,
            $this->getRuleRows($this->getAssignmentRuleService()->reorder($ids))
        );
    }

    public function getValidationRuleForUpdate(): ParamRuleCollection
    {
        if ($this->isReorder()) {
            return new ParamRuleCollection(
                new ParamRule(CommonParams::PARAMETER_IDS, new Rule(Rules::INT_ARRAY))
            );
        }
        return new ParamRuleCollection(
            new ParamRule(CommonParams::PARAMETER_ID, new Rule(Rules::POSITIVE)),
            ...$this->getRuleParamRules()
        );
    }

    /**
     * @OA\Delete(
     *     path="/api/v2/wfo/assignment-rules",
     *     tags={"WFO/Policies"},
     *     summary="Delete WFO assignment rules",
     *     description="All or none.",
     *     operationId="delete-wfo-assignment-rules",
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
        $this->getAssignmentRuleService()->deleteRules($ids);
        return new EndpointResourceResult(ArrayModel::class, $ids);
    }

    public function getValidationRuleForDelete(): ParamRuleCollection
    {
        return new ParamRuleCollection(new ParamRule(CommonParams::PARAMETER_IDS, new Rule(Rules::INT_ARRAY)));
    }

    public function getOne(): EndpointResourceResult
    {
        throw new NotImplementedException();
    }

    public function getValidationRuleForGetOne(): ParamRuleCollection
    {
        throw new NotImplementedException();
    }

    /**
     * /order has no id
     */
    private function isReorder(): bool
    {
        return $this->getRequestParams()->getIntOrNull(RequestParams::PARAM_TYPE_ATTRIBUTE, CommonParams::PARAMETER_ID)
            === null;
    }

    /**
     * @param WfoAssignmentRule[] $rules
     * @return array{0: WfoAssignmentRule, 1: int, 2: array<int, array{name: string, isPastEmployee: bool}>}[]
     */
    private function getRuleRows(array $rules): array
    {
        $service = $this->getAssignmentRuleService();
        $matches = $service->getMatchCounts();
        $named = array_merge([], ...array_map(fn (WfoAssignmentRule $rule) => $rule->getEmpNumbers() ?? [], $rules));
        $summaries = $service->getEmployeeSummaries(array_values(array_unique($named)));
        return array_map(
            fn (WfoAssignmentRule $rule) => [$rule, $matches[$rule->getId()] ?? 0, $summaries],
            $rules
        );
    }

    /**
     * @return array see AssignmentRuleService::createRule()
     */
    private function getRuleValues(): array
    {
        $body = RequestParams::PARAM_TYPE_BODY;
        $params = $this->getRequestParams();
        // 0 when not sent: an explicit null is needed for Exempt
        $policyId = $params->getIntOrNull($body, self::PARAMETER_POLICY_ID, 0);
        if ($policyId === 0) {
            throw new InvalidParamException([
                self::PARAMETER_POLICY_ID => new InvalidArgumentException('Send a policy id, or null for Exempt'),
            ]);
        }
        $values = [
            'policyId' => $policyId,
            'includeChildren' => $params->getBoolean($body, self::PARAMETER_INCLUDE_CHILDREN, true),
            'jobTitleMode' => $params->getString($body, self::PARAMETER_JOB_TITLE_MODE),
        ];
        foreach (self::ID_LIST_PARAMETERS as $key) {
            // null (or no value) is no list
            $values[$key] = $params->getArrayOrNull($body, $key) ?? [];
        }
        // Left out: the service keeps a rule's names on update (null on create)
        if ($params->has($body, self::PARAMETER_EMP_NUMBERS)) {
            $values['empNumbers'] = $params->getArrayOrNull($body, self::PARAMETER_EMP_NUMBERS);
        }
        return $values;
    }

    /**
     * @return ParamRule[]
     */
    private function getRuleParamRules(): array
    {
        $decorator = $this->getValidationDecorator();
        $rules = [
            // null means Exempt; an empty string is validated (and refused), not read as null
            $decorator->notRequiredParamRule(new ParamRule(self::PARAMETER_POLICY_ID, new Rule(Rules::POSITIVE)), true),
            $decorator->notRequiredParamRule(
                new ParamRule(self::PARAMETER_INCLUDE_CHILDREN, new Rule(Rules::BOOL_TYPE))
            ),
            $decorator->requiredParamRule(
                new ParamRule(
                    self::PARAMETER_JOB_TITLE_MODE,
                    new Rule(Rules::IN, [AssignmentRuleService::JOB_TITLE_MODES])
                )
            ),
        ];
        foreach (self::ID_LIST_PARAMETERS as $key) {
            // an empty string is validated (and refused), not read as null
            $rules[] = $decorator->notRequiredParamRule(new ParamRule($key, new Rule(Rules::INT_ARRAY)), true);
        }
        $rules[] = $decorator->notRequiredParamRule(
            new ParamRule(self::PARAMETER_EMP_NUMBERS, new Rule(Rules::INT_ARRAY)),
            true
        );
        return $rules;
    }
}
