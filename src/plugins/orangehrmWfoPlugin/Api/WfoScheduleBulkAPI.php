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
use OrangeHRM\Core\Api\V2\CollectionEndpoint;
use OrangeHRM\Core\Api\V2\Endpoint;
use OrangeHRM\Core\Api\V2\EndpointCollectionResult;
use OrangeHRM\Core\Api\V2\EndpointResourceResult;
use OrangeHRM\Core\Api\V2\Exception\NotImplementedException;
use OrangeHRM\Core\Api\V2\Model\ArrayModel;
use OrangeHRM\Core\Api\V2\RequestParams;
use OrangeHRM\Core\Api\V2\Validator\ParamRule;
use OrangeHRM\Core\Api\V2\Validator\ParamRuleCollection;
use OrangeHRM\Core\Api\V2\Validator\Rule;
use OrangeHRM\Core\Api\V2\Validator\Rules;
use OrangeHRM\Entity\WfoSchedule;
use OrangeHRM\Wfo\Service\ScheduleBulkService;
use OrangeHRM\Wfo\Service\ScheduleService;

/**
 * Fork patch (WFO)
 * Set the same office days for many employees at once (WfoHr only, data group apiv2_wfo_schedules_bulk)
 */
class WfoScheduleBulkAPI extends Endpoint implements CollectionEndpoint
{
    public const PARAMETER_EMP_NUMBERS = 'empNumbers';
    public const PARAMETER_WEEKDAYS = 'weekdays';
    public const PARAMETER_EFFECTIVE_FROM = 'effectiveFrom';
    public const PARAMETER_REMARK = 'remark';
    public const PARAMETER_DRY_RUN = 'dryRun';

    private ?ScheduleBulkService $scheduleBulkService = null;

    public function getScheduleBulkService(): ScheduleBulkService
    {
        return $this->scheduleBulkService ??= new ScheduleBulkService();
    }

    /**
     * @OA\Post(
     *     path="/api/v2/wfo/schedules/bulk",
     *     tags={"WFO/Schedules"},
     *     summary="Set office days for many employees",
     *     description="Each employee is saved on its own through the single-employee rules: employees that can't take the days (Exempt, flexible, block, no policy, wrong number of weekdays, a left employee, your own record) are skipped with the reason and the rest are saved. dryRun true checks without saving.",
     *     operationId="save-wfo-schedules-bulk",
     *     @OA\RequestBody(
     *         @OA\JsonContent(
     *             type="object",
     *             required={"empNumbers", "weekdays", "effectiveFrom", "remark"},
     *             @OA\Property(property="empNumbers", type="array", minItems=1, maxItems=1000, @OA\Items(type="integer")),
     *             @OA\Property(
     *                 property="weekdays",
     *                 type="array",
     *                 @OA\Items(type="string", enum={"Mon", "Tue", "Wed", "Thu", "Fri", "Sat", "Sun"})
     *             ),
     *             @OA\Property(property="effectiveFrom", type="string", format="date", description="A Monday"),
     *             @OA\Property(property="remark", type="string", minLength=1, maxLength=255),
     *             @OA\Property(property="dryRun", type="boolean")
     *         )
     *     ),
     *     @OA\Response(
     *         response="200",
     *         description="Success: saved is [{empNumber, name}], skipped is [{empNumber, name, reason}]",
     *         @OA\JsonContent(@OA\Property(property="data", type="object"), @OA\Property(property="meta", type="object"))
     *     ),
     *     @OA\Response(response="422", description="No remark, a date that is not a Monday, no or unknown weekdays")
     * )
     *
     * @inheritDoc
     */
    public function create(): EndpointResourceResult
    {
        $body = RequestParams::PARAM_TYPE_BODY;
        $params = $this->getRequestParams();
        return new EndpointResourceResult(
            ArrayModel::class,
            $this->getScheduleBulkService()->saveMany(
                array_map('intval', $params->getArray($body, self::PARAMETER_EMP_NUMBERS)),
                $params->getArray($body, self::PARAMETER_WEEKDAYS),
                $params->getDateTime($body, self::PARAMETER_EFFECTIVE_FROM),
                $params->getString($body, self::PARAMETER_REMARK),
                $params->getBoolean($body, self::PARAMETER_DRY_RUN, false)
            )
        );
    }

    /**
     * @inheritDoc
     */
    public function getValidationRuleForCreate(): ParamRuleCollection
    {
        $decorator = $this->getValidationDecorator();
        return new ParamRuleCollection(
            $decorator->requiredParamRule(
                new ParamRule(
                    self::PARAMETER_EMP_NUMBERS,
                    new Rule(Rules::INT_ARRAY),
                    new Rule(Rules::CALLBACK, [
                        fn ($empNumbers) => is_array($empNumbers)
                            && $empNumbers !== []
                            && count($empNumbers) <= ScheduleBulkService::MAX_EMPLOYEES
                    ])
                )
            ),
            $decorator->requiredParamRule(
                new ParamRule(
                    self::PARAMETER_WEEKDAYS,
                    new Rule(Rules::ARRAY_TYPE),
                    new Rule(Rules::CALLBACK, [fn ($weekdays) => $this->isValidWeekdays($weekdays)])
                )
            ),
            $decorator->requiredParamRule(new ParamRule(self::PARAMETER_EFFECTIVE_FROM, new Rule(Rules::API_DATE))),
            $decorator->requiredParamRule(
                new ParamRule(
                    self::PARAMETER_REMARK,
                    new Rule(Rules::STRING_TYPE),
                    new Rule(Rules::LENGTH, [1, ScheduleService::REMARK_MAX_LENGTH])
                )
            ),
            $decorator->notRequiredParamRule(new ParamRule(self::PARAMETER_DRY_RUN, new Rule(Rules::BOOL_TYPE))),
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

    public function getAll(): EndpointCollectionResult
    {
        throw new NotImplementedException();
    }

    public function getValidationRuleForGetAll(): ParamRuleCollection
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
