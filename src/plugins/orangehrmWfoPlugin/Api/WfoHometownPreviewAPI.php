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

use OpenApi\Annotations as OA;
use OrangeHRM\Core\Api\CommonParams;
use OrangeHRM\Core\Api\V2\Endpoint;
use OrangeHRM\Core\Api\V2\EndpointResourceResult;
use OrangeHRM\Core\Api\V2\Exception\NotImplementedException;
use OrangeHRM\Core\Api\V2\Model\ArrayModel;
use OrangeHRM\Core\Api\V2\RequestParams;
use OrangeHRM\Core\Api\V2\ResourceEndpoint;
use OrangeHRM\Core\Api\V2\Validator\ParamRule;
use OrangeHRM\Core\Api\V2\Validator\ParamRuleCollection;
use OrangeHRM\Core\Api\V2\Validator\Rule;
use OrangeHRM\Core\Api\V2\Validator\Rules;
use OrangeHRM\Core\Traits\Auth\AuthUserTrait;
use OrangeHRM\Wfo\Traits\Service\HometownServiceTrait;

/**
 * Fork patch (WFO)
 * What approving a home-town period would do (data group apiv2_wfo_hometown_preview, WfoHr): the exceptions it
 * would cancel, the make-up dates it would release, the long-range warning and the working days.
 * WfoMyHometownPreviewAPI is the employee's, for their own dates.
 *
 * @OA\Get(
 *     path="/api/v2/wfo/hometown-preview",
 *     tags={"WFO/Home Town"},
 *     summary="Preview a home-town period for an employee",
 *     operationId="get-wfo-hometown-preview",
 *     @OA\Parameter(name="empNumber", in="query", required=true, @OA\Schema(type="integer")),
 *     @OA\Parameter(name="fromDate", in="query", required=true, @OA\Schema(type="string", format="date")),
 *     @OA\Parameter(name="toDate", in="query", required=true, @OA\Schema(type="string", format="date")),
 *     @OA\Parameter(name="excludeId", in="query", required=false, description="The request being decided", @OA\Schema(type="integer")),
 *     @OA\Response(
 *         response="200",
 *         description="Success",
 *         @OA\JsonContent(
 *             @OA\Property(
 *                 property="data",
 *                 type="object",
 *                 @OA\Property(property="exceptions", type="array", description="Dates of the exceptions it would cancel", @OA\Items(type="string", format="date")),
 *                 @OA\Property(property="makeups", type="array", description="Make-up dates it would release", @OA\Items(type="string", format="date")),
 *                 @OA\Property(property="warn", type="boolean", description="Longer than wfo.hometown_warn_days"),
 *                 @OA\Property(property="workDays", type="integer")
 *             ),
 *             @OA\Property(property="meta", type="object")
 *         )
 *     )
 * )
 */
class WfoHometownPreviewAPI extends Endpoint implements ResourceEndpoint
{
    use AuthUserTrait;
    use HometownServiceTrait;

    public const PARAMETER_EMP_NUMBER = 'empNumber';
    public const PARAMETER_FROM_DATE = 'fromDate';
    public const PARAMETER_TO_DATE = 'toDate';
    public const PARAMETER_EXCLUDE_ID = 'excludeId';

    /**
     * @inheritDoc
     */
    public function getOne(): EndpointResourceResult
    {
        $query = RequestParams::PARAM_TYPE_QUERY;
        $params = $this->getRequestParams();
        return new EndpointResourceResult(
            ArrayModel::class,
            $this->getHometownService()->preview(
                $this->getEmpNumber(),
                $params->getString($query, self::PARAMETER_FROM_DATE),
                $params->getString($query, self::PARAMETER_TO_DATE),
                $params->getIntOrNull($query, self::PARAMETER_EXCLUDE_ID)
            )
        );
    }

    public function getValidationRuleForGetOne(): ParamRuleCollection
    {
        $decorator = $this->getValidationDecorator();
        return new ParamRuleCollection(
            new ParamRule(CommonParams::PARAMETER_ID),
            ...$this->getEmpNumberRules(),
            ...[
                $decorator->requiredParamRule(new ParamRule(self::PARAMETER_FROM_DATE, new Rule(Rules::API_DATE))),
                $decorator->requiredParamRule(new ParamRule(self::PARAMETER_TO_DATE, new Rule(Rules::API_DATE))),
                $decorator->notRequiredParamRule(new ParamRule(self::PARAMETER_EXCLUDE_ID, new Rule(Rules::POSITIVE))),
            ]
        );
    }

    protected function getEmpNumber(): int
    {
        return $this->getRequestParams()->getInt(RequestParams::PARAM_TYPE_QUERY, self::PARAMETER_EMP_NUMBER);
    }

    /**
     * @return ParamRule[]
     */
    protected function getEmpNumberRules(): array
    {
        return [
            $this->getValidationDecorator()->requiredParamRule(
                new ParamRule(self::PARAMETER_EMP_NUMBER, new Rule(Rules::POSITIVE))
            ),
        ];
    }

    /**
     * @inheritDoc
     */
    public function update(): EndpointResourceResult
    {
        throw new NotImplementedException();
    }

    /**
     * @inheritDoc
     */
    public function getValidationRuleForUpdate(): ParamRuleCollection
    {
        throw new NotImplementedException();
    }

    /**
     * @inheritDoc
     */
    public function delete(): EndpointResourceResult
    {
        throw new NotImplementedException();
    }

    /**
     * @inheritDoc
     */
    public function getValidationRuleForDelete(): ParamRuleCollection
    {
        throw new NotImplementedException();
    }
}
