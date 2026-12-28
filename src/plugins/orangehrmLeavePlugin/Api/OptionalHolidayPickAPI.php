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

namespace OrangeHRM\Leave\Api;

use OrangeHRM\Core\Api\CommonParams;
use OrangeHRM\Core\Api\V2\CollectionEndpoint;
use OrangeHRM\Core\Api\V2\Endpoint;
use OrangeHRM\Core\Api\V2\EndpointCollectionResult;
use OrangeHRM\Core\Api\V2\EndpointResourceResult;
use OrangeHRM\Core\Api\V2\EndpointResult;
use OrangeHRM\Core\Api\V2\Exception\ForbiddenException;
use OrangeHRM\Core\Api\V2\Model\ArrayModel;
use OrangeHRM\Core\Api\V2\ParameterBag;
use OrangeHRM\Core\Api\V2\RequestParams;
use OrangeHRM\Core\Api\V2\Validator\ParamRule;
use OrangeHRM\Core\Api\V2\Validator\ParamRuleCollection;
use OrangeHRM\Core\Api\V2\Validator\Rule;
use OrangeHRM\Core\Api\V2\Validator\Rules;
use OrangeHRM\Core\Traits\Auth\AuthUserTrait;
use OrangeHRM\Core\Traits\Service\DateTimeHelperTrait;
use OrangeHRM\Core\Traits\UserRoleManagerTrait;
use OrangeHRM\Entity\Employee;
use OrangeHRM\Leave\Service\LeavePolicyService;
use OrangeHRM\Leave\Traits\Service\LeaveEntitlementServiceTrait;
use OrangeHRM\Leave\Traits\Service\LeavePolicyServiceTrait;
use OrangeHRM\Leave\Traits\Service\OptionalHolidayServiceTrait;

/**
 * Fork patch (leave policy): the employee's optional holidays with their status, for the tile picker.
 */
class OptionalHolidayPickAPI extends Endpoint implements CollectionEndpoint
{
    use OptionalHolidayServiceTrait;
    use LeavePolicyServiceTrait;
    use LeaveEntitlementServiceTrait;
    use UserRoleManagerTrait;
    use AuthUserTrait;
    use DateTimeHelperTrait;

    public const PARAMETER_FROM_DATE = 'fromDate';
    public const PARAMETER_TO_DATE = 'toDate';
    public const META_BALANCE = 'balance';
    public const META_LEAVE_TYPE_ID = 'leaveTypeId';

    /**
     * @OA\Get(
     *     path="/api/v2/leave/optional-holiday-picks",
     *     tags={"Leave/Optional Holiday"},
     *     summary="List Optional Holidays of an Employee with Status",
     *     operationId="list-optional-holiday-picks",
     *     @OA\Parameter(
     *         name="empNumber",
     *         in="query",
     *         required=false,
     *         description="Defaults to the logged-in employee",
     *         @OA\Schema(type="integer")
     *     ),
     *     @OA\Parameter(name="fromDate", in="query", required=true, @OA\Schema(type="string", format="date")),
     *     @OA\Parameter(name="toDate", in="query", required=true, @OA\Schema(type="string", format="date")),
     *     @OA\Response(
     *         response="200",
     *         description="Success",
     *         @OA\JsonContent(
     *             @OA\Property(
     *                 property="data",
     *                 type="array",
     *                 @OA\Items(
     *                     type="object",
     *                     @OA\Property(property="id", type="integer"),
     *                     @OA\Property(property="date", type="string", format="date"),
     *                     @OA\Property(property="name", type="string"),
     *                     @OA\Property(
     *                         property="status",
     *                         type="string",
     *                         enum={"available", "past", "pending", "scheduled", "taken"}
     *                     )
     *                 )
     *             ),
     *             @OA\Property(
     *                 property="meta",
     *                 type="object",
     *                 @OA\Property(property="balance", type="number", nullable=true),
     *                 @OA\Property(property="leaveTypeId", type="integer", nullable=true),
     *                 @OA\Property(property="empNumber", type="integer")
     *             )
     *         )
     *     ),
     *     @OA\Response(response="403", ref="#/components/responses/ForbiddenResponse")
     * )
     *
     * @inheritDoc
     * @throws ForbiddenException
     */
    public function getAll(): EndpointResult
    {
        $query = RequestParams::PARAM_TYPE_QUERY;
        $empNumber = $this->getRequestParams()->getIntOrNull($query, CommonParams::PARAMETER_EMP_NUMBER)
            ?? $this->getAuthUser()->getEmpNumber();
        if ($empNumber === null) {
            // Logged-in user without an employee record
            throw $this->getForbiddenException();
        }
        if ($empNumber !== $this->getAuthUser()->getEmpNumber()
            && !$this->getUserRoleManager()->isEntityAccessible(Employee::class, $empNumber)) {
            throw $this->getForbiddenException();
        }
        $fromDate = $this->getRequestParams()->getDateTime($query, self::PARAMETER_FROM_DATE);
        $toDate = $this->getRequestParams()->getDateTime($query, self::PARAMETER_TO_DATE);

        $picks = $this->getOptionalHolidayService()->getOptionalHolidayPicks(
            $empNumber,
            $fromDate,
            $toDate,
            $this->getDateTimeHelper()->getNow()
        );
        $leaveTypeId = $this->getLeavePolicyService()->getIntSetting(LeavePolicyService::KEY_OPTIONAL_LEAVE_TYPE_ID);
        // The range is a calendar year, which need not match the leave period (prod: 2 Jan - 1 Jan): take the
        // balance as at today, kept inside the range, so it comes from the entitlement in force now
        $balanceDate = min(max($this->getDateTimeHelper()->getNow(), $fromDate), $toDate);
        $balance = $leaveTypeId === null
            ? null
            : $this->getLeaveEntitlementService()
                ->getLeaveBalance($empNumber, $leaveTypeId, $balanceDate, $toDate)
                ->getBalance();

        return new EndpointCollectionResult(
            ArrayModel::class,
            $picks,
            new ParameterBag([
                self::META_BALANCE => $balance,
                self::META_LEAVE_TYPE_ID => $leaveTypeId,
                CommonParams::PARAMETER_EMP_NUMBER => $empNumber,
            ])
        );
    }

    /**
     * @inheritDoc
     */
    public function getValidationRuleForGetAll(): ParamRuleCollection
    {
        return new ParamRuleCollection(
            $this->getValidationDecorator()->notRequiredParamRule(
                new ParamRule(CommonParams::PARAMETER_EMP_NUMBER, new Rule(Rules::POSITIVE))
            ),
            new ParamRule(
                self::PARAMETER_FROM_DATE,
                new Rule(Rules::API_DATE),
                new Rule(
                    Rules::LESS_THAN_OR_EQUAL,
                    [
                        fn () => $this->getRequestParams()->getDateTimeOrNull(
                            RequestParams::PARAM_TYPE_QUERY,
                            self::PARAMETER_TO_DATE
                        )
                    ]
                )
            ),
            new ParamRule(self::PARAMETER_TO_DATE, new Rule(Rules::API_DATE)),
        );
    }

    /**
     * @inheritDoc
     */
    public function create(): EndpointResourceResult
    {
        throw $this->getNotImplementedException();
    }

    /**
     * @inheritDoc
     */
    public function getValidationRuleForCreate(): ParamRuleCollection
    {
        throw $this->getNotImplementedException();
    }

    /**
     * @inheritDoc
     */
    public function delete(): EndpointResourceResult
    {
        throw $this->getNotImplementedException();
    }

    /**
     * @inheritDoc
     */
    public function getValidationRuleForDelete(): ParamRuleCollection
    {
        throw $this->getNotImplementedException();
    }
}
