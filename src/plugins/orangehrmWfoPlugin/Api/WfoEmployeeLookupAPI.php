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
use OrangeHRM\Core\Api\V2\ParameterBag;
use OrangeHRM\Core\Api\V2\RequestParams;
use OrangeHRM\Core\Api\V2\Validator\ParamRule;
use OrangeHRM\Core\Api\V2\Validator\ParamRuleCollection;
use OrangeHRM\Core\Api\V2\Validator\Rule;
use OrangeHRM\Core\Api\V2\Validator\Rules;
use OrangeHRM\Entity\Employee;
use OrangeHRM\Pim\Dto\EmployeeSearchFilterParams;
use OrangeHRM\Pim\Traits\Service\EmployeeServiceTrait;
use OrangeHRM\Wfo\Api\Model\WfoEmployeeLookupModel;
use OrangeHRM\Wfo\Dao\WfoLookupDao;

/**
 * Fork patch (WFO)
 * Current employees for the WFO pickers, whatever the caller's PIM access. WfoHr, WfoViewer and Admin read (data
 * group apiv2_wfo_employees). The filters are the ones AssignmentService::assignBulk applies, so a count here is the
 * number of employees a bulk assignment with the same filters reaches.
 */
class WfoEmployeeLookupAPI extends Endpoint implements CollectionEndpoint
{
    use EmployeeServiceTrait;

    public const FILTER_NAME_OR_ID = 'nameOrId';
    public const FILTER_SUBUNIT_IDS = 'subunitIds';
    public const FILTER_JOB_TITLE_IDS = 'jobTitleIds';
    public const FILTER_EMP_STATUS_IDS = 'empStatusIds';
    public const FILTER_LOCATION_IDS = 'locationIds';
    public const LIST_FILTERS = [
        self::FILTER_SUBUNIT_IDS,
        self::FILTER_JOB_TITLE_IDS,
        self::FILTER_EMP_STATUS_IDS,
        self::FILTER_LOCATION_IDS,
    ];
    public const FILTER_WITH_USER_ONLY = 'withUserOnly';

    public const PARAM_RULE_NAME_OR_ID_MAX_LENGTH = 100;
    public const ALLOWED_SORT_FIELDS = [
        'employee.lastName',
        'employee.firstName',
        'employee.employeeId',
        'employee.empNumber',
    ];

    private ?WfoLookupDao $wfoLookupDao = null;

    public function getWfoLookupDao(): WfoLookupDao
    {
        return $this->wfoLookupDao ??= new WfoLookupDao();
    }

    /**
     * @OA\Get(
     *     path="/api/v2/wfo/employees",
     *     tags={"WFO/Lookups"},
     *     summary="List current employees (WFO pickers)",
     *     operationId="list-wfo-employees",
     *     @OA\Parameter(name="nameOrId", in="query", required=false, @OA\Schema(type="string")),
     *     @OA\Parameter(
     *         name="subunitIds[]",
     *         in="query",
     *         required=false,
     *         @OA\Schema(type="array", @OA\Items(type="integer"))
     *     ),
     *     @OA\Parameter(
     *         name="jobTitleIds[]",
     *         in="query",
     *         required=false,
     *         @OA\Schema(type="array", @OA\Items(type="integer"))
     *     ),
     *     @OA\Parameter(
     *         name="empStatusIds[]",
     *         in="query",
     *         required=false,
     *         @OA\Schema(type="array", @OA\Items(type="integer"))
     *     ),
     *     @OA\Parameter(
     *         name="locationIds[]",
     *         in="query",
     *         required=false,
     *         @OA\Schema(type="array", @OA\Items(type="integer"))
     *     ),
     *     @OA\Parameter(
     *         name="withUserOnly",
     *         in="query",
     *         required=false,
     *         description="Only employees with a user that can hold a WFO role",
     *         @OA\Schema(type="boolean")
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
     *                 @OA\Items(ref="#/components/schemas/Wfo-EmployeeLookupModel")
     *             ),
     *             @OA\Property(property="meta", type="object", @OA\Property(property="total", type="integer"))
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
        $filterParams = new EmployeeSearchFilterParams();
        $this->setSortingAndPaginationParams($filterParams);
        $filterParams->setIncludeEmployees(EmployeeSearchFilterParams::INCLUDE_EMPLOYEES_ONLY_CURRENT);
        $filterParams->setNameOrId($params->getStringOrNull($query, self::FILTER_NAME_OR_ID));
        $empNumbers = null;
        $listFilters = [];
        foreach (self::LIST_FILTERS as $name) {
            $ids = $params->getArrayOrNull($query, $name);
            if (!empty($ids)) {
                $listFilters[$name] = array_map('intval', $ids);
            }
        }
        if ($listFilters !== []) {
            $empNumbers = $this->getWfoLookupDao()->getCurrentEmpNumbersMatching($listFilters);
        }
        if ($params->getBoolean($query, self::FILTER_WITH_USER_ONLY)) {
            $withUser = array_keys($this->getWfoLookupDao()->getUserIdsByEmpNumber());
            $empNumbers = $empNumbers === null ? $withUser : array_values(array_intersect($empNumbers, $withUser));
        }
        if ($empNumbers !== null) {
            // [0]: no employee has that number, so an empty match finds nobody instead of everybody
            $filterParams->setEmployeeNumbers($empNumbers ?: [0]);
        }

        $employees = $this->getEmployeeService()->getEmployeeList($filterParams);
        $userIds = $this->getWfoLookupDao()->getUserIdsByEmpNumber(
            array_map(fn (Employee $employee) => $employee->getEmpNumber(), $employees)
        );
        $rows = array_map(
            fn (Employee $employee) => [
                'empNumber' => $employee->getEmpNumber(),
                'name' => $employee->getDecorator()->getFirstAndLastNames(),
                'employeeId' => $employee->getEmployeeId(),
                'userId' => $userIds[$employee->getEmpNumber()] ?? null,
            ],
            $employees
        );
        return new EndpointCollectionResult(
            WfoEmployeeLookupModel::class,
            $rows,
            new ParameterBag([
                CommonParams::PARAMETER_TOTAL => $this->getEmployeeService()->getEmployeeCount($filterParams),
            ])
        );
    }

    /**
     * @inheritDoc
     */
    public function getValidationRuleForGetAll(): ParamRuleCollection
    {
        $decorator = $this->getValidationDecorator();
        $listRules = array_map(
            fn (string $name) => $decorator->notRequiredParamRule(
                new ParamRule(
                    $name,
                    new Rule(Rules::ARRAY_TYPE),
                    new Rule(Rules::EACH, [new Rules\Composite\AllOf(new Rule(Rules::POSITIVE))])
                )
            ),
            self::LIST_FILTERS
        );
        return new ParamRuleCollection(
            $decorator->notRequiredParamRule(
                new ParamRule(
                    self::FILTER_NAME_OR_ID,
                    new Rule(Rules::STRING_TYPE),
                    new Rule(Rules::LENGTH, [null, self::PARAM_RULE_NAME_OR_ID_MAX_LENGTH])
                )
            ),
            // Not BOOL_VAL: it also accepts a missing value, and notRequiredParamRule needs exactly one rule to pass
            $decorator->notRequiredParamRule(
                new ParamRule(self::FILTER_WITH_USER_ONLY, new Rule(Rules::IN, [['true', 'false', '1', '0']]))
            ),
            ...$listRules,
            ...$this->getSortingAndPaginationParamsRules(self::ALLOWED_SORT_FIELDS)
        );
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
