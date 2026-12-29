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
use OrangeHRM\Core\Api\V2\Exception\ForbiddenException;
use OrangeHRM\Core\Api\V2\Exception\NotImplementedException;
use OrangeHRM\Core\Api\V2\ParameterBag;
use OrangeHRM\Core\Api\V2\RequestParams;
use OrangeHRM\Core\Api\V2\Validator\ParamRule;
use OrangeHRM\Core\Api\V2\Validator\ParamRuleCollection;
use OrangeHRM\Core\Api\V2\Validator\Rule;
use OrangeHRM\Core\Api\V2\Validator\Rules;
use OrangeHRM\Core\Traits\Auth\AuthUserTrait;
use OrangeHRM\Wfo\Api\Model\WfoMyHometownRequestListModel;
use OrangeHRM\Wfo\Api\Model\WfoMyHometownRequestModel;
use OrangeHRM\Wfo\Dto\WfoHometownSearchFilterParams;
use OrangeHRM\Wfo\Service\HometownService;
use OrangeHRM\Wfo\Traits\Service\HometownServiceTrait;

/**
 * Fork patch (WFO)
 * ESS (data group apiv2_wfo_my_hometown_requests): the logged-in employee's own home-town requests only. Users with
 * no employee get 403; someone else's id is not found. Applying is refused (403) when the setting
 * wfo.hometown_visibility is approvers_only.
 * Bodies: POST {fromDate, toDate, homeTown, reason}; PUT {action: CANCEL, reason?} cancels a pending or sent-back
 * one, or an approved one before it starts; PUT {action: RESUBMIT, fromDate, toDate, homeTown, reason, reply} answers
 * a sent-back one (it is pending again). Rows leave out `consulted` and `managerComments` (HR's notes; HR, viewers
 * and supervisors see them) and carry the `notes` thread.
 */
class WfoMyHometownRequestAPI extends Endpoint implements CrudEndpoint
{
    use AuthUserTrait;
    use HometownServiceTrait;

    public const PARAMETER_STATUS = 'status';
    public const PARAMETER_FROM_DATE = 'fromDate';
    public const PARAMETER_TO_DATE = 'toDate';
    public const PARAMETER_HOME_TOWN = 'homeTown';
    public const PARAMETER_REASON = 'reason';
    public const PARAMETER_ACTION = 'action';
    public const PARAMETER_REPLY = 'reply';
    public const ACTION_CANCEL = 'CANCEL';
    public const ACTION_RESUBMIT = 'RESUBMIT';

    /**
     * @OA\Get(
     *     path="/api/v2/wfo/my/hometown-requests",
     *     tags={"WFO/My Home Town"},
     *     summary="The logged-in employee's home-town requests, newest start date first",
     *     operationId="list-wfo-my-hometown-requests",
     *     @OA\Parameter(
     *         name="status",
     *         in="query",
     *         required=false,
     *         @OA\Schema(type="string", enum={"PENDING", "INFO_REQUESTED", "APPROVED", "REJECTED", "CANCELLED"})
     *     ),
     *     @OA\Parameter(name="sortOrder", in="query", required=false, @OA\Schema(ref="#/components/schemas/sortOrder")),
     *     @OA\Parameter(ref="#/components/parameters/limit"),
     *     @OA\Parameter(ref="#/components/parameters/offset"),
     *     @OA\Response(
     *         response="200",
     *         description="Success",
     *         @OA\JsonContent(
     *             @OA\Property(property="data", type="array", @OA\Items(ref="#/components/schemas/Wfo-MyHometownRequestModel")),
     *             @OA\Property(property="meta", type="object", @OA\Property(property="total", type="integer"))
     *         )
     *     ),
     *     @OA\Response(response="403", ref="#/components/responses/ForbiddenResponse")
     * )
     *
     * @inheritDoc
     */
    public function getAll(): EndpointCollectionResult
    {
        $filterParams = new WfoHometownSearchFilterParams();
        $this->setSortingAndPaginationParams($filterParams);
        $filterParams->setEmpNumber($this->getAuthEmpNumber());
        $filterParams->setStatus(
            $this->getRequestParams()->getStringOrNull(RequestParams::PARAM_TYPE_QUERY, self::PARAMETER_STATUS)
        );
        $dao = $this->getHometownService()->getWfoHometownDao();
        return new EndpointCollectionResult(
            WfoMyHometownRequestListModel::class,
            $dao->getRequests($filterParams),
            new ParameterBag([CommonParams::PARAMETER_TOTAL => $dao->getRequestCount($filterParams)])
        );
    }

    public function getValidationRuleForGetAll(): ParamRuleCollection
    {
        return new ParamRuleCollection(
            $this->getValidationDecorator()->notRequiredParamRule(
                new ParamRule(self::PARAMETER_STATUS, new Rule(Rules::IN, [WfoHometownRequestAPI::STATUSES]))
            ),
            ...$this->getSortingAndPaginationParamsRules([], true)
        );
    }

    /**
     * @OA\Get(
     *     path="/api/v2/wfo/my/hometown-requests/{id}",
     *     tags={"WFO/My Home Town"},
     *     summary="One of the logged-in employee's home-town requests",
     *     operationId="get-wfo-my-hometown-request",
     *     @OA\PathParameter(name="id", @OA\Schema(type="integer")),
     *     @OA\Response(
     *         response="200",
     *         description="Success",
     *         @OA\JsonContent(
     *             @OA\Property(property="data", ref="#/components/schemas/Wfo-MyHometownRequestModel"),
     *             @OA\Property(property="meta", type="object")
     *         )
     *     ),
     *     @OA\Response(response="403", ref="#/components/responses/ForbiddenResponse"),
     *     @OA\Response(response="404", ref="#/components/responses/RecordNotFound")
     * )
     *
     * @inheritDoc
     */
    public function getOne(): EndpointResourceResult
    {
        return new EndpointResourceResult(
            WfoMyHometownRequestModel::class,
            $this->getHometownService()->getOwnRequest($this->getId())
        );
    }

    public function getValidationRuleForGetOne(): ParamRuleCollection
    {
        return new ParamRuleCollection($this->getIdRule());
    }

    /**
     * @OA\Post(
     *     path="/api/v2/wfo/my/hometown-requests",
     *     tags={"WFO/My Home Town"},
     *     summary="Apply for a home-town period",
     *     description="Pending until WFO HR decides. Rules as in the spec (422 with the reason). Refused (403) when wfo.hometown_visibility is approvers_only, and for users with no employee. Documents are added afterwards, one per request.",
     *     operationId="apply-wfo-my-hometown-request",
     *     @OA\RequestBody(
     *         @OA\JsonContent(
     *             type="object",
     *             required={"fromDate", "toDate", "homeTown", "reason"},
     *             @OA\Property(property="fromDate", type="string", format="date"),
     *             @OA\Property(property="toDate", type="string", format="date"),
     *             @OA\Property(property="homeTown", type="string", maxLength=100),
     *             @OA\Property(property="reason", type="string", maxLength=5000)
     *         )
     *     ),
     *     @OA\Response(
     *         response="200",
     *         description="Success",
     *         @OA\JsonContent(
     *             @OA\Property(property="data", ref="#/components/schemas/Wfo-MyHometownRequestModel"),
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
        $request = $this->getHometownService()->apply($this->getAuthEmpNumber(), [
            'fromDate' => $params->getString($body, self::PARAMETER_FROM_DATE),
            'toDate' => $params->getString($body, self::PARAMETER_TO_DATE),
            'homeTown' => $params->getString($body, self::PARAMETER_HOME_TOWN),
            'reason' => $params->getString($body, self::PARAMETER_REASON),
        ]);
        return new EndpointResourceResult(WfoMyHometownRequestModel::class, $request);
    }

    public function getValidationRuleForCreate(): ParamRuleCollection
    {
        return new ParamRuleCollection(...$this->getApplyRules());
    }

    /**
     * @return ParamRule[]
     */
    private function getApplyRules(): array
    {
        $decorator = $this->getValidationDecorator();
        return [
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
        ];
    }

    /**
     * @OA\Put(
     *     path="/api/v2/wfo/my/hometown-requests/{id}",
     *     tags={"WFO/My Home Town"},
     *     summary="Cancel, or answer a sent-back, home-town request of the logged-in employee",
     *     description="CANCEL: a pending or sent-back one any time; an approved one only before it starts (403 otherwise). RESUBMIT: a sent-back one {fromDate, toDate, homeTown, reason, reply}, the apply rules run again (422), it is pending again; any other status: 403.",
     *     operationId="cancel-wfo-my-hometown-request",
     *     @OA\PathParameter(name="id", @OA\Schema(type="integer")),
     *     @OA\RequestBody(
     *         @OA\JsonContent(
     *             type="object",
     *             required={"action"},
     *             @OA\Property(property="action", type="string", enum={"CANCEL", "RESUBMIT"}),
     *             @OA\Property(property="fromDate", type="string", format="date", description="RESUBMIT"),
     *             @OA\Property(property="toDate", type="string", format="date", description="RESUBMIT"),
     *             @OA\Property(property="homeTown", type="string", maxLength=100, description="RESUBMIT"),
     *             @OA\Property(property="reason", type="string", maxLength=5000, description="RESUBMIT: the reason of the request; CANCEL: the cancel reason (1000)"),
     *             @OA\Property(property="reply", type="string", maxLength=1000, description="RESUBMIT")
     *         )
     *     ),
     *     @OA\Response(
     *         response="200",
     *         description="Success",
     *         @OA\JsonContent(
     *             @OA\Property(property="data", ref="#/components/schemas/Wfo-MyHometownRequestModel"),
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
        $request = $service->getOwnRequest($this->getId());
        if ($params->getString($body, self::PARAMETER_ACTION) === self::ACTION_RESUBMIT) {
            $request = $service->resubmit(
                $request->getId(),
                [
                    'fromDate' => $params->getString($body, self::PARAMETER_FROM_DATE),
                    'toDate' => $params->getString($body, self::PARAMETER_TO_DATE),
                    'homeTown' => $params->getString($body, self::PARAMETER_HOME_TOWN),
                    'reason' => $params->getString($body, self::PARAMETER_REASON),
                ],
                $params->getString($body, self::PARAMETER_REPLY)
            );
        } else {
            $request = $service->cancel(
                $request->getId(),
                $params->getStringOrNull($body, self::PARAMETER_REASON),
                false
            );
        }
        return new EndpointResourceResult(WfoMyHometownRequestModel::class, $request);
    }

    public function getValidationRuleForUpdate(): ParamRuleCollection
    {
        $decorator = $this->getValidationDecorator();
        $resubmit = $this->getRequestParams()->getStringOrNull(
            RequestParams::PARAM_TYPE_BODY,
            self::PARAMETER_ACTION
        ) === self::ACTION_RESUBMIT;
        $rules = [
            $this->getIdRule(),
            $decorator->requiredParamRule(
                new ParamRule(
                    self::PARAMETER_ACTION,
                    new Rule(Rules::IN, [[self::ACTION_CANCEL, self::ACTION_RESUBMIT]])
                )
            ),
        ];
        if (!$resubmit) {
            $rules[] = $decorator->notRequiredParamRule(
                new ParamRule(
                    self::PARAMETER_REASON,
                    new Rule(Rules::STRING_TYPE),
                    new Rule(Rules::LENGTH, [null, HometownService::COMMENT_MAX_LENGTH])
                ),
                true
            );
            return new ParamRuleCollection(...$rules);
        }
        // the apply rules, plus the reply
        array_push($rules, ...$this->getApplyRules());
        $rules[] = $decorator->requiredParamRule(
            new ParamRule(
                self::PARAMETER_REPLY,
                new Rule(Rules::STRING_TYPE),
                new Rule(Rules::LENGTH, [null, HometownService::COMMENT_MAX_LENGTH])
            )
        );
        return new ParamRuleCollection(...$rules);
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
     * @throws ForbiddenException for a user with no employee
     */
    private function getAuthEmpNumber(): int
    {
        return $this->getAuthUser()->getEmpNumber() ?? throw new ForbiddenException();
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
