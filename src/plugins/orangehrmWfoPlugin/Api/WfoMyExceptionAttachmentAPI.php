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
use OrangeHRM\Entity\WfoException;

/**
 * Fork patch (WFO)
 * The owner's variant of WfoExceptionAttachmentAPI (data group apiv2_wfo_my_exception_attachments, ESS), at
 * /api/v2/wfo/my/exceptions/{exceptionId}/attachments: the exception is looked up by (id, the logged-in employee),
 * so someone else's is not found (T-R26); users with no employee get 403 (T-R48).
 *
 * @OA\Get(
 *     path="/api/v2/wfo/my/exceptions/{exceptionId}/attachments",
 *     tags={"WFO/My Exceptions"},
 *     summary="List one of my exceptions' attachments (metadata only)",
 *     operationId="list-wfo-my-exception-attachments",
 *     @OA\PathParameter(name="exceptionId", @OA\Schema(type="integer")),
 *     @OA\Response(response="200", description="Success, as list-wfo-exception-attachments"),
 *     @OA\Response(response="404", ref="#/components/responses/RecordNotFound")
 * )
 * @OA\Post(
 *     path="/api/v2/wfo/my/exceptions/{exceptionId}/attachments",
 *     tags={"WFO/My Exceptions"},
 *     summary="Attach one file to one of my exceptions",
 *     operationId="add-wfo-my-exception-attachment",
 *     @OA\PathParameter(name="exceptionId", @OA\Schema(type="integer")),
 *     @OA\RequestBody(
 *         @OA\JsonContent(
 *             type="object",
 *             required={"attachment"},
 *             @OA\Property(property="attachment", ref="#/components/schemas/Base64Attachment")
 *         )
 *     ),
 *     @OA\Response(response="200", description="Success, as add-wfo-exception-attachment"),
 *     @OA\Response(response="404", ref="#/components/responses/RecordNotFound")
 * )
 * @OA\Delete(
 *     path="/api/v2/wfo/my/exceptions/{exceptionId}/attachments",
 *     tags={"WFO/My Exceptions"},
 *     summary="Remove attachments from one of my exceptions while it is pending",
 *     operationId="delete-wfo-my-exception-attachments",
 *     @OA\PathParameter(name="exceptionId", @OA\Schema(type="integer")),
 *     @OA\RequestBody(ref="#/components/requestBodies/DeleteRequestBody"),
 *     @OA\Response(response="200", ref="#/components/responses/DeleteResponse"),
 *     @OA\Response(response="404", ref="#/components/responses/RecordNotFound")
 * )
 */
class WfoMyExceptionAttachmentAPI extends WfoExceptionAttachmentAPI
{
    /**
     * @inheritDoc
     */
    protected function getException(bool $write): WfoException
    {
        return $this->getExceptionService()->getOwnException($this->getExceptionId());
    }
}
