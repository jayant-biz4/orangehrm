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
use OrangeHRM\Core\Api\V2\CrudEndpoint;
use OrangeHRM\Core\Api\V2\Endpoint;
use OrangeHRM\Core\Api\V2\EndpointCollectionResult;
use OrangeHRM\Core\Api\V2\EndpointResourceResult;
use OrangeHRM\Core\Api\V2\EndpointResult;
use OrangeHRM\Core\Api\V2\ParameterBag;
use OrangeHRM\Core\Api\V2\RequestParams;
use OrangeHRM\Core\Api\V2\Validator\ParamRule;
use OrangeHRM\Core\Api\V2\Validator\ParamRuleCollection;
use OrangeHRM\Core\Api\V2\Validator\Rule;
use OrangeHRM\Core\Api\V2\Validator\Rules;
use OrangeHRM\Entity\WfoBulkAssignment;
use OrangeHRM\Entity\WfoBulkAssignmentSkip;
use OrangeHRM\Entity\WfoHistory;
use OrangeHRM\Wfo\Api\Model\WfoBulkAssignmentModel;
use OrangeHRM\Wfo\Dto\WfoBulkAssignmentSearchFilterParams;
use OrangeHRM\Wfo\Traits\Service\AssignmentServiceTrait;

/**
 * Fork patch (WFO)
 * Bulk assign runs, read only (a run is made by POST /api/v2/wfo/assignments with filters). WfoHr only.
 */
class WfoBulkAssignmentAPI extends Endpoint implements CrudEndpoint
{
    use AssignmentServiceTrait;

    /**
     * @OA\Get(
     *     path="/api/v2/wfo/bulk-assignments",
     *     tags={"WFO/Assignments"},
     *     summary="List bulk assign runs, newest first",
     *     operationId="list-wfo-bulk-assignments",
     *     @OA\Parameter(ref="#/components/parameters/limit"),
     *     @OA\Parameter(ref="#/components/parameters/offset"),
     *     @OA\Response(
     *         response="200",
     *         description="Success",
     *         @OA\JsonContent(
     *             @OA\Property(
     *                 property="data",
     *                 type="array",
     *                 @OA\Items(ref="#/components/schemas/Wfo-BulkAssignmentModel")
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
        $filterParams = new WfoBulkAssignmentSearchFilterParams();
        $this->setSortingAndPaginationParams($filterParams);
        $dao = $this->getAssignmentService()->getWfoBulkAssignmentDao();
        return new EndpointCollectionResult(
            WfoBulkAssignmentModel::class,
            $dao->getBulkAssignments($filterParams),
            new ParameterBag([CommonParams::PARAMETER_TOTAL => $dao->getBulkAssignmentCount()])
        );
    }

    public function getValidationRuleForGetAll(): ParamRuleCollection
    {
        return new ParamRuleCollection(...$this->getSortingAndPaginationParamsRules([], true));
    }

    /**
     * @OA\Get(
     *     path="/api/v2/wfo/bulk-assignments/{id}",
     *     tags={"WFO/Assignments"},
     *     summary="A bulk assign run with the employees it assigned and skipped, by name",
     *     operationId="get-wfo-bulk-assignment",
     *     @OA\PathParameter(name="id", @OA\Schema(type="integer")),
     *     @OA\Response(
     *         response="200",
     *         description="Success",
     *         @OA\JsonContent(
     *             @OA\Property(property="data", ref="#/components/schemas/Wfo-BulkAssignmentModel"),
     *             @OA\Property(
     *                 property="meta",
     *                 type="object",
     *                 @OA\Property(
     *                     property="assigned",
     *                     type="array",
     *                     @OA\Items(
     *                         @OA\Property(property="empNumber", type="integer"),
     *                         @OA\Property(property="name", type="string"),
     *                         @OA\Property(property="employeeId", type="string", nullable=true)
     *                     )
     *                 ),
     *                 @OA\Property(
     *                     property="skipped",
     *                     type="array",
     *                     @OA\Items(
     *                         @OA\Property(property="empNumber", type="integer"),
     *                         @OA\Property(property="name", type="string"),
     *                         @OA\Property(property="employeeId", type="string", nullable=true),
     *                         @OA\Property(property="reason", type="string")
     *                     )
     *                 )
     *             )
     *         )
     *     ),
     *     @OA\Response(response="404", ref="#/components/responses/RecordNotFound")
     * )
     *
     * @inheritDoc
     */
    public function getOne(): EndpointResourceResult
    {
        $id = $this->getRequestParams()->getInt(RequestParams::PARAM_TYPE_ATTRIBUTE, CommonParams::PARAMETER_ID);
        $dao = $this->getAssignmentService()->getWfoBulkAssignmentDao();
        $run = $dao->getBulkAssignment($id);
        $this->throwRecordNotFoundExceptionIfNotExist($run, WfoBulkAssignment::class);

        $assigned = array_map(fn (WfoHistory $history) => [
            'empNumber' => $history->getEmployee()->getEmpNumber(),
            'name' => $history->getEmployee()->getDecorator()->getFirstAndLastNames(),
            'employeeId' => $history->getEmployee()->getEmployeeId(),
        ], $dao->getHistoryOfRun($id));
        $skipped = array_map(fn (WfoBulkAssignmentSkip $skip) => [
            'empNumber' => $skip->getEmployee()->getEmpNumber(),
            'name' => $skip->getEmployee()->getDecorator()->getFirstAndLastNames(),
            'employeeId' => $skip->getEmployee()->getEmployeeId(),
            'reason' => $skip->getReason(),
        ], $dao->getSkipsOfRun($id));

        return new EndpointResourceResult(
            WfoBulkAssignmentModel::class,
            $run,
            new ParameterBag(['assigned' => $assigned, 'skipped' => $skipped])
        );
    }

    public function getValidationRuleForGetOne(): ParamRuleCollection
    {
        return new ParamRuleCollection(new ParamRule(CommonParams::PARAMETER_ID, new Rule(Rules::POSITIVE)));
    }

    public function create(): EndpointResult
    {
        throw $this->getNotImplementedException();
    }

    public function getValidationRuleForCreate(): ParamRuleCollection
    {
        throw $this->getNotImplementedException();
    }

    public function update(): EndpointResult
    {
        throw $this->getNotImplementedException();
    }

    public function getValidationRuleForUpdate(): ParamRuleCollection
    {
        throw $this->getNotImplementedException();
    }

    public function delete(): EndpointResult
    {
        throw $this->getNotImplementedException();
    }

    public function getValidationRuleForDelete(): ParamRuleCollection
    {
        throw $this->getNotImplementedException();
    }
}
