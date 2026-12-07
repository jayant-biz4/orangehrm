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
use OrangeHRM\Core\Traits\Auth\AuthUserTrait;
use OrangeHRM\Entity\Location;
use OrangeHRM\Entity\OptionalHoliday;
use OrangeHRM\Leave\Api\Model\OptionalHolidayModel;
use OrangeHRM\Leave\Dto\HolidaySearchFilterParams;
use OrangeHRM\Leave\Dto\OptionalHolidaySearchFilterParams;
use OrangeHRM\Leave\Traits\Service\HolidayServiceTrait;
use OrangeHRM\Leave\Traits\Service\OptionalHolidayServiceTrait;

/**
 * Fork patch (leave policy), see docs/fork-leave-policy.md
 */
class OptionalHolidayAPI extends Endpoint implements CrudEndpoint
{
    use OptionalHolidayServiceTrait;
    use HolidayServiceTrait;
    use AuthUserTrait;

    public const PARAMETER_NAME = 'name';
    public const PARAMETER_DATE = 'date';
    public const PARAMETER_LOCATION_ID = 'locationId';

    public const FILTER_FROM_DATE = 'fromDate';
    public const FILTER_TO_DATE = 'toDate';
    public const FILTER_LOCATION_ID = 'locationId';
    public const FILTER_ORG_WIDE_ONLY = 'orgWideOnly';
    public const FILTER_INCLUDE_ORG_WIDE = 'includeOrgWide';
    public const FILTER_CURRENT_EMPLOYEE = 'currentEmployee';

    public const PARAM_RULE_NAME_MAX_LENGTH = 200;

    /**
     * @OA\Get(
     *     path="/api/v2/leave/optional-holidays/{id}",
     *     tags={"Leave/Optional Holiday"},
     *     summary="Get an Optional Holiday",
     *     operationId="get-an-optional-holiday",
     *     @OA\PathParameter(
     *         name="id",
     *         @OA\Schema(type="integer")
     *     ),
     *     @OA\Response(
     *         response="200",
     *         description="Success",
     *         @OA\JsonContent(
     *             @OA\Property(property="data", ref="#/components/schemas/Leave-OptionalHolidayModel"),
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
        $optionalHoliday = $this->getOptionalHolidayService()->getOptionalHolidayDao()
            ->getOptionalHolidayById($this->getIdFromUrlAttributes());
        $this->throwRecordNotFoundExceptionIfNotExist($optionalHoliday, OptionalHoliday::class);
        return new EndpointResourceResult(OptionalHolidayModel::class, $optionalHoliday);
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
     *     path="/api/v2/leave/optional-holidays",
     *     tags={"Leave/Optional Holiday"},
     *     summary="List Optional Holidays",
     *     operationId="list-optional-holidays",
     *     @OA\Parameter(name="fromDate", in="query", required=false, @OA\Schema(type="string", format="date")),
     *     @OA\Parameter(name="toDate", in="query", required=false, @OA\Schema(type="string", format="date")),
     *     @OA\Parameter(
     *         name="locationId",
     *         in="query",
     *         required=false,
     *         description="Only optional holidays of this location",
     *         @OA\Schema(type="integer")
     *     ),
     *     @OA\Parameter(
     *         name="orgWideOnly",
     *         in="query",
     *         required=false,
     *         description="Only organization-wide optional holidays",
     *         @OA\Schema(type="boolean")
     *     ),
     *     @OA\Parameter(
     *         name="includeOrgWide",
     *         in="query",
     *         required=false,
     *         description="With locationId: also include organization-wide optional holidays",
     *         @OA\Schema(type="boolean")
     *     ),
     *     @OA\Parameter(
     *         name="currentEmployee",
     *         in="query",
     *         required=false,
     *         description="Optional holidays effective for the logged-in employee",
     *         @OA\Schema(type="boolean")
     *     ),
     *     @OA\Parameter(
     *         name="sortField",
     *         in="query",
     *         required=false,
     *         @OA\Schema(type="string", enum=OptionalHolidaySearchFilterParams::ALLOWED_SORT_FIELDS)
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
     *                 type="array",
     *                 @OA\Items(ref="#/components/schemas/Leave-OptionalHolidayModel")
     *             ),
     *             @OA\Property(property="meta", type="object", @OA\Property(property="total", type="integer"))
     *         )
     *     )
     * )
     *
     * @inheritDoc
     */
    public function getAll(): EndpointResult
    {
        $filterParams = new OptionalHolidaySearchFilterParams();
        $this->setSortingAndPaginationParams($filterParams);
        $query = RequestParams::PARAM_TYPE_QUERY;
        $filterParams->setFromDate($this->getRequestParams()->getDateTimeOrNull($query, self::FILTER_FROM_DATE));
        $filterParams->setToDate($this->getRequestParams()->getDateTimeOrNull($query, self::FILTER_TO_DATE));
        $this->setLocationFilter($filterParams);

        $dao = $this->getOptionalHolidayService()->getOptionalHolidayDao();
        return new EndpointCollectionResult(
            OptionalHolidayModel::class,
            $dao->searchOptionalHolidays($filterParams),
            new ParameterBag([CommonParams::PARAMETER_TOTAL => $dao->getSearchOptionalHolidaysCount($filterParams)])
        );
    }

    /**
     * Precedence: currentEmployee > orgWideOnly > locationId (+ includeOrgWide)
     */
    private function setLocationFilter(OptionalHolidaySearchFilterParams $filterParams): void
    {
        $query = RequestParams::PARAM_TYPE_QUERY;
        if ($this->getRequestParams()->getBoolean($query, self::FILTER_CURRENT_EMPLOYEE)) {
            $locationId = $this->getHolidayService()->getLocationIdForUser($this->getAuthUser()->getEmpNumber());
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
            $this->getValidationDecorator()->notRequiredParamRule(
                new ParamRule(self::FILTER_FROM_DATE, new Rule(Rules::API_DATE))
            ),
            $this->getValidationDecorator()->notRequiredParamRule(
                new ParamRule(self::FILTER_TO_DATE, new Rule(Rules::API_DATE))
            ),
            $this->getValidationDecorator()->notRequiredParamRule(
                new ParamRule(self::FILTER_LOCATION_ID, new Rule(Rules::POSITIVE))
            ),
            new ParamRule(self::FILTER_ORG_WIDE_ONLY, new Rule(Rules::BOOL_VAL)),
            new ParamRule(self::FILTER_INCLUDE_ORG_WIDE, new Rule(Rules::BOOL_VAL)),
            new ParamRule(self::FILTER_CURRENT_EMPLOYEE, new Rule(Rules::BOOL_VAL)),
            ...$this->getSortingAndPaginationParamsRules(OptionalHolidaySearchFilterParams::ALLOWED_SORT_FIELDS)
        );
    }

    /**
     * @OA\Post(
     *     path="/api/v2/leave/optional-holidays",
     *     tags={"Leave/Optional Holiday"},
     *     summary="Create an Optional Holiday",
     *     operationId="create-an-optional-holiday",
     *     @OA\RequestBody(
     *         @OA\JsonContent(
     *             type="object",
     *             @OA\Property(
     *                 property="name",
     *                 type="string",
     *                 maxLength=OrangeHRM\Leave\Api\OptionalHolidayAPI::PARAM_RULE_NAME_MAX_LENGTH
     *             ),
     *             @OA\Property(property="date", type="string", format="date"),
     *             @OA\Property(
     *                 property="locationId",
     *                 type="integer",
     *                 nullable=true,
     *                 description="Location id; null/absent = organization-wide"
     *             ),
     *             required={"name", "date"}
     *         )
     *     ),
     *     @OA\Response(
     *         response="200",
     *         description="Success",
     *         @OA\JsonContent(
     *             @OA\Property(property="data", ref="#/components/schemas/Leave-OptionalHolidayModel"),
     *             @OA\Property(property="meta", type="object")
     *         )
     *     ),
     *     @OA\Response(response="422", ref="#/components/responses/InvalidParamResponse")
     * )
     *
     * @inheritDoc
     */
    public function create(): EndpointResult
    {
        $optionalHoliday = new OptionalHoliday();
        $this->setParams($optionalHoliday);
        $this->validate($optionalHoliday);
        $this->getOptionalHolidayService()->getOptionalHolidayDao()->saveOptionalHoliday($optionalHoliday);
        return new EndpointResourceResult(OptionalHolidayModel::class, $optionalHoliday);
    }

    /**
     * @inheritDoc
     */
    public function getValidationRuleForCreate(): ParamRuleCollection
    {
        return $this->getBodyParamRuleCollection();
    }

    /**
     * @OA\Put(
     *     path="/api/v2/leave/optional-holidays/{id}",
     *     tags={"Leave/Optional Holiday"},
     *     summary="Update an Optional Holiday",
     *     operationId="update-an-optional-holiday",
     *     @OA\PathParameter(
     *         name="id",
     *         @OA\Schema(type="integer")
     *     ),
     *     @OA\RequestBody(
     *         @OA\JsonContent(
     *             type="object",
     *             @OA\Property(property="name", type="string"),
     *             @OA\Property(property="date", type="string", format="date"),
     *             @OA\Property(
     *                 property="locationId",
     *                 type="integer",
     *                 nullable=true,
     *                 description="Location id; null/absent = organization-wide"
     *             ),
     *             required={"name", "date"}
     *         )
     *     ),
     *     @OA\Response(
     *         response="200",
     *         description="Success",
     *         @OA\JsonContent(
     *             @OA\Property(property="data", ref="#/components/schemas/Leave-OptionalHolidayModel"),
     *             @OA\Property(property="meta", type="object")
     *         )
     *     ),
     *     @OA\Response(response="404", ref="#/components/responses/RecordNotFound"),
     *     @OA\Response(response="422", ref="#/components/responses/InvalidParamResponse")
     * )
     *
     * @inheritDoc
     */
    public function update(): EndpointResult
    {
        $optionalHoliday = $this->getOptionalHolidayService()->getOptionalHolidayDao()
            ->getOptionalHolidayById($this->getIdFromUrlAttributes());
        $this->throwRecordNotFoundExceptionIfNotExist($optionalHoliday, OptionalHoliday::class);
        $this->setParams($optionalHoliday);
        $this->validate($optionalHoliday);
        $this->getOptionalHolidayService()->getOptionalHolidayDao()->saveOptionalHoliday($optionalHoliday);
        return new EndpointResourceResult(OptionalHolidayModel::class, $optionalHoliday);
    }

    /**
     * @inheritDoc
     */
    public function getValidationRuleForUpdate(): ParamRuleCollection
    {
        $paramRules = $this->getBodyParamRuleCollection();
        $paramRules->addParamValidation($this->getIdParamRule());
        return $paramRules;
    }

    /**
     * @OA\Delete(
     *     path="/api/v2/leave/optional-holidays",
     *     tags={"Leave/Optional Holiday"},
     *     summary="Delete Optional Holidays",
     *     operationId="delete-optional-holidays",
     *     @OA\RequestBody(ref="#/components/requestBodies/DeleteRequestBody"),
     *     @OA\Response(response="200", ref="#/components/responses/DeleteResponse"),
     *     @OA\Response(response="404", ref="#/components/responses/RecordNotFound")
     * )
     *
     * @inheritDoc
     */
    public function delete(): EndpointResult
    {
        $dao = $this->getOptionalHolidayService()->getOptionalHolidayDao();
        $ids = $dao->getExistingOptionalHolidayIds(
            $this->getRequestParams()->getArray(RequestParams::PARAM_TYPE_BODY, CommonParams::PARAMETER_IDS)
        );
        $this->throwRecordNotFoundExceptionIfEmptyIds($ids);
        $dao->deleteOptionalHolidays($ids);
        return new EndpointResourceResult(ArrayModel::class, $ids);
    }

    /**
     * @inheritDoc
     */
    public function getValidationRuleForDelete(): ParamRuleCollection
    {
        return new ParamRuleCollection(new ParamRule(CommonParams::PARAMETER_IDS, new Rule(Rules::INT_ARRAY)));
    }

    private function getIdFromUrlAttributes(): int
    {
        return $this->getRequestParams()->getInt(RequestParams::PARAM_TYPE_ATTRIBUTE, CommonParams::PARAMETER_ID);
    }

    private function getIdParamRule(): ParamRule
    {
        return new ParamRule(CommonParams::PARAMETER_ID, new Rule(Rules::POSITIVE));
    }

    private function setParams(OptionalHoliday $optionalHoliday): void
    {
        $body = RequestParams::PARAM_TYPE_BODY;
        $optionalHoliday->setName($this->getRequestParams()->getString($body, self::PARAMETER_NAME));
        $optionalHoliday->setDate($this->getRequestParams()->getDateTime($body, self::PARAMETER_DATE));
        $optionalHoliday->getDecorator()->setLocationById(
            $this->getRequestParams()->getIntOrNull($body, self::PARAMETER_LOCATION_ID)
        );
    }

    private function validate(OptionalHoliday $optionalHoliday): void
    {
        $reason = $this->getOptionalHolidayService()->validateOptionalHoliday($optionalHoliday);
        if ($reason !== null) {
            throw $this->getInvalidParamException(self::PARAMETER_DATE, $reason);
        }
    }

    private function getBodyParamRuleCollection(): ParamRuleCollection
    {
        return new ParamRuleCollection(
            $this->getValidationDecorator()->notRequiredParamRule(
                new ParamRule(self::PARAMETER_LOCATION_ID, new Rule(Rules::ENTITY_ID_EXISTS, [Location::class]))
            ),
            $this->getValidationDecorator()->requiredParamRule(
                new ParamRule(self::PARAMETER_NAME, new Rule(Rules::LENGTH, [null, self::PARAM_RULE_NAME_MAX_LENGTH]))
            ),
            new ParamRule(self::PARAMETER_DATE, new Rule(Rules::API_DATE)),
        );
    }
}
