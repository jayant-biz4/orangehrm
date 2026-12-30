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

use Exception;
use OrangeHRM\Core\Api\CommonParams;
use OrangeHRM\Core\Api\V2\CrudEndpoint;
use OrangeHRM\Core\Api\V2\Endpoint;
use OrangeHRM\Core\Api\V2\EndpointCollectionResult;
use OrangeHRM\Core\Api\V2\EndpointResourceResult;
use OrangeHRM\Core\Api\V2\EndpointResult;
use OrangeHRM\Core\Api\V2\Model\ArrayModel;
use OrangeHRM\Core\Api\V2\ParameterBag;
use OrangeHRM\Core\Api\V2\RequestParams;
use OrangeHRM\Core\Api\V2\Validator\ParamRule;
use OrangeHRM\Core\Api\V2\Validator\ParamRuleCollection;
use OrangeHRM\Core\Api\V2\Validator\Rule;
use OrangeHRM\Core\Api\V2\Validator\Rules;
use OrangeHRM\Core\Api\V2\Validator\Rules\Composite\AllOf;
use OrangeHRM\Core\Traits\Auth\AuthUserTrait;
use OrangeHRM\Core\Traits\UserRoleManagerTrait;
use OrangeHRM\Entity\Holiday;
use OrangeHRM\Entity\Location;
use OrangeHRM\Leave\Api\Model\HolidayGroupModel;
use OrangeHRM\Leave\Api\Model\HolidayModel;
use OrangeHRM\Leave\Dto\HolidaySearchFilterParams;
use OrangeHRM\Leave\Service\HolidayGroup;
use OrangeHRM\Leave\Service\HolidayGroupException;
use OrangeHRM\Leave\Traits\Service\HolidayServiceTrait;

class HolidayAPI extends Endpoint implements CrudEndpoint
{
    use HolidayServiceTrait;
    use UserRoleManagerTrait;
    use AuthUserTrait;

    public const PARAMETER_NAME = 'name';
    public const PARAMETER_DATE = 'date';
    public const PARAMETER_RECURRING = 'recurring';
    public const PARAMETER_LENGTH = 'length';
    public const PARAMETER_LOCATION_ID = 'locationId';
    public const PARAMETER_LOCATION_IDS = 'locationIds';

    public const FILTER_FROM_DATE = 'fromDate';
    public const FILTER_TO_DATE = 'toDate';
    public const FILTER_LOCATION_ID = 'locationId';
    public const FILTER_ORG_WIDE_ONLY = 'orgWideOnly';
    public const FILTER_INCLUDE_ORG_WIDE = 'includeOrgWide';
    public const FILTER_EMP_NUMBER = 'empNumber';
    public const FILTER_CURRENT_EMPLOYEE = 'currentEmployee';
    public const FILTER_GROUPED = 'grouped';

    public const PARAM_RULE_NAME_MAX_LENGTH = 200;

    /**
     * @OA\Get(
     *     path="/api/v2/leave/holidays/{id}",
     *     tags={"Leave/Holiday"},
     *     summary="Get a Holiday",
     *     operationId="get-a-holiday",
     *     @OA\PathParameter(
     *         name="id",
     *         @OA\Schema(type="integer")
     *     ),
     *     @OA\Response(
     *         response="200",
     *         description="Success",
     *         @OA\JsonContent(
     *             @OA\Property(
     *                 property="data",
     *                 description="The holiday plus the ids and locations of its group",
     *                 allOf={
     *                     @OA\Schema(ref="#/components/schemas/Leave-HolidayModel"),
     *                     @OA\Schema(
     *                         @OA\Property(property="ids", type="array", @OA\Items(type="integer")),
     *                         @OA\Property(
     *                             property="locations",
     *                             type="array",
     *                             @OA\Items(
     *                                 @OA\Property(property="id", type="integer"),
     *                                 @OA\Property(property="name", type="string")
     *                             )
     *                         )
     *                     )
     *                 }
     *             ),
     *             @OA\Property(property="meta", type="object")
     *         )
     *     ),
     *     @OA\Response(response="404", ref="#/components/responses/RecordNotFound")
     * )
     *
     * @inheritDoc
     */
    public function getOne(): EndpointResult
    {
        $holiday = $this->getHolidayService()->getHolidayDao()->getHolidayById($this->getIdFromUrlAttributes());
        $this->throwRecordNotFoundExceptionIfNotExist($holiday, Holiday::class);

        $group = $this->toGroup($this->getHolidayService()->getHolidayDao()->getGroupOf($holiday));
        $holidayArray = (new HolidayModel($holiday))->toArray();
        $holidayArray['ids'] = $group['ids'];
        $holidayArray['locations'] = $group['locations'];
        return new EndpointResourceResult(ArrayModel::class, $holidayArray);
    }

    /**
     * @param Holiday[] $rows rows of one group
     * @return array a HolidayGroup::group() entry
     */
    private function toGroup(array $rows): array
    {
        return HolidayGroup::group($rows, fn (Holiday $holiday) => HolidayGroup::holidayKey($holiday))[0];
    }

    /**
     * @return int
     */
    private function getIdFromUrlAttributes(): int
    {
        return $this->getRequestParams()->getInt(RequestParams::PARAM_TYPE_ATTRIBUTE, CommonParams::PARAMETER_ID);
    }

    /**
     * @return ParamRule
     */
    private function getIdParamRule(): ParamRule
    {
        return new ParamRule(CommonParams::PARAMETER_ID, new Rule(Rules::POSITIVE));
    }

    /**
     * @inheritDoc
     */
    public function getValidationRuleForGetOne(): ParamRuleCollection
    {
        return new ParamRuleCollection($this->getIdParamRule());
    }

    /**
     * @OA\Get(
     *     path="/api/v2/leave/holidays",
     *     tags={"Leave/Holiday"},
     *     summary="List All Holidays",
     *     operationId="list-all-holidays",
     *     @OA\Parameter(
     *         name="toDate",
     *         in="query",
     *         required=true,
     *         @OA\Schema(type="number")
     *     ),
     *     @OA\Parameter(
     *         name="fromDate",
     *         in="query",
     *         required=true,
     *         @OA\Schema(type="number")
     *     ),
     *     @OA\Parameter(
     *         name="locationId",
     *         in="query",
     *         required=false,
     *         description="Only holidays of this location",
     *         @OA\Schema(type="integer")
     *     ),
     *     @OA\Parameter(
     *         name="orgWideOnly",
     *         in="query",
     *         required=false,
     *         description="Only organization-wide holidays",
     *         @OA\Schema(type="boolean")
     *     ),
     *     @OA\Parameter(
     *         name="includeOrgWide",
     *         in="query",
     *         required=false,
     *         description="With locationId: also include organization-wide holidays",
     *         @OA\Schema(type="boolean")
     *     ),
     *     @OA\Parameter(
     *         name="empNumber",
     *         in="query",
     *         required=false,
     *         description="Holidays effective for this employee (org-wide + employee's location)",
     *         @OA\Schema(type="integer")
     *     ),
     *     @OA\Parameter(
     *         name="currentEmployee",
     *         in="query",
     *         required=false,
     *         description="Holidays effective for the logged-in employee",
     *         @OA\Schema(type="boolean")
     *     ),
     *     @OA\Parameter(
     *         name="grouped",
     *         in="query",
     *         required=false,
     *         description="One item per holiday group (Leave-HolidayGroupModel); not with empNumber, currentEmployee or includeOrgWide",
     *         @OA\Schema(type="boolean")
     *     ),
     *     @OA\Parameter(
     *         name="sortField",
     *         in="query",
     *         required=false,
     *         @OA\Schema(type="string", enum=HolidaySearchFilterParams::ALLOWED_SORT_FIELDS)
     *     ),
     *     @OA\Parameter(ref="#/components/parameters/sortOrder"),
     *     @OA\Parameter(ref="#/components/parameters/limit"),
     *     @OA\Parameter(ref="#/components/parameters/offset"),
     *     @OA\Response(
     *         response="200",
     *         description="Success",
     *         @OA\JsonContent(
     *             @OA\Property(
     *                 property="data",
     *                 ref="#/components/schemas/Leave-HolidayModel"
     *             ),
     *             @OA\Property(property="meta",
     *                 type="object",
     *                 @OA\Property(property="total", type="integer")
     *             )
     *         )
     *     ),
     *     @OA\Response(response="404", ref="#/components/responses/RecordNotFound")
     * )
     *
     * @inheritDoc
     */
    public function getAll(): EndpointResult
    {
        $fromDate = $this->getRequestParams()->getDateTime(RequestParams::PARAM_TYPE_QUERY, self::FILTER_FROM_DATE);
        $toDate = $this->getRequestParams()->getDateTime(RequestParams::PARAM_TYPE_QUERY, self::FILTER_TO_DATE);

        $holidaySearchFilterParams = new HolidaySearchFilterParams();
        $this->setSortingAndPaginationParams($holidaySearchFilterParams);
        $holidaySearchFilterParams->setFromDate($fromDate);
        $holidaySearchFilterParams->setToDate($toDate);
        if ($this->getRequestParams()->getBoolean(RequestParams::PARAM_TYPE_QUERY, self::FILTER_GROUPED)) {
            return $this->getAllGrouped($holidaySearchFilterParams);
        }
        $this->setLocationFilter($holidaySearchFilterParams);
        $holidays = $this->getHolidayService()->searchHolidays($holidaySearchFilterParams);
        $total = $this->getHolidayService()->searchHolidaysCount($holidaySearchFilterParams);

        return new EndpointCollectionResult(
            HolidayModel::class,
            $holidays,
            new ParameterBag([CommonParams::PARAMETER_TOTAL => $total])
        );
    }

    /**
     * Admin list: one item per holiday group. Precedence: orgWideOnly > locationId
     * @param HolidaySearchFilterParams $filterParams range, limit and offset
     * @return EndpointCollectionResult
     */
    private function getAllGrouped(HolidaySearchFilterParams $filterParams): EndpointCollectionResult
    {
        $query = RequestParams::PARAM_TYPE_QUERY;
        $conflicts = [
            self::FILTER_EMP_NUMBER => $this->getRequestParams()->getIntOrNull($query, self::FILTER_EMP_NUMBER) !== null,
            self::FILTER_CURRENT_EMPLOYEE => $this->getRequestParams()->getBoolean($query, self::FILTER_CURRENT_EMPLOYEE),
            self::FILTER_INCLUDE_ORG_WIDE => $this->getRequestParams()->getBoolean($query, self::FILTER_INCLUDE_ORG_WIDE),
        ];
        foreach ($conflicts as $param => $given) {
            if ($given) {
                throw $this->getInvalidParamException($param, 'Not allowed with `' . self::FILTER_GROUPED . '`');
            }
        }

        $orgWideOnly = $this->getRequestParams()->getBoolean($query, self::FILTER_ORG_WIDE_ONLY);
        $result = $this->getHolidayService()->getHolidayGroups(
            $filterParams->getFromDate(),
            $filterParams->getToDate(),
            $orgWideOnly ? null : $this->getRequestParams()->getIntOrNull($query, self::FILTER_LOCATION_ID),
            $orgWideOnly,
            $filterParams->getLimit(),
            $filterParams->getOffset()
        );
        return new EndpointCollectionResult(
            HolidayGroupModel::class,
            $result['items'],
            new ParameterBag([CommonParams::PARAMETER_TOTAL => $result['total']])
        );
    }

    /**
     * Precedence: empNumber > currentEmployee > orgWideOnly > locationId (+ includeOrgWide)
     */
    private function setLocationFilter(HolidaySearchFilterParams $filterParams): void
    {
        $query = RequestParams::PARAM_TYPE_QUERY;
        $empNumber = $this->getRequestParams()->getIntOrNull($query, self::FILTER_EMP_NUMBER);
        $noEmployeeUser = false;
        if ($empNumber === null
            && $this->getRequestParams()->getBoolean($query, self::FILTER_CURRENT_EMPLOYEE)) {
            $empNumber = $this->getAuthUser()->getEmpNumber();
            $noEmployeeUser = $empNumber === null;
        } elseif ($empNumber !== null
            && !$this->getUserRoleManagerHelper()->isEmployeeAccessible($empNumber)) {
            throw $this->getForbiddenException();
        }

        if ($noEmployeeUser) {
            // A user without an employee record has no location: org-wide holidays only
            $filterParams->setLocationFilter(HolidaySearchFilterParams::LOCATION_FILTER_ORG_WIDE);
        } elseif ($empNumber !== null) {
            $locationId = $this->getHolidayService()->getEmployeeLocationId($empNumber);
            // An employee without a location sees org-wide holidays only
            $filterParams->setLocationFilter(
                $locationId === null
                    ? HolidaySearchFilterParams::LOCATION_FILTER_ORG_WIDE
                    : HolidaySearchFilterParams::LOCATION_FILTER_EFFECTIVE,
                $locationId
            );
        } elseif ($this->getRequestParams()->getBoolean($query, self::FILTER_ORG_WIDE_ONLY)) {
            $filterParams->setLocationFilter(HolidaySearchFilterParams::LOCATION_FILTER_ORG_WIDE);
        } else {
            $locationId = $this->getRequestParams()->getIntOrNull($query, self::FILTER_LOCATION_ID);
            if ($locationId !== null) {
                $filterParams->setLocationFilter(
                    $this->getRequestParams()->getBoolean($query, self::FILTER_INCLUDE_ORG_WIDE)
                        ? HolidaySearchFilterParams::LOCATION_FILTER_EFFECTIVE
                        : HolidaySearchFilterParams::LOCATION_FILTER_LOCATION,
                    $locationId
                );
            }
        }
    }

    /**
     * @inheritDoc
     */
    public function getValidationRuleForGetAll(): ParamRuleCollection
    {
        return new ParamRuleCollection(
            new ParamRule(self::FILTER_FROM_DATE, new Rule(Rules::API_DATE)),
            new ParamRule(self::FILTER_TO_DATE, new Rule(Rules::API_DATE)),
            $this->getValidationDecorator()->notRequiredParamRule(
                new ParamRule(self::FILTER_LOCATION_ID, new Rule(Rules::POSITIVE))
            ),
            new ParamRule(self::FILTER_ORG_WIDE_ONLY, new Rule(Rules::BOOL_VAL)),
            new ParamRule(self::FILTER_INCLUDE_ORG_WIDE, new Rule(Rules::BOOL_VAL)),
            $this->getValidationDecorator()->notRequiredParamRule(
                new ParamRule(self::FILTER_EMP_NUMBER, new Rule(Rules::POSITIVE))
            ),
            new ParamRule(self::FILTER_CURRENT_EMPLOYEE, new Rule(Rules::BOOL_VAL)),
            new ParamRule(self::FILTER_GROUPED, new Rule(Rules::BOOL_VAL)),
            ...$this->getSortingAndPaginationParamsRules()
        );
    }

    /**
     * @OA\Post(
     *     path="/api/v2/leave/holidays",
     *     tags={"Leave/Holiday"},
     *     summary="Create a Holiday",
     *     operationId="create-a-holiday",
     *     @OA\RequestBody(
     *         @OA\JsonContent(
     *             type="object",
     *             @OA\Property(property="date", type="string", format="date"),
     *             @OA\Property(
     *                 property="length",
     *                 type="integer",
     *                 enum={0, 4},
     *                 description="0 - working day, 4 - half day"
     *             ),
     *             @OA\Property(
     *                 property="name",
     *                 type="string",
     *                 maxLength=OrangeHRM\Leave\Api\HolidayAPI::PARAM_RULE_NAME_MAX_LENGTH
     *             ),
     *             @OA\Property(
     *                 property="locationId",
     *                 type="integer",
     *                 nullable=true,
     *                 description="Location id; null/absent on create = organization-wide. On update, absent = unchanged, null = organization-wide"
     *             ),
     *             @OA\Property(
     *                 property="locationIds",
     *                 type="array",
     *                 @OA\Items(type="integer"),
     *                 description="Location ids of the group (wins over locationId); empty or every location = organization-wide"
     *             ),
     *             @OA\Property(property="recurring", type="boolean"),
     *             required={"name", "date"}
     *         )
     *     ),
     *     @OA\Response(response="200",
     *         description="Success",
     *         @OA\JsonContent(
     *             @OA\Property(
     *                 property="data",
     *                 description="Leave-HolidayGroupModel when locationIds is sent",
     *                 oneOf={
     *                     @OA\Schema(ref="#/components/schemas/Leave-HolidayModel"),
     *                     @OA\Schema(ref="#/components/schemas/Leave-HolidayGroupModel")
     *                 }
     *             ),
     *             @OA\Property(property="meta", type="object")
     *         )
     *     ),
     * )
     *
     * @inheritDoc
     */
    public function create(): EndpointResult
    {
        if ($this->getLocationIds() !== null) {
            try {
                $rows = $this->getHolidayService()->createHolidayGroup(
                    ...$this->getGroupFields(),
                    locationIds: $this->getLocationIds()
                );
            } catch (HolidayGroupException $e) {
                throw $this->getInvalidParamException(self::PARAMETER_DATE, $e->getReason());
            }
            return new EndpointResourceResult(HolidayGroupModel::class, $this->toGroup($rows));
        }

        $holiday = new Holiday();
        $this->setHolidayParams($holiday);
        $this->validateHoliday($holiday);
        $this->getHolidayService()->saveHoliday($holiday);
        return new EndpointResourceResult(HolidayModel::class, $holiday);
    }

    /**
     * @return array{name: string, date: \DateTime, recurring: bool, length: int}
     */
    private function getGroupFields(): array
    {
        $body = RequestParams::PARAM_TYPE_BODY;
        return [
            'name' => $this->getRequestParams()->getString($body, self::PARAMETER_NAME),
            'date' => $this->getRequestParams()->getDateTime($body, self::PARAMETER_DATE),
            'recurring' => $this->getRequestParams()->getBoolean($body, self::PARAMETER_RECURRING),
            'length' => $this->getRequestParams()->getInt($body, self::PARAMETER_LENGTH),
        ];
    }

    /**
     * @return int[]|null null when not given (single-row path)
     */
    private function getLocationIds(): ?array
    {
        return $this->getRequestParams()->getArrayOrNull(RequestParams::PARAM_TYPE_BODY, self::PARAMETER_LOCATION_IDS);
    }

    /**
     * @param Holiday $holiday
     */
    private function validateHoliday(Holiday $holiday): void
    {
        $reason = $this->getHolidayService()->validateHoliday($holiday);
        if ($reason !== null) {
            throw $this->getInvalidParamException(self::PARAMETER_DATE, $reason);
        }
    }

    /**
     * @param Holiday $holiday
     * @param bool $isCreate
     */
    private function setHolidayParams(Holiday $holiday, bool $isCreate = true): void
    {
        if ($isCreate || $this->getRequestParams()->has(RequestParams::PARAM_TYPE_BODY, self::PARAMETER_LOCATION_ID)) {
            $holiday->getDecorator()->setLocationById(
                $this->getRequestParams()->getIntOrNull(RequestParams::PARAM_TYPE_BODY, self::PARAMETER_LOCATION_ID)
            );
        }
        $holiday->setName(
            $this->getRequestParams()->getString(RequestParams::PARAM_TYPE_BODY, self::PARAMETER_NAME)
        );
        $holiday->setDate($this->getRequestParams()->getDateTime(RequestParams::PARAM_TYPE_BODY, self::PARAMETER_DATE));
        $holiday->setRecurring(
            $this->getRequestParams()->getBoolean(RequestParams::PARAM_TYPE_BODY, self::PARAMETER_RECURRING)
        );
        $holiday->setLength($this->getRequestParams()->getInt(RequestParams::PARAM_TYPE_BODY, self::PARAMETER_LENGTH));
    }

    /**
     * @inheritDoc
     */
    public function getValidationRuleForCreate(): ParamRuleCollection
    {
        return $this->getCommonBodyParamRuleCollection();
    }

    /**
     * @return ParamRuleCollection
     */
    private function getCommonBodyParamRuleCollection(): ParamRuleCollection
    {
        return new ParamRuleCollection(
            $this->getValidationDecorator()->notRequiredParamRule(
                new ParamRule(self::PARAMETER_LOCATION_ID, new Rule(Rules::ENTITY_ID_EXISTS, [Location::class]))
            ),
            $this->getValidationDecorator()->notRequiredParamRule(
                // only null is "not given": an empty list means org-wide
                new ParamRule(
                    self::PARAMETER_LOCATION_IDS,
                    new Rule(Rules::INT_ARRAY),
                    new Rule(Rules::EACH, [new AllOf(new Rule(Rules::ENTITY_ID_EXISTS, [Location::class]))])
                ),
                true
            ),
            $this->getValidationDecorator()->requiredParamRule(
                new ParamRule(
                    self::PARAMETER_NAME,
                    new Rule(Rules::LENGTH, [null, self::PARAM_RULE_NAME_MAX_LENGTH])
                )
            ),
            new ParamRule(
                self::PARAMETER_DATE,
                new Rule(Rules::API_DATE)
            ),
            new ParamRule(
                self::PARAMETER_RECURRING,
                new Rule(Rules::BOOL_TYPE)
            ),
            new ParamRule(
                self::PARAMETER_LENGTH,
                new Rule(Rules::IN, [array_keys(Holiday::HOLIDAY_LENGTH_MAP)])
            ),
        );
    }

    /**
     * @OA\Put(
     *     path="/api/v2/leave/holidays/{id}",
     *     tags={"Leave/Holiday"},
     *     summary="Update a Holiday",
     *     operationId="Update a Holiday",
     *     @OA\PathParameter(
     *         name="id",
     *         @OA\Schema(type="integer")
     *     ),
     *     @OA\RequestBody(
     *         @OA\JsonContent(
     *             type="object",
     *             @OA\Property(property="date", type="string", format="date"),
     *             @OA\Property(
     *                 property="length",
     *                 type="integer",
     *                 enum={ 0, 4},
     *                 description="0 - working day, 4 - half day"
     *             ),
     *             @OA\Property(property="name", type="string"),
     *             @OA\Property(
     *                 property="locationId",
     *                 type="integer",
     *                 nullable=true,
     *                 description="Location id; null/absent on create = organization-wide. On update, absent = unchanged, null = organization-wide"
     *             ),
     *             @OA\Property(
     *                 property="locationIds",
     *                 type="array",
     *                 @OA\Items(type="integer"),
     *                 description="Updates the whole group of {id} to these locations; absent = only the {id} row is updated"
     *             ),
     *             @OA\Property(
     *                 property="ids",
     *                 type="array",
     *                 @OA\Items(type="integer"),
     *                 description="With locationIds: the group ids the client loaded (must include {id}); ids outside the stored group are ignored"
     *             ),
     *             @OA\Property(property="recurring", type="boolean"),
     *         )
     *     ),
     *     @OA\Response(response="200",
     *         description="Success",
     *         @OA\JsonContent(
     *             @OA\Property(
     *                 property="data",
     *                 description="Leave-HolidayGroupModel when locationIds is sent (id = lowest surviving id)",
     *                 oneOf={
     *                     @OA\Schema(ref="#/components/schemas/Leave-HolidayModel"),
     *                     @OA\Schema(ref="#/components/schemas/Leave-HolidayGroupModel")
     *                 }
     *             ),
     *             @OA\Property(property="meta", type="object")
     *         )
     *     ),
     *     @OA\Response(response="404", ref="#/components/responses/RecordNotFound")
     * )
     *
     * @inheritDoc
     */
    public function update(): EndpointResult
    {
        $id = $this->getRequestParams()->getInt(RequestParams::PARAM_TYPE_ATTRIBUTE, CommonParams::PARAMETER_ID);
        $holiday = $this->getHolidayService()->getHolidayDao()->getHolidayById($id);
        $this->throwRecordNotFoundExceptionIfNotExist($holiday, Holiday::class);
        if ($this->getLocationIds() !== null) {
            return $this->updateGroup($holiday);
        }

        $this->setHolidayParams($holiday, false);
        $this->validateHoliday($holiday);
        $this->getHolidayService()->saveHoliday($holiday);
        return new EndpointResourceResult(HolidayModel::class, $holiday);
    }

    /**
     * @param Holiday $holiday the {id} row
     * @return EndpointResult
     */
    private function updateGroup(Holiday $holiday): EndpointResult
    {
        $loadedIds = $this->getRequestParams()->getArrayOrNull(RequestParams::PARAM_TYPE_BODY, CommonParams::PARAMETER_IDS);
        if ($loadedIds !== null && !in_array($holiday->getId(), $loadedIds)) {
            throw $this->getInvalidParamException(CommonParams::PARAMETER_IDS, 'Must include the holiday id');
        }
        try {
            $rows = $this->getHolidayService()->updateHolidayGroup(
                $holiday,
                ...$this->getGroupFields(),
                locationIds: $this->getLocationIds(),
                loadedIds: $loadedIds
            );
        } catch (HolidayGroupException $e) {
            throw $this->getInvalidParamException(self::PARAMETER_DATE, $e->getReason());
        }
        return new EndpointResourceResult(HolidayGroupModel::class, $this->toGroup($rows));
    }

    /**
     * @inheritDoc
     */
    public function getValidationRuleForUpdate(): ParamRuleCollection
    {
        $paramRules = $this->getCommonBodyParamRuleCollection();
        $paramRules->addParamValidation($this->getIdParamRule());
        $paramRules->addParamValidation(
            $this->getValidationDecorator()->notRequiredParamRule(
                new ParamRule(CommonParams::PARAMETER_IDS, new Rule(Rules::INT_ARRAY)),
                true
            )
        );
        return $paramRules;
    }

    /**
     * @OA\Delete(
     *     path="/api/v2/leave/holidays",
     *     tags={"Leave/Holiday"},
     *     summary="Delete Holidays",
     *     operationId="delete-holidays",
     *     @OA\RequestBody(ref="#/components/requestBodies/DeleteRequestBody"),
     *     @OA\Response(response="200", ref="#/components/responses/DeleteResponse"),
     *     @OA\Response(response="404", ref="#/components/responses/RecordNotFound")
     * )
     *
     * @inheritDoc
     * @throws Exception
     */
    public function delete(): EndpointResourceResult
    {
        $ids = $this->getHolidayService()->getHolidayDao()->getExistingHolidayIds(
            $this->getRequestParams()->getArray(RequestParams::PARAM_TYPE_BODY, CommonParams::PARAMETER_IDS)
        );
        $this->throwRecordNotFoundExceptionIfEmptyIds($ids);
        $this->getHolidayService()->deleteHolidays($ids);
        return new EndpointResourceResult(ArrayModel::class, $ids);
    }

    /**
     * @inheritDoc
     */
    public function getValidationRuleForDelete(): ParamRuleCollection
    {
        return new ParamRuleCollection(
            new ParamRule(
                CommonParams::PARAMETER_IDS,
                new Rule(Rules::INT_ARRAY)
            )
        );
    }
}
