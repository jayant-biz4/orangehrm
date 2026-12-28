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
use OrangeHRM\Entity\WfoException;
use OrangeHRM\Wfo\Api\Model\WfoExceptionModel;
use OrangeHRM\Wfo\Api\Traits\WfoExceptionApplyParamsTrait;
use OrangeHRM\Wfo\Dto\WfoExceptionSearchFilterParams;
use OrangeHRM\Wfo\Service\ExceptionService;
use OrangeHRM\Wfo\Traits\Service\ExceptionServiceTrait;

/**
 * Fork patch (WFO)
 * WfoHr decides, cancels (approved only) and raises exceptions on behalf; WfoViewer reads (data group
 * apiv2_wfo_exceptions). Nobody acts as HR on their own record (T-R25, 403).
 * Bodies:
 * - POST {empNumber, date, category, reason, makeupDate?, decision?, comment?}: raise, and decide at once
 *   when `decision` is given (one transaction);
 * - PUT {status: APPROVED_MAKEUP|APPROVED_WAIVED|REJECTED, comment?, makeupDate?} decides a pending one;
 *   PUT {status: CANCELLED, reason} cancels an approved one. `comment` is the decision comment, `reason` the
 *   cancel reason (as on /my/exceptions).
 */
class WfoExceptionAPI extends Endpoint implements CrudEndpoint
{
    use ExceptionServiceTrait;
    use WfoExceptionApplyParamsTrait;

    public const PARAMETER_EMP_NUMBER = 'empNumber';
    public const PARAMETER_STATUS = 'status';
    public const PARAMETER_FROM_DATE = 'fromDate';
    public const PARAMETER_TO_DATE = 'toDate';
    public const PARAMETER_DECISION = 'decision';
    public const PARAMETER_COMMENT = 'comment';
    public const PARAMETER_REASON = 'reason';
    public const PARAMETER_MAKEUP_DATE = 'makeupDate';
    public const PARAMETER_CATEGORY = 'category';
    public const PARAMETER_LOCATION_ID = 'locationId';
    public const PARAMETER_PENDING_FIRST = 'pendingFirst';

    /**
     * @OA\Get(
     *     path="/api/v2/wfo/exceptions",
     *     tags={"WFO/Exceptions"},
     *     summary="List exceptions, newest date first",
     *     operationId="list-wfo-exceptions",
     *     @OA\Parameter(name="empNumber", in="query", required=false, @OA\Schema(type="integer")),
     *     @OA\Parameter(
     *         name="status",
     *         in="query",
     *         required=false,
     *         @OA\Schema(type="string", enum={"PENDING", "APPROVED_MAKEUP", "APPROVED_WAIVED", "REJECTED", "CANCELLED"})
     *     ),
     *     @OA\Parameter(name="fromDate", in="query", required=false, @OA\Schema(type="string", format="date")),
     *     @OA\Parameter(name="toDate", in="query", required=false, @OA\Schema(type="string", format="date")),
     *     @OA\Parameter(
     *         name="category",
     *         in="query",
     *         required=false,
     *         @OA\Schema(type="string", enum={"PERSONAL", "ILLNESS", "OFFICIAL", "OTHER"})
     *     ),
     *     @OA\Parameter(name="locationId", in="query", required=false, @OA\Schema(type="integer")),
     *     @OA\Parameter(name="pendingFirst", in="query", required=false, @OA\Schema(type="boolean")),
     *     @OA\Parameter(name="sortOrder", in="query", required=false, @OA\Schema(ref="#/components/schemas/sortOrder")),
     *     @OA\Parameter(ref="#/components/parameters/limit"),
     *     @OA\Parameter(ref="#/components/parameters/offset"),
     *     @OA\Response(
     *         response="200",
     *         description="Success",
     *         @OA\JsonContent(
     *             @OA\Property(property="data", type="array", @OA\Items(ref="#/components/schemas/Wfo-ExceptionModel")),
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
        $filterParams = new WfoExceptionSearchFilterParams();
        $this->setSortingAndPaginationParams($filterParams);
        $filterParams->setEmpNumber($params->getIntOrNull($query, self::PARAMETER_EMP_NUMBER));
        $filterParams->setStatus($params->getStringOrNull($query, self::PARAMETER_STATUS));
        $filterParams->setFromDate($params->getDateTimeOrNull($query, self::PARAMETER_FROM_DATE));
        $filterParams->setToDate($params->getDateTimeOrNull($query, self::PARAMETER_TO_DATE));
        $filterParams->setCategory($params->getStringOrNull($query, self::PARAMETER_CATEGORY));
        $filterParams->setLocationId($params->getIntOrNull($query, self::PARAMETER_LOCATION_ID));
        $filterParams->setPendingFirst($params->getBoolean($query, self::PARAMETER_PENDING_FIRST, false));
        $service = $this->getExceptionService();
        return new EndpointCollectionResult(
            WfoExceptionModel::class,
            $service->getExceptions($filterParams),
            new ParameterBag([CommonParams::PARAMETER_TOTAL => $service->getExceptionCount($filterParams)])
        );
    }

    public function getValidationRuleForGetAll(): ParamRuleCollection
    {
        $decorator = $this->getValidationDecorator();
        return new ParamRuleCollection(
            $decorator->notRequiredParamRule(new ParamRule(self::PARAMETER_EMP_NUMBER, new Rule(Rules::POSITIVE))),
            $decorator->notRequiredParamRule(
                new ParamRule(
                    self::PARAMETER_STATUS,
                    new Rule(
                        Rules::IN,
                        [[WfoException::STATUS_PENDING, ...ExceptionService::DECISIONS, WfoException::STATUS_CANCELLED]]
                    )
                )
            ),
            $decorator->notRequiredParamRule(new ParamRule(self::PARAMETER_FROM_DATE, new Rule(Rules::API_DATE))),
            $decorator->notRequiredParamRule(new ParamRule(self::PARAMETER_TO_DATE, new Rule(Rules::API_DATE))),
            $decorator->notRequiredParamRule(
                new ParamRule(self::PARAMETER_CATEGORY, new Rule(Rules::IN, [WfoException::CATEGORIES]))
            ),
            $decorator->notRequiredParamRule(new ParamRule(self::PARAMETER_LOCATION_ID, new Rule(Rules::POSITIVE))),
            // Not BOOL_VAL: notRequiredParamRule needs exactly one rule to pass (as WfoComplianceReportAPI)
            $decorator->notRequiredParamRule(
                new ParamRule(self::PARAMETER_PENDING_FIRST, new Rule(Rules::IN, [['true', 'false', '1', '0']]))
            ),
            ...$this->getSortingAndPaginationParamsRules([], true)
        );
    }

    /**
     * @OA\Get(
     *     path="/api/v2/wfo/exceptions/{id}",
     *     tags={"WFO/Exceptions"},
     *     summary="Get an exception",
     *     operationId="get-wfo-exception",
     *     @OA\PathParameter(name="id", @OA\Schema(type="integer")),
     *     @OA\Response(
     *         response="200",
     *         description="Success",
     *         @OA\JsonContent(
     *             @OA\Property(property="data", ref="#/components/schemas/Wfo-ExceptionModel"),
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
        return new EndpointResourceResult(
            WfoExceptionModel::class,
            $this->getExceptionService()->getException($this->getId())
        );
    }

    public function getValidationRuleForGetOne(): ParamRuleCollection
    {
        return new ParamRuleCollection($this->getIdRule());
    }

    /**
     * @OA\Post(
     *     path="/api/v2/wfo/exceptions",
     *     tags={"WFO/Exceptions"},
     *     summary="Raise an exception on an employee's behalf, optionally deciding it at once",
     *     description="Same rules as applying (plan ruling 2); raisedByHr is set. With a decision (and its comment, required for REJECTED) it is decided in the same transaction: if the decision is refused, nothing is stored. Your own record: 403.",
     *     operationId="raise-wfo-exception",
     *     @OA\RequestBody(
     *         @OA\JsonContent(
     *             type="object",
     *             required={"empNumber", "date", "category", "reason"},
     *             @OA\Property(property="empNumber", type="integer"),
     *             @OA\Property(property="date", type="string", format="date"),
     *             @OA\Property(property="category", type="string", enum={"PERSONAL", "ILLNESS", "OFFICIAL", "OTHER"}),
     *             @OA\Property(property="reason", type="string", maxLength=1000),
     *             @OA\Property(property="makeupDate", type="string", format="date", nullable=true),
     *             @OA\Property(
     *                 property="decision",
     *                 type="string",
     *                 enum={"APPROVED_MAKEUP", "APPROVED_WAIVED", "REJECTED"},
     *                 nullable=true
     *             ),
     *             @OA\Property(property="comment", type="string", maxLength=1000, nullable=true)
     *         )
     *     ),
     *     @OA\Response(
     *         response="200",
     *         description="Success",
     *         @OA\JsonContent(
     *             @OA\Property(property="data", ref="#/components/schemas/Wfo-ExceptionModel"),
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
        $exception = $this->getExceptionService()->raise(
            $params->getInt($body, self::PARAMETER_EMP_NUMBER),
            $this->getApplyData(),
            $params->getStringOrNull($body, self::PARAMETER_DECISION),
            $params->getStringOrNull($body, self::PARAMETER_COMMENT),
            null
        );
        return new EndpointResourceResult(WfoExceptionModel::class, $exception);
    }

    public function getValidationRuleForCreate(): ParamRuleCollection
    {
        $decorator = $this->getValidationDecorator();
        return new ParamRuleCollection(
            $decorator->requiredParamRule(new ParamRule(self::PARAMETER_EMP_NUMBER, new Rule(Rules::POSITIVE))),
            ...$this->getApplyRules(),
            ...[
                $decorator->notRequiredParamRule(
                    new ParamRule(self::PARAMETER_DECISION, new Rule(Rules::IN, [ExceptionService::DECISIONS])),
                    true
                ),
                $this->getCommentRule(),
            ]
        );
    }

    /**
     * @OA\Put(
     *     path="/api/v2/wfo/exceptions/{id}",
     *     tags={"WFO/Exceptions"},
     *     summary="Decide a pending exception, or cancel an approved one",
     *     description="Body by status: APPROVED_MAKEUP {comment?, makeupDate?} (a new make-up date, validated as when applying), APPROVED_WAIVED {comment?}, REJECTED {comment} (required), CANCELLED {reason} for an approved one (required). Errors name the field sent. Your own record: 403.",
     *     operationId="decide-wfo-exception",
     *     @OA\PathParameter(name="id", @OA\Schema(type="integer")),
     *     @OA\RequestBody(
     *         @OA\JsonContent(
     *             type="object",
     *             required={"status"},
     *             @OA\Property(
     *                 property="status",
     *                 type="string",
     *                 enum={"APPROVED_MAKEUP", "APPROVED_WAIVED", "REJECTED", "CANCELLED"}
     *             ),
     *             @OA\Property(property="comment", type="string", maxLength=1000, nullable=true, description="The decision comment"),
     *             @OA\Property(property="reason", type="string", maxLength=1000, nullable=true, description="The cancel reason (CANCELLED)"),
     *             @OA\Property(property="makeupDate", type="string", format="date", nullable=true)
     *         )
     *     ),
     *     @OA\Response(
     *         response="200",
     *         description="Success",
     *         @OA\JsonContent(
     *             @OA\Property(property="data", ref="#/components/schemas/Wfo-ExceptionModel"),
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
        $service = $this->getExceptionService();
        $status = $params->getString($body, self::PARAMETER_STATUS);
        $exception = $status === WfoException::STATUS_CANCELLED
            ? $service->cancel($this->getId(), $params->getStringOrNull($body, self::PARAMETER_REASON), true)
            : $service->decide(
                $this->getId(),
                $status,
                $params->getStringOrNull($body, self::PARAMETER_COMMENT),
                $params->getDateTimeOrNull($body, self::PARAMETER_MAKEUP_DATE)
            );
        return new EndpointResourceResult(WfoExceptionModel::class, $exception);
    }

    public function getValidationRuleForUpdate(): ParamRuleCollection
    {
        $decorator = $this->getValidationDecorator();
        return new ParamRuleCollection(
            $this->getIdRule(),
            $decorator->requiredParamRule(
                new ParamRule(
                    self::PARAMETER_STATUS,
                    new Rule(
                        Rules::IN,
                        [[...ExceptionService::DECISIONS, WfoException::STATUS_CANCELLED]]
                    )
                )
            ),
            $this->getCommentRule(),
            $decorator->notRequiredParamRule(
                new ParamRule(
                    self::PARAMETER_REASON,
                    new Rule(Rules::STRING_TYPE),
                    new Rule(Rules::LENGTH, [null, ExceptionService::TEXT_MAX_LENGTH])
                ),
                true
            ),
            $decorator->notRequiredParamRule(
                new ParamRule(self::PARAMETER_MAKEUP_DATE, new Rule(Rules::API_DATE)),
                true
            ),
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

    private function getCommentRule(): ParamRule
    {
        return $this->getValidationDecorator()->notRequiredParamRule(
            new ParamRule(
                self::PARAMETER_COMMENT,
                new Rule(Rules::STRING_TYPE),
                new Rule(Rules::LENGTH, [null, ExceptionService::TEXT_MAX_LENGTH])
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
