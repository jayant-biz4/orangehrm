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
use OrangeHRM\Core\Api\V2\CollectionEndpoint;
use OrangeHRM\Core\Api\V2\Endpoint;
use OrangeHRM\Core\Api\V2\EndpointCollectionResult;
use OrangeHRM\Core\Api\V2\EndpointResourceResult;
use OrangeHRM\Core\Api\V2\Exception\NotImplementedException;
use OrangeHRM\Core\Api\V2\Model\ArrayModel;
use OrangeHRM\Core\Api\V2\ParameterBag;
use OrangeHRM\Core\Api\V2\RequestParams;
use OrangeHRM\Core\Api\V2\Validator\ParamRule;
use OrangeHRM\Core\Api\V2\Validator\ParamRuleCollection;
use OrangeHRM\Core\Api\V2\Validator\Rule;
use OrangeHRM\Core\Api\V2\Validator\Rules;
use OrangeHRM\Wfo\Service\ScheduleBulkService;

/**
 * Fork patch (WFO)
 * The Set schedule tab's employee list (WfoHr only, data group apiv2_wfo_schedule_employees): current employees with
 * the policy and schedule in force today. Unpaginated, at most ScheduleBulkService::MAX_EMPLOYEES.
 */
class WfoScheduleEmployeeAPI extends Endpoint implements CollectionEndpoint
{
    public const FILTER_LOCATION_ID = 'locationId';
    public const FILTER_SUBUNIT_ID = 'subunitId';
    public const FILTER_JOB_TITLE_ID = 'jobTitleId';
    public const FILTER_EMP_NUMBER = 'empNumber';
    public const FILTER_NOT_SET_ONLY = 'notSetOnly';
    public const FILTER_SHOW = 'show';

    private ?ScheduleBulkService $scheduleBulkService = null;

    public function getScheduleBulkService(): ScheduleBulkService
    {
        return $this->scheduleBulkService ??= new ScheduleBulkService();
    }

    /**
     * @OA\Get(
     *     path="/api/v2/wfo/schedule-employees",
     *     tags={"WFO/Schedules"},
     *     summary="Current employees with the policy and office days in force today",
     *     description="Sorted by Employee Id (natural order), not paginated. More than 1000 matches: 422 'Narrow the filters'. A sub-unit includes the ones below it. notSetOnly: only employees with no schedule in force today. show: all (default), tracked (not exempt), exempt, notSet (a fixed policy shown, no schedule shown) or changesComing (a next policy or schedule, or one shown that starts later).",
     *     operationId="list-wfo-schedule-employees",
     *     @OA\Parameter(name="locationId", in="query", required=false, @OA\Schema(type="integer")),
     *     @OA\Parameter(name="subunitId", in="query", required=false, @OA\Schema(type="integer")),
     *     @OA\Parameter(name="jobTitleId", in="query", required=false, @OA\Schema(type="integer")),
     *     @OA\Parameter(name="empNumber", in="query", required=false, @OA\Schema(type="integer")),
     *     @OA\Parameter(name="notSetOnly", in="query", required=false, @OA\Schema(type="boolean")),
     *     @OA\Parameter(name="show", in="query", required=false, @OA\Schema(type="string", enum={"all", "tracked", "exempt", "notSet", "changesComing"})),
     *     @OA\Response(
     *         response="200",
     *         description="Success: each row is {empNumber, employeeId, name, jobTitle, subunit, locations[], policy{name, type FIXED|FLEX|BLOCK|EXEMPT|NONE, requiredDays}, weekdays[], effectiveFrom, source{type UPLOAD|EDIT|EARLIER|NONE, uploadId, date, by, remark}, shown{policy, schedule}, next{policy, schedule}}; shown is what is in force today, else the first upcoming; next is the one after it. policy is null or {name, period W|M|Q|null, scheduleType FIXED|FLEX|BLOCK|EXEMPT|NONE, requiredDays, from}; schedule is null or {weekdays[], from[, source]}",
     *         @OA\JsonContent(
     *             @OA\Property(property="data", type="array", @OA\Items(type="object")),
     *             @OA\Property(property="meta", type="object", @OA\Property(property="total", type="integer"))
     *         )
     *     ),
     *     @OA\Response(response="422", description="More than 1000 employees match")
     * )
     *
     * @inheritDoc
     */
    public function getAll(): EndpointCollectionResult
    {
        $query = RequestParams::PARAM_TYPE_QUERY;
        $params = $this->getRequestParams();
        $rows = $this->getScheduleBulkService()->getEmployees([
            'locationId' => $params->getIntOrNull($query, self::FILTER_LOCATION_ID),
            'subunitId' => $params->getIntOrNull($query, self::FILTER_SUBUNIT_ID),
            'jobTitleId' => $params->getIntOrNull($query, self::FILTER_JOB_TITLE_ID),
            'empNumber' => $params->getIntOrNull($query, self::FILTER_EMP_NUMBER),
            'notSetOnly' => $params->getBoolean($query, self::FILTER_NOT_SET_ONLY),
            'show' => $params->getStringOrNull($query, self::FILTER_SHOW),
        ]);
        return new EndpointCollectionResult(
            ArrayModel::class,
            $rows,
            new ParameterBag([CommonParams::PARAMETER_TOTAL => count($rows)])
        );
    }

    /**
     * @inheritDoc
     */
    public function getValidationRuleForGetAll(): ParamRuleCollection
    {
        $decorator = $this->getValidationDecorator();
        $idRules = array_map(
            fn (string $name) => $decorator->notRequiredParamRule(new ParamRule($name, new Rule(Rules::POSITIVE))),
            [
                self::FILTER_LOCATION_ID,
                self::FILTER_SUBUNIT_ID,
                self::FILTER_JOB_TITLE_ID,
                self::FILTER_EMP_NUMBER,
            ]
        );
        // Not BOOL_VAL: it also accepts a missing value, and notRequiredParamRule needs exactly one rule to pass
        $idRules[] = $decorator->notRequiredParamRule(
            new ParamRule(self::FILTER_NOT_SET_ONLY, new Rule(Rules::IN, [['true', 'false', '1', '0']]))
        );
        $idRules[] = $decorator->notRequiredParamRule(
            new ParamRule(self::FILTER_SHOW, new Rule(Rules::IN, [['all', 'tracked', 'exempt', 'notSet', 'changesComing']]))
        );
        return new ParamRuleCollection(...$idRules);
    }

    public function create(): EndpointResourceResult
    {
        throw new NotImplementedException();
    }

    public function getValidationRuleForCreate(): ParamRuleCollection
    {
        throw new NotImplementedException();
    }

    public function delete(): EndpointResourceResult
    {
        throw new NotImplementedException();
    }

    public function getValidationRuleForDelete(): ParamRuleCollection
    {
        throw new NotImplementedException();
    }
}
