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
use OrangeHRM\Core\Api\V2\Exception\ForbiddenException;
use OrangeHRM\Core\Api\V2\Model\ArrayModel;
use OrangeHRM\Core\Api\V2\ParameterBag;
use OrangeHRM\Core\Api\V2\RequestParams;
use OrangeHRM\Core\Api\V2\Validator\ParamRule;
use OrangeHRM\Core\Api\V2\Validator\ParamRuleCollection;
use OrangeHRM\Core\Api\V2\Validator\Rule;
use OrangeHRM\Core\Api\V2\Validator\Rules;
use OrangeHRM\Entity\WfoHometownRequest;
use OrangeHRM\Wfo\Api\Model\WfoAttachmentModel;
use OrangeHRM\Wfo\Api\Traits\WfoHometownScopeTrait;
use OrangeHRM\Wfo\Service\AttachmentService;

/**
 * Fork patch (WFO)
 * A home-town request's documents, one per POST as base64 JSON, like WfoExceptionAttachmentAPI. This class is the
 * non-owner variant (data group apiv2_wfo_hometown_request_attachments): WfoHr adds and removes them while the
 * request is pending or approved, never on their own record; WfoViewer reads; a Supervisor reads their direct
 * reportees' (WfoHometownScopeTrait; others are not found). Lists carry metadata only (file names); the content is
 * served by /wfo/attachments/{id}, which supervisors can't open. WfoMyHometownAttachmentAPI is the owner's.
 */
class WfoHometownAttachmentAPI extends Endpoint implements CollectionEndpoint
{
    use WfoHometownScopeTrait;

    public const PARAMETER_REQUEST_ID = 'requestId';
    public const PARAMETER_ATTACHMENT = 'attachment';

    private ?AttachmentService $attachmentService = null;

    public function getAttachmentService(): AttachmentService
    {
        return $this->attachmentService ??= new AttachmentService();
    }

    /**
     * The request the call names, as the caller may see it and, for writes, change it (WfoHr: not their own)
     * @throws ForbiddenException
     */
    protected function getHometownRequest(bool $write): WfoHometownRequest
    {
        $request = $this->getVisibleRequest($this->getRequestId());
        if ($write && $request->getEmployee()->getEmpNumber() === $this->getAuthUser()->getEmpNumber()) {
            throw new ForbiddenException();
        }
        return $request;
    }

    /**
     * Whether writes are WFO HR's (pending or approved) rather than the owner's (pending only)
     */
    protected function isHrWrite(): bool
    {
        return true;
    }

    /**
     * @OA\Get(
     *     path="/api/v2/wfo/hometown-requests/{requestId}/attachments",
     *     tags={"WFO/Home Town"},
     *     summary="List a home-town request's documents (metadata only)",
     *     operationId="list-wfo-hometown-request-attachments",
     *     @OA\PathParameter(name="requestId", @OA\Schema(type="integer")),
     *     @OA\Response(
     *         response="200",
     *         description="Success",
     *         @OA\JsonContent(
     *             @OA\Property(property="data", type="array", @OA\Items(ref="#/components/schemas/Wfo-AttachmentModel")),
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
        $attachments = $this->getAttachmentService()->getHometownAttachments($this->getHometownRequest(false));
        return new EndpointCollectionResult(
            WfoAttachmentModel::class,
            $attachments,
            new ParameterBag([CommonParams::PARAMETER_TOTAL => count($attachments)])
        );
    }

    public function getValidationRuleForGetAll(): ParamRuleCollection
    {
        return new ParamRuleCollection($this->getRequestIdRule());
    }

    /**
     * @OA\Post(
     *     path="/api/v2/wfo/hometown-requests/{requestId}/attachments",
     *     tags={"WFO/Home Town"},
     *     summary="Attach one document to a home-town request",
     *     description="While the request is pending or approved. PDF, PNG or JPEG as detected from the content, agreeing with the extension; at most wfo.attachment_max_mb; at most 5 per request (422). Your own record: 403.",
     *     operationId="add-wfo-hometown-request-attachment",
     *     @OA\PathParameter(name="requestId", @OA\Schema(type="integer")),
     *     @OA\RequestBody(
     *         @OA\JsonContent(
     *             type="object",
     *             required={"attachment"},
     *             @OA\Property(property="attachment", ref="#/components/schemas/Base64Attachment")
     *         )
     *     ),
     *     @OA\Response(
     *         response="200",
     *         description="Success",
     *         @OA\JsonContent(
     *             @OA\Property(property="data", ref="#/components/schemas/Wfo-AttachmentModel"),
     *             @OA\Property(property="meta", type="object")
     *         )
     *     ),
     *     @OA\Response(response="403", ref="#/components/responses/ForbiddenResponse"),
     *     @OA\Response(response="404", ref="#/components/responses/RecordNotFound")
     * )
     *
     * @inheritDoc
     */
    public function create(): EndpointResourceResult
    {
        $request = $this->getHometownRequest(true);
        $file = $this->getRequestParams()->getAttachment(RequestParams::PARAM_TYPE_BODY, self::PARAMETER_ATTACHMENT);
        return new EndpointResourceResult(
            WfoAttachmentModel::class,
            $this->getAttachmentService()->addHometownAttachment(
                $request,
                $file->getFilename(),
                (string)$file->getContent(),
                $this->isHrWrite()
            )
        );
    }

    public function getValidationRuleForCreate(): ParamRuleCollection
    {
        return new ParamRuleCollection(
            $this->getRequestIdRule(),
            new ParamRule(
                self::PARAMETER_ATTACHMENT,
                new Rule(Rules::BASE_64_ATTACHMENT, [
                    WfoExceptionAttachmentAPI::CLIENT_TYPES,
                    array_keys(AttachmentService::TYPES),
                    null,
                    null,
                    true,
                    $this->getAttachmentService()->getMaxBytes(),
                ])
            ),
        );
    }

    /**
     * @OA\Delete(
     *     path="/api/v2/wfo/hometown-requests/{requestId}/attachments",
     *     tags={"WFO/Home Town"},
     *     summary="Remove documents while the request is pending or approved",
     *     operationId="delete-wfo-hometown-request-attachments",
     *     @OA\PathParameter(name="requestId", @OA\Schema(type="integer")),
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
        $request = $this->getHometownRequest(true);
        $ids = $this->getAttachmentService()->deleteHometownAttachments(
            $request,
            $this->getRequestParams()->getArray(RequestParams::PARAM_TYPE_BODY, CommonParams::PARAMETER_IDS),
            $this->isHrWrite()
        );
        return new EndpointResourceResult(ArrayModel::class, $ids);
    }

    public function getValidationRuleForDelete(): ParamRuleCollection
    {
        return new ParamRuleCollection(
            $this->getRequestIdRule(),
            new ParamRule(CommonParams::PARAMETER_IDS, new Rule(Rules::INT_ARRAY)),
        );
    }

    protected function getRequestId(): int
    {
        return $this->getRequestParams()->getInt(RequestParams::PARAM_TYPE_ATTRIBUTE, self::PARAMETER_REQUEST_ID);
    }

    private function getRequestIdRule(): ParamRule
    {
        return new ParamRule(self::PARAMETER_REQUEST_ID, new Rule(Rules::POSITIVE));
    }
}
