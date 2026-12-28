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
use OrangeHRM\Entity\WfoSchedule;
use OrangeHRM\Wfo\Api\Model\WfoScheduleModel;
use OrangeHRM\Wfo\Traits\Service\ScheduleServiceTrait;

/**
 * Fork patch (WFO)
 * WfoHr reads and saves, WfoViewer reads (data group apiv2_wfo_schedules). ScheduleService refuses changes to the
 * caller's own schedule.
 */
class WfoScheduleAPI extends Endpoint implements CollectionEndpoint
{
    use ScheduleServiceTrait;

    public const PARAMETER_EMP_NUMBER = 'empNumber';
    public const PARAMETER_WEEKDAYS = 'weekdays';
    public const PARAMETER_EFFECTIVE_FROM = 'effectiveFrom';

    /**
     * @OA\Get(
     *     path="/api/v2/wfo/employees/{empNumber}/schedules",
     *     tags={"WFO/Schedules"},
     *     summary="List an employee's WFO schedules, newest first",
     *     operationId="list-wfo-schedules",
     *     @OA\PathParameter(name="empNumber", @OA\Schema(type="integer")),
     *     @OA\Response(
     *         response="200",
     *         description="Success",
     *         @OA\JsonContent(
     *             @OA\Property(property="data", type="array", @OA\Items(ref="#/components/schemas/Wfo-ScheduleModel")),
     *             @OA\Property(property="meta", type="object", @OA\Property(property="total", type="integer"))
     *         )
     *     )
     * )
     *
     * @inheritDoc
     */
    public function getAll(): EndpointCollectionResult
    {
        $schedules = $this->getScheduleService()->getSchedules($this->getEmpNumber());
        return new EndpointCollectionResult(
            WfoScheduleModel::class,
            $schedules,
            new ParameterBag([CommonParams::PARAMETER_TOTAL => count($schedules)])
        );
    }

    public function getValidationRuleForGetAll(): ParamRuleCollection
    {
        return new ParamRuleCollection($this->getEmpNumberRule());
    }

    /**
     * @OA\Post(
     *     path="/api/v2/wfo/employees/{empNumber}/schedules",
     *     tags={"WFO/Schedules"},
     *     summary="Save an employee's WFO schedule from a Monday",
     *     description="The employee must be on a FIXED policy on effectiveFrom. The weekdays must number the policy version's required days, each a full working day. A schedule on the same date is replaced. Your own schedule: 403.",
     *     operationId="save-wfo-schedule",
     *     @OA\PathParameter(name="empNumber", @OA\Schema(type="integer")),
     *     @OA\RequestBody(
     *         @OA\JsonContent(
     *             type="object",
     *             required={"weekdays", "effectiveFrom"},
     *             @OA\Property(
     *                 property="weekdays",
     *                 type="array",
     *                 @OA\Items(type="string", enum={"Mon", "Tue", "Wed", "Thu", "Fri", "Sat", "Sun"})
     *             ),
     *             @OA\Property(property="effectiveFrom", type="string", format="date")
     *         )
     *     ),
     *     @OA\Response(
     *         response="200",
     *         description="Success",
     *         @OA\JsonContent(
     *             @OA\Property(property="data", ref="#/components/schemas/Wfo-ScheduleModel"),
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
        $schedule = $this->getScheduleService()->save(
            $this->getEmpNumber(),
            $this->getRequestParams()->getArray($body, self::PARAMETER_WEEKDAYS),
            $this->getRequestParams()->getDateTime($body, self::PARAMETER_EFFECTIVE_FROM)
        );
        return new EndpointResourceResult(WfoScheduleModel::class, $schedule);
    }

    public function getValidationRuleForCreate(): ParamRuleCollection
    {
        $decorator = $this->getValidationDecorator();
        return new ParamRuleCollection(
            $this->getEmpNumberRule(),
            $decorator->requiredParamRule(
                new ParamRule(
                    self::PARAMETER_WEEKDAYS,
                    new Rule(Rules::ARRAY_TYPE),
                    new Rule(Rules::CALLBACK, [fn ($weekdays) => $this->isValidWeekdays($weekdays)])
                )
            ),
            $decorator->requiredParamRule(new ParamRule(self::PARAMETER_EFFECTIVE_FROM, new Rule(Rules::API_DATE))),
        );
    }

    /**
     * @param mixed $weekdays
     */
    private function isValidWeekdays($weekdays): bool
    {
        if (!is_array($weekdays) || $weekdays === []) {
            return false;
        }
        foreach ($weekdays as $weekday) {
            if (!is_string($weekday) || !in_array($weekday, WfoSchedule::WEEKDAY_NAMES, true)) {
                return false;
            }
        }
        return true;
    }

    public function delete(): EndpointResourceResult
    {
        throw new NotImplementedException();
    }

    public function getValidationRuleForDelete(): ParamRuleCollection
    {
        throw new NotImplementedException();
    }

    private function getEmpNumber(): int
    {
        return $this->getRequestParams()->getInt(RequestParams::PARAM_TYPE_ATTRIBUTE, self::PARAMETER_EMP_NUMBER);
    }

    private function getEmpNumberRule(): ParamRule
    {
        return new ParamRule(self::PARAMETER_EMP_NUMBER, new Rule(Rules::POSITIVE));
    }
}
