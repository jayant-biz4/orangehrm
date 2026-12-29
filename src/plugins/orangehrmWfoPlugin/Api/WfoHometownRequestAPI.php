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
use OrangeHRM\Core\Api\V2\CrudEndpoint;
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
use OrangeHRM\Entity\WfoHometownRequest;
use OrangeHRM\Wfo\Api\Model\WfoHometownRequestListModel;
use OrangeHRM\Wfo\Api\Model\WfoHometownRequestModel;
use OrangeHRM\Wfo\Api\Traits\WfoHometownScopeTrait;
use OrangeHRM\Wfo\Dto\WfoHometownSearchFilterParams;
use OrangeHRM\Wfo\Service\HometownService;

/**
 * Fork patch (WFO)
 * Home-town requests (data group apiv2_wfo_hometown_requests): WfoHr records, decides, ends early and cancels,
 * never on their own record (403); WfoViewer reads all; a Supervisor reads their direct reportees' only
 * (WfoHometownScopeTrait; others are not found).
 * Bodies: POST {empNumber, fromDate, toDate, homeTown, reason, consulted?} records an approved period;
 * PUT {action: APPROVE, fromDate?, toDate?, comment?, consulted?} | {action: REJECT, comment} |
 * {action: SEND_BACK, note, consulted?} | {action: END, toDate, comment?} | {action: CANCEL, reason?}; APPROVE, REJECT,
 * SEND_BACK and POST also take managerComments? (what the PM and/or DM said). A request whose status doesn't allow the action: 403.
 */
class WfoHometownRequestAPI extends Endpoint implements CrudEndpoint
{
    use WfoHometownScopeTrait;

    public const PARAMETER_EMP_NUMBER = 'empNumber';
    public const PARAMETER_STATUS = 'status';
    public const PARAMETER_FROM_DATE = 'fromDate';
    public const PARAMETER_TO_DATE = 'toDate';
    public const PARAMETER_LOCATION_ID = 'locationId';
    public const PARAMETER_PENDING_FIRST = 'pendingFirst';
    public const PARAMETER_HOME_TOWN = 'homeTown';
    public const PARAMETER_REASON = 'reason';
    public const PARAMETER_CONSULTED = 'consulted';
    public const PARAMETER_ACTION = 'action';
    public const PARAMETER_COMMENT = 'comment';
    public const PARAMETER_NOTE = 'note';
    public const PARAMETER_MANAGER_COMMENTS = 'managerComments';

    public const ACTION_APPROVE = 'APPROVE';
    public const ACTION_REJECT = 'REJECT';
    public const ACTION_END = 'END';
    public const ACTION_CANCEL = 'CANCEL';
    public const ACTION_SEND_BACK = 'SEND_BACK';
    public const ACTIONS = [
        self::ACTION_APPROVE,
        self::ACTION_REJECT,
        self::ACTION_SEND_BACK,
        self::ACTION_END,
        self::ACTION_CANCEL,
    ];

    public const STATUSES = [
        WfoHometownRequest::STATUS_PENDING,
        WfoHometownRequest::STATUS_INFO_REQUESTED,
        WfoHometownRequest::STATUS_APPROVED,
        WfoHometownRequest::STATUS_REJECTED,
        WfoHometownRequest::STATUS_CANCELLED,
    ];

    /**
     * @OA\Get(
     *     path="/api/v2/wfo/hometown-requests",
     *     tags={"WFO/Home Town"},
     *     summary="List home-town requests, newest start date first",
     *     description="WfoHr and WfoViewer: all; a supervisor: their direct reportees' (not terminated) only.",
     *     operationId="list-wfo-hometown-requests",
     *     @OA\Parameter(name="empNumber", in="query", required=false, @OA\Schema(type="integer")),
     *     @OA\Parameter(
     *         name="status",
     *         in="query",
     *         required=false,
     *         @OA\Schema(type="string", enum={"PENDING", "INFO_REQUESTED", "APPROVED", "REJECTED", "CANCELLED"})
     *     ),
     *     @OA\Parameter(name="fromDate", in="query", required=false, @OA\Schema(type="string", format="date")),
     *     @OA\Parameter(name="toDate", in="query", required=false, @OA\Schema(type="string", format="date")),
     *     @OA\Parameter(name="locationId", in="query", required=false, @OA\Schema(type="integer")),
     *     @OA\Parameter(name="pendingFirst", in="query", required=false, @OA\Schema(type="boolean")),
     *     @OA\Parameter(name="sortOrder", in="query", required=false, @OA\Schema(ref="#/components/schemas/sortOrder")),
     *     @OA\Parameter(ref="#/components/parameters/limit"),
     *     @OA\Parameter(ref="#/components/parameters/offset"),
     *     @OA\Response(
     *         response="200",
     *         description="Success",
     *         @OA\JsonContent(
     *             @OA\Property(property="data", type="array", @OA\Items(ref="#/components/schemas/Wfo-HometownRequestModel")),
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
        $filterParams = new WfoHometownSearchFilterParams();
        $this->setSortingAndPaginationParams($filterParams);
        $filterParams->setEmpNumbers($this->getVisibleEmpNumbers());
        $filterParams->setEmpNumber($params->getIntOrNull($query, self::PARAMETER_EMP_NUMBER));
        $filterParams->setStatus($params->getStringOrNull($query, self::PARAMETER_STATUS));
        $filterParams->setFromDate($params->getDateTimeOrNull($query, self::PARAMETER_FROM_DATE));
        $filterParams->setToDate($params->getDateTimeOrNull($query, self::PARAMETER_TO_DATE));
        $filterParams->setLocationId($params->getIntOrNull($query, self::PARAMETER_LOCATION_ID));
        $filterParams->setPendingFirst($params->getBoolean($query, self::PARAMETER_PENDING_FIRST, false));
        $dao = $this->getHometownService()->getWfoHometownDao();
        return new EndpointCollectionResult(
            WfoHometownRequestListModel::class,
            $dao->getRequests($filterParams),
            new ParameterBag([CommonParams::PARAMETER_TOTAL => $dao->getRequestCount($filterParams)])
        );
    }

    public function getValidationRuleForGetAll(): ParamRuleCollection
    {
        $decorator = $this->getValidationDecorator();
        return new ParamRuleCollection(
            $decorator->notRequiredParamRule(new ParamRule(self::PARAMETER_EMP_NUMBER, new Rule(Rules::POSITIVE))),
            $decorator->notRequiredParamRule(
                new ParamRule(self::PARAMETER_STATUS, new Rule(Rules::IN, [self::STATUSES]))
            ),
            $decorator->notRequiredParamRule(new ParamRule(self::PARAMETER_FROM_DATE, new Rule(Rules::API_DATE))),
            $decorator->notRequiredParamRule(new ParamRule(self::PARAMETER_TO_DATE, new Rule(Rules::API_DATE))),
            $decorator->notRequiredParamRule(new ParamRule(self::PARAMETER_LOCATION_ID, new Rule(Rules::POSITIVE))),
            // Not BOOL_VAL: notRequiredParamRule needs exactly one rule to pass (as WfoExceptionAPI)
            $decorator->notRequiredParamRule(
                new ParamRule(self::PARAMETER_PENDING_FIRST, new Rule(Rules::IN, [['true', 'false', '1', '0']]))
            ),
            ...$this->getSortingAndPaginationParamsRules([], true)
        );
    }

    /**
     * @OA\Get(
     *     path="/api/v2/wfo/hometown-requests/{id}",
     *     tags={"WFO/Home Town"},
     *     summary="Get a home-town request",
     *     description="Outside the caller's scope (a supervisor's non-direct reportee): 404.",
     *     operationId="get-wfo-hometown-request",
     *     @OA\PathParameter(name="id", @OA\Schema(type="integer")),
     *     @OA\Response(
     *         response="200",
     *         description="Success",
     *         @OA\JsonContent(
     *             @OA\Property(property="data", ref="#/components/schemas/Wfo-HometownRequestModel"),
     *             @OA\Property(property="meta", type="object")
     *         )
     *     ),
     *     @OA\Response(response="404", ref="#/components/responses/RecordNotFound")
     * )
     *
     * @inheritDoc
     */
    public function getOne(): EndpointResourceResult
    {
        return new EndpointResourceResult(WfoHometownRequestModel::class, $this->getVisibleRequest($this->getId()));
    }

    public function getValidationRuleForGetOne(): ParamRuleCollection
    {
        return new ParamRuleCollection($this->getIdRule());
    }

    /**
     * @OA\Post(
     *     path="/api/v2/wfo/hometown-requests",
     *     tags={"WFO/Home Town"},
     *     summary="Record a home-town period for an employee (approved at once)",
     *     description="Cancels the employee's exceptions inside it and releases make-up dates inside it. Rules as in the spec (422 with the reason); your own record: 403.",
     *     operationId="record-wfo-hometown-request",
     *     @OA\RequestBody(
     *         @OA\JsonContent(
     *             type="object",
     *             required={"empNumber", "fromDate", "toDate", "homeTown", "reason"},
     *             @OA\Property(property="empNumber", type="integer"),
     *             @OA\Property(property="fromDate", type="string", format="date"),
     *             @OA\Property(property="toDate", type="string", format="date"),
     *             @OA\Property(property="homeTown", type="string", maxLength=100),
     *             @OA\Property(property="reason", type="string", maxLength=5000),
     *             @OA\Property(property="consulted", type="array", nullable=true, @OA\Items(type="integer")),
     *             @OA\Property(property="managerComments", type="string", maxLength=2000, nullable=true)
     *         )
     *     ),
     *     @OA\Response(
     *         response="200",
     *         description="Success",
     *         @OA\JsonContent(
     *             @OA\Property(property="data", ref="#/components/schemas/Wfo-HometownRequestModel"),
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
        $params = $this->getRequestParams();
        $request = $this->getHometownService()->record(
            $params->getInt($body, self::PARAMETER_EMP_NUMBER),
            [
                'fromDate' => $params->getString($body, self::PARAMETER_FROM_DATE),
                'toDate' => $params->getString($body, self::PARAMETER_TO_DATE),
                'homeTown' => $params->getString($body, self::PARAMETER_HOME_TOWN),
                'reason' => $params->getString($body, self::PARAMETER_REASON),
            ],
            $this->getConsulted(),
            $params->getStringOrNull($body, self::PARAMETER_MANAGER_COMMENTS, null, false)
        );
        return new EndpointResourceResult(WfoHometownRequestModel::class, $request);
    }

    public function getValidationRuleForCreate(): ParamRuleCollection
    {
        $decorator = $this->getValidationDecorator();
        return new ParamRuleCollection(
            $decorator->requiredParamRule(new ParamRule(self::PARAMETER_EMP_NUMBER, new Rule(Rules::POSITIVE))),
            $decorator->requiredParamRule(new ParamRule(self::PARAMETER_FROM_DATE, new Rule(Rules::API_DATE))),
            $decorator->requiredParamRule(new ParamRule(self::PARAMETER_TO_DATE, new Rule(Rules::API_DATE))),
            $decorator->requiredParamRule(
                new ParamRule(
                    self::PARAMETER_HOME_TOWN,
                    new Rule(Rules::STRING_TYPE),
                    new Rule(Rules::LENGTH, [null, HometownService::HOME_TOWN_MAX_LENGTH])
                )
            ),
            $decorator->requiredParamRule(
                new ParamRule(
                    self::PARAMETER_REASON,
                    new Rule(Rules::STRING_TYPE),
                    new Rule(Rules::LENGTH, [null, HometownService::REASON_MAX_LENGTH])
                )
            ),
            $this->getConsultedRule(),
            $this->getManagerCommentsRule(),
        );
    }

    /**
     * @OA\Put(
     *     path="/api/v2/wfo/hometown-requests/{id}",
     *     tags={"WFO/Home Town"},
     *     summary="Approve, reject, send back, end early or cancel a home-town request",
     *     description="APPROVE a pending one {fromDate?, toDate?} (inside the requested range), {comment?, consulted?}; REJECT a pending or sent-back one {comment} (required); SEND_BACK a pending one {note} (required, max 1000), {consulted?}, after which the applicant must resubmit (APPROVE is refused until then); APPROVE, REJECT and SEND_BACK also take {managerComments?} (max 2000); END an approved one {toDate} (from the day before the start, which cancels it, to before the current end), {comment?}; CANCEL a pending, sent-back or approved one {reason?}. A status that doesn't allow the action, or your own record: 403.",
     *     operationId="update-wfo-hometown-request",
     *     @OA\PathParameter(name="id", @OA\Schema(type="integer")),
     *     @OA\RequestBody(
     *         @OA\JsonContent(
     *             type="object",
     *             required={"action"},
     *             @OA\Property(property="action", type="string", enum={"APPROVE", "REJECT", "SEND_BACK", "END", "CANCEL"}),
     *             @OA\Property(property="note", type="string", maxLength=1000, description="The send-back note (SEND_BACK)"),
     *             @OA\Property(property="managerComments", type="string", maxLength=2000, nullable=true),
     *             @OA\Property(property="fromDate", type="string", format="date", nullable=true),
     *             @OA\Property(property="toDate", type="string", format="date", nullable=true),
     *             @OA\Property(property="comment", type="string", maxLength=1000, nullable=true),
     *             @OA\Property(property="reason", type="string", maxLength=1000, nullable=true, description="The cancel reason (CANCEL)"),
     *             @OA\Property(property="consulted", type="array", nullable=true, @OA\Items(type="integer"))
     *         )
     *     ),
     *     @OA\Response(
     *         response="200",
     *         description="Success",
     *         @OA\JsonContent(
     *             @OA\Property(property="data", ref="#/components/schemas/Wfo-HometownRequestModel"),
     *             @OA\Property(property="meta", type="object")
     *         )
     *     ),
     *     @OA\Response(response="403", ref="#/components/responses/ForbiddenResponse"),
     *     @OA\Response(response="404", ref="#/components/responses/RecordNotFound")
     * )
     *
     * @inheritDoc
     */
    public function update(): EndpointResourceResult
    {
        $body = RequestParams::PARAM_TYPE_BODY;
        $params = $this->getRequestParams();
        $service = $this->getHometownService();
        $id = $this->getVisibleRequest($this->getId())->getId();
        $comment = $params->getStringOrNull($body, self::PARAMETER_COMMENT);
        $action = $params->getString($body, self::PARAMETER_ACTION);
        if ($action === self::ACTION_END) {
            $request = $service->endEarly($id, $params->getString($body, self::PARAMETER_TO_DATE), $comment);
        } elseif ($action === self::ACTION_SEND_BACK) {
            $request = $service->sendBack(
                $id,
                $params->getString($body, self::PARAMETER_NOTE),
                $this->getConsulted(),
                $params->getStringOrNull($body, self::PARAMETER_MANAGER_COMMENTS, null, false)
            );
        } elseif ($action === self::ACTION_CANCEL) {
            $request = $service->cancel($id, $params->getStringOrNull($body, self::PARAMETER_REASON), true);
        } else {
            $request = $service->decide(
                $id,
                $action === self::ACTION_APPROVE
                    ? WfoHometownRequest::STATUS_APPROVED
                    : WfoHometownRequest::STATUS_REJECTED,
                $comment,
                $params->getStringOrNull($body, self::PARAMETER_FROM_DATE),
                $params->getStringOrNull($body, self::PARAMETER_TO_DATE),
                $this->getConsulted(),
                $params->getStringOrNull($body, self::PARAMETER_MANAGER_COMMENTS, null, false)
            );
        }
        return new EndpointResourceResult(WfoHometownRequestModel::class, $request);
    }

    public function getValidationRuleForUpdate(): ParamRuleCollection
    {
        $decorator = $this->getValidationDecorator();
        $action = $this->getRequestParams()->getStringOrNull(RequestParams::PARAM_TYPE_BODY, self::PARAMETER_ACTION);
        $end = $action === self::ACTION_END;
        $note = new ParamRule(
            self::PARAMETER_NOTE,
            new Rule(Rules::STRING_TYPE),
            new Rule(Rules::LENGTH, [null, HometownService::COMMENT_MAX_LENGTH])
        );
        $toDate = new ParamRule(self::PARAMETER_TO_DATE, new Rule(Rules::API_DATE));
        return new ParamRuleCollection(
            $this->getIdRule(),
            $decorator->requiredParamRule(
                new ParamRule(self::PARAMETER_ACTION, new Rule(Rules::IN, [self::ACTIONS]))
            ),
            $decorator->notRequiredParamRule(
                new ParamRule(self::PARAMETER_FROM_DATE, new Rule(Rules::API_DATE)),
                true
            ),
            // the new end date is required to end early
            $end ? $decorator->requiredParamRule($toDate) : $decorator->notRequiredParamRule($toDate, true),
            $this->getTextRule(self::PARAMETER_COMMENT),
            $this->getTextRule(self::PARAMETER_REASON),
            // the note is required to send back
            $action === self::ACTION_SEND_BACK
                ? $decorator->requiredParamRule($note)
                : $decorator->notRequiredParamRule($note, true),
            $this->getConsultedRule(),
            $this->getManagerCommentsRule(),
        );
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

    /**
     * @return int[]|null
     */
    private function getConsulted(): ?array
    {
        $consulted = $this->getRequestParams()->getArrayOrNull(RequestParams::PARAM_TYPE_BODY, self::PARAMETER_CONSULTED);
        return $consulted === null ? null : array_map('intval', $consulted);
    }

    private function getConsultedRule(): ParamRule
    {
        return $this->getValidationDecorator()->notRequiredParamRule(
            new ParamRule(self::PARAMETER_CONSULTED, new Rule(Rules::INT_ARRAY)),
            true
        );
    }

    private function getManagerCommentsRule(): ParamRule
    {
        return $this->getValidationDecorator()->notRequiredParamRule(
            new ParamRule(
                self::PARAMETER_MANAGER_COMMENTS,
                new Rule(Rules::STRING_TYPE),
                new Rule(Rules::LENGTH, [null, HometownService::MANAGER_COMMENTS_MAX_LENGTH])
            ),
            true
        );
    }

    private function getTextRule(string $key): ParamRule
    {
        return $this->getValidationDecorator()->notRequiredParamRule(
            new ParamRule(
                $key,
                new Rule(Rules::STRING_TYPE),
                new Rule(Rules::LENGTH, [null, HometownService::COMMENT_MAX_LENGTH])
            ),
            true
        );
    }

    private function getId(): int
    {
        return $this->getRequestParams()->getInt(RequestParams::PARAM_TYPE_ATTRIBUTE, CommonParams::PARAMETER_ID);
    }

    private function getIdRule(): ParamRule
    {
        return new ParamRule(CommonParams::PARAMETER_ID, new Rule(Rules::POSITIVE));
    }
}
