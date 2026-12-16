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
use OrangeHRM\Core\Api\V2\Exception\ForbiddenException;
use OrangeHRM\Core\Api\V2\Exception\NotImplementedException;
use OrangeHRM\Core\Api\V2\ParameterBag;
use OrangeHRM\Core\Api\V2\RequestParams;
use OrangeHRM\Core\Api\V2\Validator\ParamRule;
use OrangeHRM\Core\Api\V2\Validator\ParamRuleCollection;
use OrangeHRM\Core\Api\V2\Validator\Rule;
use OrangeHRM\Core\Api\V2\Validator\Rules;
use OrangeHRM\Core\Traits\Auth\AuthUserTrait;
use OrangeHRM\Wfo\Api\Model\WfoMyDayModel;
use OrangeHRM\Wfo\Service\ReportService;
use OrangeHRM\Wfo\Traits\Service\WfoClockTrait;

/**
 * Fork patch (WFO)
 * ESS reads (data group apiv2_wfo_my_days). Only the logged-in user's own employee is ever read (Review Focus 2).
 */
class WfoMyDaysAPI extends Endpoint implements CollectionEndpoint
{
    use AuthUserTrait;
    use WfoClockTrait;

    public const FILTER_FROM_DATE = 'fromDate';
    public const FILTER_TO_DATE = 'toDate';

    private ?ReportService $reportService = null;

    public function getReportService(): ReportService
    {
        return $this->reportService ??= new ReportService();
    }

    /**
     * @OA\Get(
     *     path="/api/v2/wfo/my/days",
     *     tags={"WFO/My WFO"},
     *     summary="The logged-in employee's day results with today's live overlay, newest first",
     *     operationId="get-wfo-my-days",
     *     @OA\Parameter(name="fromDate", in="query", required=false, @OA\Schema(type="string", format="date")),
     *     @OA\Parameter(
     *         name="toDate",
     *         in="query",
     *         required=false,
     *         description="Defaults to today",
     *         @OA\Schema(type="string", format="date")
     *     ),
     *     @OA\Parameter(ref="#/components/parameters/limit"),
     *     @OA\Parameter(ref="#/components/parameters/offset"),
     *     @OA\Response(
     *         response="200",
     *         description="Success",
     *         @OA\JsonContent(
     *             @OA\Property(property="data", type="array", @OA\Items(ref="#/components/schemas/Wfo-MyDayModel")),
     *             @OA\Property(
     *                 property="meta",
     *                 type="object",
     *                 @OA\Property(property="total", type="integer"),
     *                 @OA\Property(property="asOf", type="string", format="date")
     *             )
     *         )
     *     ),
     *     @OA\Response(response="403", ref="#/components/responses/ForbiddenResponse")
     * )
     *
     * @inheritDoc
     */
    public function getAll(): EndpointCollectionResult
    {
        $empNumber = $this->getAuthUser()->getEmpNumber();
        if ($empNumber === null) {
            throw new ForbiddenException();
        }
        $query = RequestParams::PARAM_TYPE_QUERY;
        $params = $this->getRequestParams();
        $fromDate = $params->getDateTimeOrNull($query, self::FILTER_FROM_DATE)?->format('Y-m-d');
        $toDate = $params->getDateTimeOrNull($query, self::FILTER_TO_DATE)?->format('Y-m-d')
            ?? $this->getWfoClock()->today()->format('Y-m-d');
        $limit = $params->getInt($query, CommonParams::PARAMETER_LIMIT, 0);
        $offset = $params->getInt($query, CommonParams::PARAMETER_OFFSET, 0);

        $service = $this->getReportService();
        return new EndpointCollectionResult(
            WfoMyDayModel::class,
            $service->getMyDays($empNumber, $fromDate, $toDate, $limit, $offset),
            new ParameterBag([
                CommonParams::PARAMETER_TOTAL => $service->countMyDays($empNumber, $fromDate, $toDate),
                'asOf' => $service->getAsOf(),
            ])
        );
    }

    public function getValidationRuleForGetAll(): ParamRuleCollection
    {
        $decorator = $this->getValidationDecorator();
        return new ParamRuleCollection(
            $decorator->notRequiredParamRule(new ParamRule(self::FILTER_FROM_DATE, new Rule(Rules::API_DATE))),
            $decorator->notRequiredParamRule(new ParamRule(self::FILTER_TO_DATE, new Rule(Rules::API_DATE))),
            ...$this->getSortingAndPaginationParamsRules([], true)
        );
    }

    /**
     * @inheritDoc
     */
    public function create(): EndpointResourceResult
    {
        throw new NotImplementedException();
    }

    /**
     * @inheritDoc
     */
    public function getValidationRuleForCreate(): ParamRuleCollection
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
