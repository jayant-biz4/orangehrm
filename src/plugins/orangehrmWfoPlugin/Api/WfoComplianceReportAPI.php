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

use DateTime;
use DateTimeZone;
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
use OrangeHRM\Wfo\Api\Model\WfoComplianceReportRowModel;
use OrangeHRM\Wfo\Api\Traits\WfoComplianceFilterParamsTrait;
use OrangeHRM\Wfo\Dto\WfoComplianceReportSearchFilterParams;
use OrangeHRM\Wfo\Service\ComplianceReportService;

/**
 * Fork patch (WFO)
 * WfoHr and WfoViewer read (data group apiv2_wfo_reports_compliance). Stored results only (plan ruling 6).
 */
class WfoComplianceReportAPI extends Endpoint implements CollectionEndpoint
{
    use WfoComplianceFilterParamsTrait;

    public const FILTER_EMP_NUMBER = 'empNumber';
    public const FILTER_INCLUDE_PAST_EMPLOYEES = 'includePastEmployees';
    public const FILTER_ONLY_WITH_VIOLATIONS = 'onlyWithViolations';
    /**
     * Ruling E: bounds the rows read for the report and its CSV exports
     */
    public const MAX_RANGE_DAYS = 366;
    public const RANGE_TOO_LONG_MESSAGE = 'The date range can be at most 366 days';

    private ?ComplianceReportService $complianceReportService = null;

    public function getComplianceReportService(): ComplianceReportService
    {
        return $this->complianceReportService ??= new ComplianceReportService();
    }

    /**
     * @OA\Get(
     *     path="/api/v2/wfo/reports/compliance",
     *     tags={"WFO/Reports"},
     *     summary="Compliance report: one row per employee for a date range, from stored day results",
     *     description="Counts days expected under a FIXED policy version; NOT_YET and NOT_EVALUATED days are left out of every count. The range is at most 366 days. Location, sub-unit (with the ones below it) and job title filter each day by its snapshot. Sorted by last name, first name.",
     *     operationId="get-wfo-compliance-report",
     *     @OA\Parameter(name="fromDate", in="query", required=true, @OA\Schema(type="string", format="date")),
     *     @OA\Parameter(name="toDate", in="query", required=true, @OA\Schema(type="string", format="date")),
     *     @OA\Parameter(name="locationId", in="query", required=false, @OA\Schema(type="integer")),
     *     @OA\Parameter(name="subunitId", in="query", required=false, @OA\Schema(type="integer")),
     *     @OA\Parameter(name="jobTitleId", in="query", required=false, @OA\Schema(type="integer")),
     *     @OA\Parameter(name="policyId", in="query", required=false, @OA\Schema(type="integer")),
     *     @OA\Parameter(name="empNumber", in="query", required=false, @OA\Schema(type="integer")),
     *     @OA\Parameter(name="includePastEmployees", in="query", required=false, @OA\Schema(type="boolean", default=false)),
     *     @OA\Parameter(name="onlyWithViolations", in="query", required=false, @OA\Schema(type="boolean", default=false)),
     *     @OA\Parameter(ref="#/components/parameters/limit"),
     *     @OA\Parameter(ref="#/components/parameters/offset"),
     *     @OA\Response(
     *         response="200",
     *         description="Success",
     *         @OA\JsonContent(
     *             @OA\Property(property="data", type="array", @OA\Items(ref="#/components/schemas/Wfo-ComplianceReportRowModel")),
     *             @OA\Property(property="meta", type="object", @OA\Property(property="total", type="integer"))
     *         )
     *     )
     * )
     *
     * @inheritDoc
     */
    public function getAll(): EndpointCollectionResult
    {
        $filterParams = $this->getFilterParams();
        $service = $this->getComplianceReportService();
        return new EndpointCollectionResult(
            WfoComplianceReportRowModel::class,
            $service->getReportRows($filterParams),
            new ParameterBag([CommonParams::PARAMETER_TOTAL => $service->getReportCount($filterParams)])
        );
    }

    /**
     * The report's filters, also used by the CSV exports
     * @throws InvalidParamException (422) when the range is longer than MAX_RANGE_DAYS, both dates included
     */
    public function getFilterParams(): WfoComplianceReportSearchFilterParams
    {
        $query = RequestParams::PARAM_TYPE_QUERY;
        $params = $this->getRequestParams();
        $filterParams = $this->getComplianceFilterParams();
        $utc = new DateTimeZone('UTC');
        $days = (new DateTime($filterParams->getFromDate(), $utc))
            ->diff(new DateTime($filterParams->getToDate(), $utc))->days + 1;
        if ($days > self::MAX_RANGE_DAYS) {
            throw new InvalidParamException(['toDate' => null], self::RANGE_TOO_LONG_MESSAGE);
        }
        $filterParams->setEmpNumber($params->getIntOrNull($query, self::FILTER_EMP_NUMBER));
        $filterParams->setIncludePastEmployees($params->getBoolean($query, self::FILTER_INCLUDE_PAST_EMPLOYEES, false));
        $filterParams->setOnlyWithViolations($params->getBoolean($query, self::FILTER_ONLY_WITH_VIOLATIONS, false));
        return $filterParams;
    }

    public function getValidationRuleForGetAll(): ParamRuleCollection
    {
        $decorator = $this->getValidationDecorator();
        // Not BOOL_VAL: notRequiredParamRule needs exactly one rule to pass (as WfoEmployeeLookupAPI)
        $boolean = fn (string $name) => $decorator->notRequiredParamRule(
            new ParamRule($name, new Rule(Rules::IN, [['true', 'false', '1', '0']]))
        );
        return new ParamRuleCollection(
            ...$this->getComplianceFilterRules(),
            ...[
                $decorator->notRequiredParamRule(new ParamRule(self::FILTER_EMP_NUMBER, new Rule(Rules::POSITIVE))),
                $boolean(self::FILTER_INCLUDE_PAST_EMPLOYEES),
                $boolean(self::FILTER_ONLY_WITH_VIOLATIONS),
            ]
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
