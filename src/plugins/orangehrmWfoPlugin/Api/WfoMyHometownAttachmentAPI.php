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
use OrangeHRM\Entity\WfoHometownRequest;

/**
 * Fork patch (WFO)
 * The owner's variant of WfoHometownAttachmentAPI (data group apiv2_wfo_my_hometown_request_attachments, ESS), at
 * /api/v2/wfo/my/hometown-requests/{requestId}/attachments: the request is looked up by (id, the logged-in
 * employee), so someone else's is not found; users with no employee get 403. Added and removed only while the
 * request is pending or needs information.
 *
 * @OA\Get(
 *     path="/api/v2/wfo/my/hometown-requests/{requestId}/attachments",
 *     tags={"WFO/My Home Town"},
 *     summary="List one of my home-town requests' documents (metadata only)",
 *     operationId="list-wfo-my-hometown-request-attachments",
 *     @OA\PathParameter(name="requestId", @OA\Schema(type="integer")),
 *     @OA\Response(response="200", description="Success, as list-wfo-hometown-request-attachments"),
 *     @OA\Response(response="404", ref="#/components/responses/RecordNotFound")
 * )
 * @OA\Post(
 *     path="/api/v2/wfo/my/hometown-requests/{requestId}/attachments",
 *     tags={"WFO/My Home Town"},
 *     summary="Attach one document to one of my pending home-town requests",
 *     operationId="add-wfo-my-hometown-request-attachment",
 *     @OA\PathParameter(name="requestId", @OA\Schema(type="integer")),
 *     @OA\RequestBody(
 *         @OA\JsonContent(
 *             type="object",
 *             required={"attachment"},
 *             @OA\Property(property="attachment", ref="#/components/schemas/Base64Attachment")
 *         )
 *     ),
 *     @OA\Response(response="200", description="Success, as add-wfo-hometown-request-attachment"),
 *     @OA\Response(response="404", ref="#/components/responses/RecordNotFound")
 * )
 * @OA\Delete(
 *     path="/api/v2/wfo/my/hometown-requests/{requestId}/attachments",
 *     tags={"WFO/My Home Town"},
 *     summary="Remove documents from one of my home-town requests while it is pending",
 *     operationId="delete-wfo-my-hometown-request-attachments",
 *     @OA\PathParameter(name="requestId", @OA\Schema(type="integer")),
 *     @OA\RequestBody(ref="#/components/requestBodies/DeleteRequestBody"),
 *     @OA\Response(response="200", ref="#/components/responses/DeleteResponse"),
 *     @OA\Response(response="404", ref="#/components/responses/RecordNotFound")
 * )
 */
class WfoMyHometownAttachmentAPI extends WfoHometownAttachmentAPI
{
    /**
     * @inheritDoc
     */
    protected function getHometownRequest(bool $write): WfoHometownRequest
    {
        return $this->getHometownService()->getOwnRequest($this->getRequestId());
    }

    /**
     * @inheritDoc
     */
    protected function isHrWrite(): bool
    {
        return false;
    }
}
