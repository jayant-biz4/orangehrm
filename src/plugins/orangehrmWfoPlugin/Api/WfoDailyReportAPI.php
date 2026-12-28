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
use OrangeHRM\Core\Api\V2\Exception\NotImplementedException;
use OrangeHRM\Core\Api\V2\ParameterBag;
use OrangeHRM\Core\Api\V2\RequestParams;
use OrangeHRM\Core\Api\V2\Validator\ParamRule;
use OrangeHRM\Core\Api\V2\Validator\ParamRuleCollection;
use OrangeHRM\Core\Api\V2\Validator\Rule;
use OrangeHRM\Core\Api\V2\Validator\Rules;
use OrangeHRM\Entity\WfoDayResult;
use OrangeHRM\Wfo\Api\Model\WfoDailyReportRowModel;
use OrangeHRM\Wfo\Dto\WfoDailyReportSearchFilterParams;
use OrangeHRM\Wfo\Service\ReportService;

/**
 * Fork patch (WFO)
 * WfoHr and WfoViewer read (data group apiv2_wfo_reports_daily).
 */
class WfoDailyReportAPI extends Endpoint implements CollectionEndpoint
{
    public const FILTER_DATE = 'date';
    public const FILTER_TAB = 'tab';
    public const FILTER_LOCATION_ID = 'locationId';
    public const FILTER_SUBUNIT_ID = 'subunitId';
    public const FILTER_JOB_TITLE_ID = 'jobTitleId';
    public const FILTER_POLICY_ID = 'policyId';
    public const FILTER_STATUS = 'status';

    public const STATUSES = [
        WfoDayResult::STATUS_ATTENDED,
        WfoDayResult::STATUS_ATTENDED_MANUAL,
        WfoDayResult::STATUS_EXCUSED,
        WfoDayResult::STATUS_EXCUSED_PENDING,
        WfoDayResult::STATUS_MISSED_OPEN,
        WfoDayResult::STATUS_MADE_UP,
        WfoDayResult::STATUS_VIOLATION,
        WfoDayResult::STATUS_NOT_EVALUATED,
        WfoDayResult::STATUS_EXTRA,
        WfoDayResult::STATUS_NOT_YET,
    ];

    private ?ReportService $reportService = null;

    public function getReportService(): ReportService
    {
        return $this->reportService ??= new ReportService();
    }

    /**
     * @OA\Get(
     *     path="/api/v2/wfo/reports/daily",
     *     tags={"WFO/Reports"},
     *     summary="Daily report: the stored results of a date with today's live overlay",
     *     description="Rows sorted by last name, first name. Location, sub-unit and job title filter by the day's snapshot; a sub-unit includes the ones below it. The status filter applies to the status shown; totals count the Expected tab under the other filters.",
     *     operationId="get-wfo-daily-report",
     *     @OA\Parameter(name="date", in="query", required=true, @OA\Schema(type="string", format="date")),
     *     @OA\Parameter(
     *         name="tab",
     *         in="query",
     *         required=false,
     *         @OA\Schema(type="string", enum={"expected", "extra", "not_in"}, default="expected")
     *     ),
     *     @OA\Parameter(name="locationId", in="query", required=false, @OA\Schema(type="integer")),
     *     @OA\Parameter(name="subunitId", in="query", required=false, @OA\Schema(type="integer")),
     *     @OA\Parameter(name="jobTitleId", in="query", required=false, @OA\Schema(type="integer")),
     *     @OA\Parameter(name="policyId", in="query", required=false, @OA\Schema(type="integer")),
     *     @OA\Parameter(name="status", in="query", required=false, @OA\Schema(type="string")),
     *     @OA\Parameter(ref="#/components/parameters/limit"),
     *     @OA\Parameter(ref="#/components/parameters/offset"),
     *     @OA\Response(
     *         response="200",
     *         description="Success",
     *         @OA\JsonContent(
     *             @OA\Property(property="data", type="array", @OA\Items(ref="#/components/schemas/Wfo-DailyReportRowModel")),
     *             @OA\Property(
     *                 property="meta",
     *                 type="object",
     *                 @OA\Property(property="total", type="integer"),
     *                 @OA\Property(
     *                     property="totals",
     *                     type="object",
     *                     @OA\Property(property="expected", type="integer"),
     *                     @OA\Property(property="attended", type="integer"),
     *                     @OA\Property(property="excused", type="integer"),
     *                     @OA\Property(property="missed", type="integer")
     *                 ),
     *                 @OA\Property(property="asOf", type="string", format="date"),
     *                 @OA\Property(property="provisional", type="boolean")
     *             )
     *         )
     *     )
     * )
     *
     * @inheritDoc
     */
    public function getAll(): EndpointCollectionResult
    {
        $filterParams = $this->getFilterParams();
        $service = $this->getReportService();
        return new EndpointCollectionResult(
            WfoDailyReportRowModel::class,
            $service->getDailyRows($filterParams),
            new ParameterBag([
                CommonParams::PARAMETER_TOTAL => $service->getDailyCount($filterParams),
                'totals' => $service->getDailyTotals($filterParams),
                'asOf' => $service->getAsOf(),
                'provisional' => $service->isProvisional($filterParams->getDate()),
            ])
        );
    }

    /**
     * The report's filters, also used by the CSV export
     */
    public function getFilterParams(): WfoDailyReportSearchFilterParams
    {
        $query = RequestParams::PARAM_TYPE_QUERY;
        $params = $this->getRequestParams();
        $filterParams = new WfoDailyReportSearchFilterParams();
        $this->setSortingAndPaginationParams($filterParams);
        $filterParams->setDate($params->getDateTime($query, self::FILTER_DATE)->format('Y-m-d'));
        $filterParams->setTab(
            $params->getString($query, self::FILTER_TAB, WfoDailyReportSearchFilterParams::TAB_EXPECTED)
        );
        $filterParams->setLocationId($params->getIntOrNull($query, self::FILTER_LOCATION_ID));
        $filterParams->setSubunitId($params->getIntOrNull($query, self::FILTER_SUBUNIT_ID));
        $filterParams->setJobTitleId($params->getIntOrNull($query, self::FILTER_JOB_TITLE_ID));
        $filterParams->setPolicyId($params->getIntOrNull($query, self::FILTER_POLICY_ID));
        $filterParams->setStatus($params->getStringOrNull($query, self::FILTER_STATUS));
        return $filterParams;
    }

    public function getValidationRuleForGetAll(): ParamRuleCollection
    {
        $decorator = $this->getValidationDecorator();
        return new ParamRuleCollection(
            $decorator->requiredParamRule(new ParamRule(self::FILTER_DATE, new Rule(Rules::API_DATE))),
            $decorator->notRequiredParamRule(
                new ParamRule(self::FILTER_TAB, new Rule(Rules::IN, [WfoDailyReportSearchFilterParams::TABS]))
            ),
            $decorator->notRequiredParamRule(new ParamRule(self::FILTER_LOCATION_ID, new Rule(Rules::POSITIVE))),
            $decorator->notRequiredParamRule(new ParamRule(self::FILTER_SUBUNIT_ID, new Rule(Rules::POSITIVE))),
            $decorator->notRequiredParamRule(new ParamRule(self::FILTER_JOB_TITLE_ID, new Rule(Rules::POSITIVE))),
            $decorator->notRequiredParamRule(new ParamRule(self::FILTER_POLICY_ID, new Rule(Rules::POSITIVE))),
            $decorator->notRequiredParamRule(
                new ParamRule(self::FILTER_STATUS, new Rule(Rules::IN, [self::STATUSES]))
            ),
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
