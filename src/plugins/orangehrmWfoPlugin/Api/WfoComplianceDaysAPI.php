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
use OrangeHRM\Wfo\Api\Model\WfoComplianceDayModel;
use OrangeHRM\Wfo\Api\Traits\WfoComplianceFilterParamsTrait;
use OrangeHRM\Wfo\Service\ComplianceReportService;

/**
 * Fork patch (WFO)
 * The compliance report's drill-down (FR-9.5). WfoHr and WfoViewer read (data group apiv2_wfo_reports_compliance_days).
 */
class WfoComplianceDaysAPI extends Endpoint implements CollectionEndpoint
{
    use WfoComplianceFilterParamsTrait;

    public const PARAMETER_EMP_NUMBER = 'empNumber';

    private ?ComplianceReportService $complianceReportService = null;

    public function getComplianceReportService(): ComplianceReportService
    {
        return $this->complianceReportService ??= new ComplianceReportService();
    }

    /**
     * @OA\Get(
     *     path="/api/v2/wfo/reports/compliance/{empNumber}/days",
     *     tags={"WFO/Reports"},
     *     summary="An employee's stored day results for a date range, with corrections and exceptions",
     *     description="Every stored row (any status) under the report's location, sub-unit, job title and policy filters, by date.",
     *     operationId="get-wfo-compliance-days",
     *     @OA\PathParameter(name="empNumber", @OA\Schema(type="integer")),
     *     @OA\Parameter(name="fromDate", in="query", required=true, @OA\Schema(type="string", format="date")),
     *     @OA\Parameter(name="toDate", in="query", required=true, @OA\Schema(type="string", format="date")),
     *     @OA\Parameter(name="locationId", in="query", required=false, @OA\Schema(type="integer")),
     *     @OA\Parameter(name="subunitId", in="query", required=false, @OA\Schema(type="integer")),
     *     @OA\Parameter(name="jobTitleId", in="query", required=false, @OA\Schema(type="integer")),
     *     @OA\Parameter(name="policyId", in="query", required=false, @OA\Schema(type="integer")),
     *     @OA\Parameter(ref="#/components/parameters/limit"),
     *     @OA\Parameter(ref="#/components/parameters/offset"),
     *     @OA\Response(
     *         response="200",
     *         description="Success",
     *         @OA\JsonContent(
     *             @OA\Property(property="data", type="array", @OA\Items(ref="#/components/schemas/Wfo-ComplianceDayModel")),
     *             @OA\Property(property="meta", type="object", @OA\Property(property="total", type="integer"))
     *         )
     *     )
     * )
     *
     * @inheritDoc
     */
    public function getAll(): EndpointCollectionResult
    {
        $filterParams = $this->getComplianceFilterParams();
        $filterParams->setEmpNumber(
            $this->getRequestParams()->getInt(RequestParams::PARAM_TYPE_ATTRIBUTE, self::PARAMETER_EMP_NUMBER)
        );
        $service = $this->getComplianceReportService();
        return new EndpointCollectionResult(
            WfoComplianceDayModel::class,
            $service->getEmployeeDays($filterParams),
            new ParameterBag([CommonParams::PARAMETER_TOTAL => $service->countEmployeeDays($filterParams)])
        );
    }

    public function getValidationRuleForGetAll(): ParamRuleCollection
    {
        return new ParamRuleCollection(
            new ParamRule(self::PARAMETER_EMP_NUMBER, new Rule(Rules::POSITIVE)),
            ...$this->getComplianceFilterRules()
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
