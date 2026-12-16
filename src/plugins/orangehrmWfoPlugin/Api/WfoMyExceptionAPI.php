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
 * ESS (data group apiv2_wfo_my_exceptions): the logged-in employee's own exceptions only. Users with no employee
 * get 403 (T-R48); someone else's id is not found (T-R26); Exempt employees can't apply (403).
 * Bodies: POST {date, category, reason, makeupDate?}; PUT {status: CANCELLED, reason?} cancels a pending one.
 */
class WfoMyExceptionAPI extends Endpoint implements CrudEndpoint
{
    use ExceptionServiceTrait;
    use WfoExceptionApplyParamsTrait;

    public const PARAMETER_REASON = 'reason';
    public const PARAMETER_STATUS = 'status';

    /**
     * @OA\Get(
     *     path="/api/v2/wfo/my/exceptions",
     *     tags={"WFO/My Exceptions"},
     *     summary="The logged-in employee's exceptions, newest date first",
     *     operationId="list-wfo-my-exceptions",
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
     *     ),
     *     @OA\Response(response="403", ref="#/components/responses/ForbiddenResponse")
     * )
     *
     * @inheritDoc
     */
    public function getAll(): EndpointCollectionResult
    {
        $service = $this->getExceptionService();
        $filterParams = new WfoExceptionSearchFilterParams();
        $this->setSortingAndPaginationParams($filterParams);
        $filterParams->setEmpNumber($service->getAuthEmpNumber());
        return new EndpointCollectionResult(
            WfoExceptionModel::class,
            $service->getExceptions($filterParams),
            new ParameterBag([CommonParams::PARAMETER_TOTAL => $service->getExceptionCount($filterParams)])
        );
    }

    public function getValidationRuleForGetAll(): ParamRuleCollection
    {
        return new ParamRuleCollection(...$this->getSortingAndPaginationParamsRules([], true));
    }

    /**
     * @OA\Get(
     *     path="/api/v2/wfo/my/exceptions/{id}",
     *     tags={"WFO/My Exceptions"},
     *     summary="One of the logged-in employee's exceptions",
     *     operationId="get-wfo-my-exception",
     *     @OA\PathParameter(name="id", @OA\Schema(type="integer")),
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
    public function getOne(): EndpointResourceResult
    {
        return new EndpointResourceResult(
            WfoExceptionModel::class,
            $this->getExceptionService()->getOwnException($this->getId())
        );
    }

    public function getValidationRuleForGetOne(): ParamRuleCollection
    {
        return new ParamRuleCollection($this->getIdRule());
    }

    /**
     * @OA\Post(
     *     path="/api/v2/wfo/my/exceptions",
     *     tags={"WFO/My Exceptions"},
     *     summary="Apply for an exception on an expected office day",
     *     description="Rules: plan ruling 2 (422 with the reason). Exempt employees and users with no employee: 403. Attachments are added afterwards, one per request.",
     *     operationId="apply-wfo-my-exception",
     *     @OA\RequestBody(
     *         @OA\JsonContent(
     *             type="object",
     *             required={"date", "category", "reason"},
     *             @OA\Property(property="date", type="string", format="date"),
     *             @OA\Property(property="category", type="string", enum={"PERSONAL", "ILLNESS", "OFFICIAL", "OTHER"}),
     *             @OA\Property(property="reason", type="string", maxLength=1000),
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
     *     @OA\Response(response="403", ref="#/components/responses/ForbiddenResponse")
     * )
     *
     * @inheritDoc
     */
    public function create(): EndpointResourceResult
    {
        $service = $this->getExceptionService();
        $exception = $service->apply($service->getAuthEmpNumber(), $this->getApplyData(), false);
        return new EndpointResourceResult(WfoExceptionModel::class, $exception);
    }

    public function getValidationRuleForCreate(): ParamRuleCollection
    {
        return new ParamRuleCollection(...$this->getApplyRules());
    }

    /**
     * @OA\Put(
     *     path="/api/v2/wfo/my/exceptions/{id}",
     *     tags={"WFO/My Exceptions"},
     *     summary="Cancel one of the logged-in employee's exceptions while it is pending",
     *     operationId="cancel-wfo-my-exception",
     *     @OA\PathParameter(name="id", @OA\Schema(type="integer")),
     *     @OA\RequestBody(
     *         @OA\JsonContent(
     *             type="object",
     *             required={"status"},
     *             @OA\Property(property="status", type="string", enum={"CANCELLED"}),
     *             @OA\Property(property="reason", type="string", maxLength=1000, nullable=true)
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
        $service = $this->getExceptionService();
        $exception = $service->getOwnException($this->getId());
        return new EndpointResourceResult(
            WfoExceptionModel::class,
            $service->cancel(
                $exception->getId(),
                $this->getRequestParams()->getStringOrNull(RequestParams::PARAM_TYPE_BODY, self::PARAMETER_REASON),
                false
            )
        );
    }

    public function getValidationRuleForUpdate(): ParamRuleCollection
    {
        $decorator = $this->getValidationDecorator();
        return new ParamRuleCollection(
            $this->getIdRule(),
            $decorator->requiredParamRule(
                new ParamRule(self::PARAMETER_STATUS, new Rule(Rules::IN, [[WfoException::STATUS_CANCELLED]]))
            ),
            $decorator->notRequiredParamRule(
                new ParamRule(
                    self::PARAMETER_REASON,
                    new Rule(Rules::STRING_TYPE),
                    new Rule(Rules::LENGTH, [null, ExceptionService::TEXT_MAX_LENGTH])
                ),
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

    private function getId(): int
    {
        return $this->getRequestParams()->getInt(RequestParams::PARAM_TYPE_ATTRIBUTE, CommonParams::PARAMETER_ID);
    }

    private function getIdRule(): ParamRule
    {
        return new ParamRule(CommonParams::PARAMETER_ID, new Rule(Rules::POSITIVE));
    }
}
