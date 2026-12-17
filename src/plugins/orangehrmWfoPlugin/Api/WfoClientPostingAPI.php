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
use OrangeHRM\Core\Api\V2\Model\ArrayModel;
use OrangeHRM\Core\Api\V2\ParameterBag;
use OrangeHRM\Core\Api\V2\RequestParams;
use OrangeHRM\Core\Api\V2\Validator\ParamRule;
use OrangeHRM\Core\Api\V2\Validator\ParamRuleCollection;
use OrangeHRM\Core\Api\V2\Validator\Rule;
use OrangeHRM\Core\Api\V2\Validator\Rules;
use OrangeHRM\Wfo\Api\Model\WfoClientPostingModel;
use OrangeHRM\Wfo\Service\ClientPostingService;
use OrangeHRM\Wfo\Traits\Service\ClientPostingServiceTrait;

/**
 * Fork patch (WFO)
 * WfoHr only (data group apiv2_wfo_client_postings). ClientPostingService refuses changes to the caller's own
 * postings.
 */
class WfoClientPostingAPI extends Endpoint implements CrudEndpoint
{
    use ClientPostingServiceTrait;

    public const PARAMETER_EMP_NUMBER = 'empNumber';
    public const PARAMETER_FROM_DATE = 'fromDate';
    public const PARAMETER_TO_DATE = 'toDate';
    public const PARAMETER_CLIENT_NAME = 'clientName';
    public const PARAMETER_NOTE = 'note';
    public const NOTE_MAX_LENGTH = 255;
    public const PARAMETER_STATUS = 'status';
    public const DEFAULT_LIMIT = 50;

    /**
     * @OA\Get(
     *     path="/api/v2/wfo/client-postings",
     *     tags={"WFO/Client Postings"},
     *     summary="List client postings, newest from date first",
     *     description="Without empNumber: every employee's postings, status defaults to current. With empNumber: that employee's, status defaults to all.",
     *     operationId="list-wfo-client-postings",
     *     @OA\Parameter(name="empNumber", in="query", required=false, @OA\Schema(type="integer")),
     *     @OA\Parameter(name="status", in="query", required=false, @OA\Schema(type="string", enum={"current", "upcoming", "past", "all"})),
     *     @OA\Parameter(name="limit", in="query", required=false, @OA\Schema(type="integer", default=50, description="0 for no limit")),
     *     @OA\Parameter(name="offset", in="query", required=false, @OA\Schema(type="integer")),
     *     @OA\Response(
     *         response="200",
     *         description="Success",
     *         @OA\JsonContent(
     *             @OA\Property(property="data", type="array", @OA\Items(ref="#/components/schemas/Wfo-ClientPostingModel")),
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
        $empNumber = $params->getIntOrNull($query, self::PARAMETER_EMP_NUMBER);
        $status = $params->getStringOrNull($query, self::PARAMETER_STATUS) ?? ($empNumber === null ? 'current' : 'all');
        $service = $this->getClientPostingService();
        return new EndpointCollectionResult(
            WfoClientPostingModel::class,
            $service->getPostingList(
                $empNumber,
                $status,
                $params->getInt($query, CommonParams::PARAMETER_LIMIT, self::DEFAULT_LIMIT),
                $params->getInt($query, CommonParams::PARAMETER_OFFSET, 0)
            ),
            new ParameterBag([CommonParams::PARAMETER_TOTAL => $service->countPostings($empNumber, $status)])
        );
    }

    public function getValidationRuleForGetAll(): ParamRuleCollection
    {
        $decorator = $this->getValidationDecorator();
        return new ParamRuleCollection(
            $decorator->notRequiredParamRule(new ParamRule(self::PARAMETER_EMP_NUMBER, new Rule(Rules::POSITIVE))),
            $decorator->notRequiredParamRule(
                new ParamRule(self::PARAMETER_STATUS, new Rule(Rules::IN, [ClientPostingService::STATUSES]))
            ),
            ...$this->getSortingAndPaginationParamsRules([], true)
        );
    }

    /**
     * @OA\Get(
     *     path="/api/v2/wfo/client-postings/{id}",
     *     tags={"WFO/Client Postings"},
     *     summary="Get a client posting",
     *     operationId="get-wfo-client-posting",
     *     @OA\PathParameter(name="id", @OA\Schema(type="integer")),
     *     @OA\Response(
     *         response="200",
     *         description="Success",
     *         @OA\JsonContent(
     *             @OA\Property(property="data", ref="#/components/schemas/Wfo-ClientPostingModel"),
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
            WfoClientPostingModel::class,
            $this->getClientPostingService()->getPosting($this->getId())
        );
    }

    public function getValidationRuleForGetOne(): ParamRuleCollection
    {
        return new ParamRuleCollection($this->getIdRule());
    }

    /**
     * @OA\Post(
     *     path="/api/v2/wfo/client-postings",
     *     tags={"WFO/Client Postings"},
     *     summary="Post an employee at a client",
     *     description="toDate is required. Postings of one employee can't overlap (422). Your own posting: 403.",
     *     operationId="create-wfo-client-posting",
     *     @OA\RequestBody(
     *         @OA\JsonContent(
     *             type="object",
     *             required={"empNumber", "fromDate", "toDate", "clientName"},
     *             @OA\Property(property="empNumber", type="integer"),
     *             @OA\Property(property="fromDate", type="string", format="date"),
     *             @OA\Property(property="toDate", type="string", format="date"),
     *             @OA\Property(property="clientName", type="string", maxLength=100),
     *             @OA\Property(property="note", type="string", maxLength=255, nullable=true)
     *         )
     *     ),
     *     @OA\Response(
     *         response="200",
     *         description="Success",
     *         @OA\JsonContent(
     *             @OA\Property(property="data", ref="#/components/schemas/Wfo-ClientPostingModel"),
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
        $posting = $this->getClientPostingService()->create(
            $params->getInt($body, self::PARAMETER_EMP_NUMBER),
            $params->getDateTime($body, self::PARAMETER_FROM_DATE),
            $params->getDateTime($body, self::PARAMETER_TO_DATE),
            $params->getString($body, self::PARAMETER_CLIENT_NAME),
            $params->getStringOrNull($body, self::PARAMETER_NOTE)
        );
        return new EndpointResourceResult(WfoClientPostingModel::class, $posting);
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
                    self::PARAMETER_CLIENT_NAME,
                    new Rule(Rules::STRING_TYPE),
                    new Rule(Rules::LENGTH, [null, ClientPostingService::CLIENT_NAME_MAX_LENGTH])
                )
            ),
            $decorator->notRequiredParamRule(
                new ParamRule(
                    self::PARAMETER_NOTE,
                    new Rule(Rules::STRING_TYPE),
                    new Rule(Rules::LENGTH, [null, self::NOTE_MAX_LENGTH])
                )
            ),
        );
    }

    /**
     * @OA\Put(
     *     path="/api/v2/wfo/client-postings/{id}",
     *     tags={"WFO/Client Postings"},
     *     summary="End a client posting",
     *     description="Sets the last day. It can't be before the from date or overlap another posting (422). Your own posting: 403.",
     *     operationId="end-wfo-client-posting",
     *     @OA\PathParameter(name="id", @OA\Schema(type="integer")),
     *     @OA\RequestBody(
     *         @OA\JsonContent(
     *             type="object",
     *             required={"toDate"},
     *             @OA\Property(property="toDate", type="string", format="date")
     *         )
     *     ),
     *     @OA\Response(
     *         response="200",
     *         description="Success",
     *         @OA\JsonContent(
     *             @OA\Property(property="data", ref="#/components/schemas/Wfo-ClientPostingModel"),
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
        $service = $this->getClientPostingService();
        $service->end(
            $this->getId(),
            $this->getRequestParams()->getDateTime(RequestParams::PARAM_TYPE_BODY, self::PARAMETER_TO_DATE)
        );
        return new EndpointResourceResult(WfoClientPostingModel::class, $service->getPosting($this->getId()));
    }

    public function getValidationRuleForUpdate(): ParamRuleCollection
    {
        return new ParamRuleCollection(
            $this->getIdRule(),
            $this->getValidationDecorator()->requiredParamRule(
                new ParamRule(self::PARAMETER_TO_DATE, new Rule(Rules::API_DATE))
            ),
        );
    }

    /**
     * @OA\Delete(
     *     path="/api/v2/wfo/client-postings",
     *     tags={"WFO/Client Postings"},
     *     summary="Delete client postings",
     *     description="All or none. Your own posting: 403.",
     *     operationId="delete-wfo-client-postings",
     *     @OA\RequestBody(ref="#/components/requestBodies/DeleteRequestBody"),
     *     @OA\Response(response="200", ref="#/components/responses/DeleteResponse"),
     *     @OA\Response(response="403", ref="#/components/responses/ForbiddenResponse"),
     *     @OA\Response(response="404", ref="#/components/responses/RecordNotFound")
     * )
     *
     * @inheritDoc
     */
    public function delete(): EndpointResourceResult
    {
        $ids = $this->getRequestParams()->getArray(RequestParams::PARAM_TYPE_BODY, CommonParams::PARAMETER_IDS);
        $this->getClientPostingService()->deletePostings($ids);
        return new EndpointResourceResult(ArrayModel::class, $ids);
    }

    public function getValidationRuleForDelete(): ParamRuleCollection
    {
        return new ParamRuleCollection(
            new ParamRule(CommonParams::PARAMETER_IDS, new Rule(Rules::INT_ARRAY)),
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
