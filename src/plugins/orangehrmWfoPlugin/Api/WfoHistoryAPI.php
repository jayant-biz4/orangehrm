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
use OrangeHRM\Wfo\Api\Model\WfoHistoryModel;
use OrangeHRM\Wfo\Dto\WfoHistoryFilterParams;
use OrangeHRM\Wfo\Service\WfoHistoryService;

/**
 * Fork patch (WFO)
 * Data group apiv2_wfo_history: WfoHr and WfoViewer read any entity; ESS reads only its own exception rows
 * (checked in WfoHistoryService, not found otherwise).
 */
class WfoHistoryAPI extends Endpoint implements CollectionEndpoint
{
    public const FILTER_ENTITY = 'entity';
    public const FILTER_ENTITY_ID = 'entityId';

    private ?WfoHistoryService $wfoHistoryService = null;

    public function getWfoHistoryService(): WfoHistoryService
    {
        return $this->wfoHistoryService ??= new WfoHistoryService();
    }

    /**
     * @OA\Get(
     *     path="/api/v2/wfo/history",
     *     tags={"WFO/History"},
     *     summary="The change history of one record, newest first",
     *     operationId="list-wfo-history",
     *     @OA\Parameter(name="entity", in="query", required=true, @OA\Schema(type="string")),
     *     @OA\Parameter(name="entityId", in="query", required=true, @OA\Schema(type="integer")),
     *     @OA\Parameter(ref="#/components/parameters/limit"),
     *     @OA\Parameter(ref="#/components/parameters/offset"),
     *     @OA\Response(
     *         response="200",
     *         description="Success",
     *         @OA\JsonContent(
     *             @OA\Property(property="data", type="array", @OA\Items(ref="#/components/schemas/Wfo-HistoryModel")),
     *             @OA\Property(property="meta", type="object", @OA\Property(property="total", type="integer"))
     *         )
     *     ),
     *     @OA\Response(response="404", ref="#/components/responses/RecordNotFound")
     * )
     *
     * @inheritDoc
     */
    public function getAll(): EndpointCollectionResult
    {
        $params = $this->getRequestParams();
        $filterParams = new WfoHistoryFilterParams(
            $params->getString(RequestParams::PARAM_TYPE_QUERY, self::FILTER_ENTITY),
            $params->getInt(RequestParams::PARAM_TYPE_QUERY, self::FILTER_ENTITY_ID)
        );
        $this->setSortingAndPaginationParams($filterParams);
        $service = $this->getWfoHistoryService();
        return new EndpointCollectionResult(
            WfoHistoryModel::class,
            $service->getHistory($filterParams),
            new ParameterBag([CommonParams::PARAMETER_TOTAL => $service->getHistoryCount($filterParams)])
        );
    }

    public function getValidationRuleForGetAll(): ParamRuleCollection
    {
        return new ParamRuleCollection(
            new ParamRule(self::FILTER_ENTITY, new Rule(Rules::STRING_TYPE), new Rule(Rules::LENGTH, [1, 64])),
            new ParamRule(self::FILTER_ENTITY_ID, new Rule(Rules::POSITIVE)),
            ...$this->getSortingAndPaginationParamsRules([], true)
        );
    }

    /**
     * @inheritDoc
     */
    public function create(): EndpointResourceResult
    {
        throw new NotImplementedException();
    }

    /**
     * @inheritDoc
     */
    public function getValidationRuleForCreate(): ParamRuleCollection
    {
        throw new NotImplementedException();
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
}
