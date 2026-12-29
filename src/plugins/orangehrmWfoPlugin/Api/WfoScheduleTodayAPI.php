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
use OrangeHRM\Wfo\Service\TodayScheduleService;

/**
 * Fork patch (WFO)
 * Today's Schedule (WfoHr and WfoPlanner, data group apiv2_wfo_schedule_today): the current employees due in the
 * office today, with the counts. Unpaginated.
 */
class WfoScheduleTodayAPI extends Endpoint implements CollectionEndpoint
{
    public const FILTER_LOCATION_ID = 'locationId';
    public const FILTER_SUBUNIT_ID = 'subunitId';
    public const FILTER_JOB_TITLE_ID = 'jobTitleId';
    public const FILTER_EMP_NUMBER = 'empNumber';

    private ?TodayScheduleService $todayScheduleService = null;

    public function getTodayScheduleService(): TodayScheduleService
    {
        return $this->todayScheduleService ??= new TodayScheduleService();
    }

    /**
     * @OA\Get(
     *     path="/api/v2/wfo/schedule-today",
     *     tags={"WFO/Schedules"},
     *     summary="Current employees due in the office today",
     *     description="Today in Asia/Kolkata. Left out: anyone excused today (approved leave, holiday, home town, approved exception), flexible, block and exempt policies, and days not in the schedule. why: SCHEDULE, LEAVE_PENDING (scheduled, leave pending), MAKEUP (an approved make-up date) or POSTING (at a client site). Sorted by Employee Id. A sub-unit includes the ones below it.",
     *     operationId="list-wfo-schedule-today",
     *     @OA\Parameter(name="locationId", in="query", required=false, @OA\Schema(type="integer")),
     *     @OA\Parameter(name="subunitId", in="query", required=false, @OA\Schema(type="integer")),
     *     @OA\Parameter(name="jobTitleId", in="query", required=false, @OA\Schema(type="integer")),
     *     @OA\Parameter(name="empNumber", in="query", required=false, @OA\Schema(type="integer")),
     *     @OA\Response(
     *         response="200",
     *         description="Success: each row is {empNumber, employeeId, name, jobTitle, subunit, locations[], why, leavePending, clientName, weekdays[]}; weekdays are those of the schedule in force today",
     *         @OA\JsonContent(
     *             @OA\Property(property="data", type="array", @OA\Items(type="object")),
     *             @OA\Property(
     *                 property="meta",
     *                 type="object",
     *                 @OA\Property(property="total", type="integer"),
     *                 @OA\Property(property="date", type="string", format="date"),
     *                 @OA\Property(property="dueInOffice", type="integer", description="SCHEDULE, LEAVE_PENDING and MAKEUP rows"),
     *                 @OA\Property(property="makeup", type="integer"),
     *                 @OA\Property(property="atClient", type="integer")
     *             )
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
        $today = $this->getTodayScheduleService()->getToday([
            'locationId' => $params->getIntOrNull($query, self::FILTER_LOCATION_ID),
            'subunitId' => $params->getIntOrNull($query, self::FILTER_SUBUNIT_ID),
            'jobTitleId' => $params->getIntOrNull($query, self::FILTER_JOB_TITLE_ID),
            'empNumber' => $params->getIntOrNull($query, self::FILTER_EMP_NUMBER),
        ]);
        return new EndpointCollectionResult(
            ArrayModel::class,
            $today['rows'],
            new ParameterBag([
                CommonParams::PARAMETER_TOTAL => count($today['rows']),
                'date' => $today['date'],
                'dueInOffice' => $today['counts']['dueInOffice'],
                'makeup' => $today['counts']['makeup'],
                'atClient' => $today['counts']['atClient'],
            ])
        );
    }

    /**
     * @inheritDoc
     */
    public function getValidationRuleForGetAll(): ParamRuleCollection
    {
        $decorator = $this->getValidationDecorator();
        return new ParamRuleCollection(...array_map(
            fn (string $name) => $decorator->notRequiredParamRule(new ParamRule($name, new Rule(Rules::POSITIVE))),
            [self::FILTER_LOCATION_ID, self::FILTER_SUBUNIT_ID, self::FILTER_JOB_TITLE_ID, self::FILTER_EMP_NUMBER]
        ));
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
