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
use OrangeHRM\Wfo\Api\Model\WfoCorrectionModel;
use OrangeHRM\Wfo\Service\CorrectionService;

/**
 * Fork patch (WFO)
 * WfoHr only (data group apiv2_wfo_corrections). CorrectionService refuses corrections of the caller's own days
 * and of future dates.
 */
class WfoCorrectionAPI extends Endpoint implements CollectionEndpoint
{
    public const PARAMETER_EMP_NUMBER = 'empNumber';
    public const PARAMETER_FROM_DATE = 'fromDate';
    public const PARAMETER_TO_DATE = 'toDate';
    public const PARAMETER_DATE = 'date';
    public const PARAMETER_PRESENT = 'present';
    public const PARAMETER_REASON = 'reason';

    private ?CorrectionService $correctionService = null;

    public function getCorrectionService(): CorrectionService
    {
        return $this->correctionService ??= new CorrectionService();
    }

    /**
     * @OA\Get(
     *     path="/api/v2/wfo/corrections",
     *     tags={"WFO/Corrections"},
     *     summary="List an employee's corrections, newest first",
     *     operationId="list-wfo-corrections",
     *     @OA\Parameter(name="empNumber", in="query", required=true, @OA\Schema(type="integer")),
     *     @OA\Parameter(name="fromDate", in="query", required=false, @OA\Schema(type="string", format="date")),
     *     @OA\Parameter(name="toDate", in="query", required=false, @OA\Schema(type="string", format="date")),
     *     @OA\Response(
     *         response="200",
     *         description="Success",
     *         @OA\JsonContent(
     *             @OA\Property(property="data", type="array", @OA\Items(ref="#/components/schemas/Wfo-CorrectionModel")),
     *             @OA\Property(property="meta", type="object", @OA\Property(property="total", type="integer"))
     *         )
     *     )
     * )
     *
     * @inheritDoc
     */
    public function getAll(): EndpointCollectionResult
    {
        $query = RequestParams::PARAM_TYPE_QUERY;
        $params = $this->getRequestParams();
        $corrections = $this->getCorrectionService()->getCorrections(
            $params->getInt($query, self::PARAMETER_EMP_NUMBER),
            $params->getDateTimeOrNull($query, self::PARAMETER_FROM_DATE),
            $params->getDateTimeOrNull($query, self::PARAMETER_TO_DATE)
        );
        return new EndpointCollectionResult(
            WfoCorrectionModel::class,
            $corrections,
            new ParameterBag([CommonParams::PARAMETER_TOTAL => count($corrections)])
        );
    }

    public function getValidationRuleForGetAll(): ParamRuleCollection
    {
        $decorator = $this->getValidationDecorator();
        return new ParamRuleCollection(
            $decorator->requiredParamRule(new ParamRule(self::PARAMETER_EMP_NUMBER, new Rule(Rules::POSITIVE))),
            $decorator->notRequiredParamRule(new ParamRule(self::PARAMETER_FROM_DATE, new Rule(Rules::API_DATE))),
            $decorator->notRequiredParamRule(new ParamRule(self::PARAMETER_TO_DATE, new Rule(Rules::API_DATE))),
        );
    }

    /**
     * @OA\Post(
     *     path="/api/v2/wfo/corrections",
     *     tags={"WFO/Corrections"},
     *     summary="Correct an employee's day",
     *     description="Replaces the employee's correction on the same date. Future dates: 422. Your own days: 403. The employee is evaluated at once.",
     *     operationId="save-wfo-correction",
     *     @OA\RequestBody(
     *         @OA\JsonContent(
     *             type="object",
     *             required={"empNumber", "date", "present", "reason"},
     *             @OA\Property(property="empNumber", type="integer"),
     *             @OA\Property(property="date", type="string", format="date"),
     *             @OA\Property(property="present", type="boolean"),
     *             @OA\Property(property="reason", type="string", minLength=1, maxLength=255)
     *         )
     *     ),
     *     @OA\Response(
     *         response="200",
     *         description="Success",
     *         @OA\JsonContent(
     *             @OA\Property(property="data", ref="#/components/schemas/Wfo-CorrectionModel"),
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
        $correction = $this->getCorrectionService()->save(
            $params->getInt($body, self::PARAMETER_EMP_NUMBER),
            $params->getDateTime($body, self::PARAMETER_DATE),
            $params->getBoolean($body, self::PARAMETER_PRESENT),
            $params->getString($body, self::PARAMETER_REASON)
        );
        return new EndpointResourceResult(WfoCorrectionModel::class, $correction);
    }

    public function getValidationRuleForCreate(): ParamRuleCollection
    {
        $decorator = $this->getValidationDecorator();
        return new ParamRuleCollection(
            $decorator->requiredParamRule(new ParamRule(self::PARAMETER_EMP_NUMBER, new Rule(Rules::POSITIVE))),
            $decorator->requiredParamRule(new ParamRule(self::PARAMETER_DATE, new Rule(Rules::API_DATE))),
            $decorator->requiredParamRule(new ParamRule(self::PARAMETER_PRESENT, new Rule(Rules::BOOL_TYPE))),
            $decorator->requiredParamRule(
                new ParamRule(
                    self::PARAMETER_REASON,
                    new Rule(Rules::STRING_TYPE),
                    new Rule(Rules::LENGTH, [1, CorrectionService::REASON_MAX_LENGTH])
                )
            ),
        );
    }

    /**
     * @OA\Delete(
     *     path="/api/v2/wfo/corrections",
     *     tags={"WFO/Corrections"},
     *     summary="Delete corrections",
     *     description="All or none. Your own days: 403. The employees are evaluated at once.",
     *     operationId="delete-wfo-corrections",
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
        $this->getCorrectionService()->deleteCorrections($ids);
        return new EndpointResourceResult(ArrayModel::class, $ids);
    }

    public function getValidationRuleForDelete(): ParamRuleCollection
    {
        return new ParamRuleCollection(
            new ParamRule(CommonParams::PARAMETER_IDS, new Rule(Rules::INT_ARRAY)),
        );
    }
}
