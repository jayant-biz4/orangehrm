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
use OrangeHRM\Core\Api\V2\Exception\ForbiddenException;

/**
 * Fork patch (WFO)
 * The employee's preview of their own dates (data group apiv2_wfo_my_hometown_preview, ESS): no empNumber is
 * accepted; users with no employee get 403.
 *
 * @OA\Get(
 *     path="/api/v2/wfo/my/hometown-preview",
 *     tags={"WFO/My Home Town"},
 *     summary="Preview a home-town period for myself",
 *     operationId="get-wfo-my-hometown-preview",
 *     @OA\Parameter(name="fromDate", in="query", required=true, @OA\Schema(type="string", format="date")),
 *     @OA\Parameter(name="toDate", in="query", required=true, @OA\Schema(type="string", format="date")),
 *     @OA\Parameter(name="excludeId", in="query", required=false, @OA\Schema(type="integer")),
 *     @OA\Response(response="200", description="Success, as get-wfo-hometown-preview"),
 *     @OA\Response(response="403", ref="#/components/responses/ForbiddenResponse")
 * )
 */
class WfoMyHometownPreviewAPI extends WfoHometownPreviewAPI
{
    /**
     * @inheritDoc
     */
    protected function getEmpNumber(): int
    {
        return $this->getAuthUser()->getEmpNumber() ?? throw new ForbiddenException();
    }

    /**
     * @inheritDoc
     */
    protected function getEmpNumberRules(): array
    {
        return [];
    }
}
