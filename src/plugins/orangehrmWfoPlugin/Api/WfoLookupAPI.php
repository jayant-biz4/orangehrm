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
use OrangeHRM\Core\Api\V2\Endpoint;
use OrangeHRM\Core\Api\V2\EndpointResourceResult;
use OrangeHRM\Core\Api\V2\Exception\NotImplementedException;
use OrangeHRM\Core\Api\V2\Model\ArrayModel;
use OrangeHRM\Core\Api\V2\ResourceEndpoint;
use OrangeHRM\Core\Api\V2\Validator\ParamRule;
use OrangeHRM\Core\Api\V2\Validator\ParamRuleCollection;
use OrangeHRM\Wfo\Dao\WfoLookupDao;

/**
 * Fork patch (WFO)
 * Lists for the WFO filters and rule pickers. Admin, WfoHr and WfoViewer read (data group apiv2_wfo_lookups).
 */
class WfoLookupAPI extends Endpoint implements ResourceEndpoint
{
    private ?WfoLookupDao $wfoLookupDao = null;

    public function getWfoLookupDao(): WfoLookupDao
    {
        return $this->wfoLookupDao ??= new WfoLookupDao();
    }

    /**
     * @OA\Get(
     *     path="/api/v2/wfo/lookups",
     *     tags={"WFO/Lookups"},
     *     summary="Job titles (with the sub-units each is used in), sub-units, employment statuses and locations",
     *     operationId="get-wfo-lookups",
     *     @OA\Response(
     *         response="200",
     *         description="Success",
     *         @OA\JsonContent(
     *             @OA\Property(
     *                 property="data",
     *                 type="object",
     *                 @OA\Property(property="jobTitles", type="array", @OA\Items(type="object")),
     *                 @OA\Property(property="subunits", type="array", @OA\Items(type="object")),
     *                 @OA\Property(property="employmentStatuses", type="array", @OA\Items(type="object")),
     *                 @OA\Property(property="locations", type="array", @OA\Items(type="object"))
     *             ),
     *             @OA\Property(property="meta", type="object")
     *         )
     *     )
     * )
     *
     * @inheritDoc
     */
    public function getOne(): EndpointResourceResult
    {
        $dao = $this->getWfoLookupDao();
        return new EndpointResourceResult(ArrayModel::class, [
            'jobTitles' => $dao->getJobTitles(),
            'subunits' => $dao->getSubunits(),
            'employmentStatuses' => $dao->getEmploymentStatuses(),
            'locations' => $dao->getLocations(),
        ]);
    }

    public function getValidationRuleForGetOne(): ParamRuleCollection
    {
        return new ParamRuleCollection(new ParamRule(CommonParams::PARAMETER_ID));
    }

    public function update(): EndpointResourceResult
    {
        throw new NotImplementedException();
    }

    public function getValidationRuleForUpdate(): ParamRuleCollection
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
