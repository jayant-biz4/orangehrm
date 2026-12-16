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
use OrangeHRM\Core\Api\V2\Model\ArrayModel;
use OrangeHRM\Core\Api\V2\ParameterBag;
use OrangeHRM\Core\Api\V2\RequestParams;
use OrangeHRM\Core\Api\V2\Validator\ParamRule;
use OrangeHRM\Core\Api\V2\Validator\ParamRuleCollection;
use OrangeHRM\Core\Api\V2\Validator\Rule;
use OrangeHRM\Core\Api\V2\Validator\Rules;
use OrangeHRM\Entity\WfoException;
use OrangeHRM\Wfo\Api\Model\WfoAttachmentModel;
use OrangeHRM\Wfo\Service\AttachmentService;
use OrangeHRM\Wfo\Traits\Service\ExceptionServiceTrait;

/**
 * Fork patch (WFO)
 * An exception's files, one per POST as base64 JSON (T-R4), like ClaimAttachmentAPI. This class is WfoHr's
 * variant (data group apiv2_wfo_exception_attachments: WfoHr adds and removes them for exceptions raised on
 * behalf, never on their own record; WfoViewer reads); WfoMyExceptionAttachmentAPI is the owner's. Lists carry
 * metadata only; the content is served by /wfo/attachments/{id}.
 */
class WfoExceptionAttachmentAPI extends Endpoint implements CollectionEndpoint
{
    use ExceptionServiceTrait;

    public const PARAMETER_EXCEPTION_ID = 'exceptionId';
    public const PARAMETER_ATTACHMENT = 'attachment';
    /**
     * Client-sent types the request may claim; the stored type is what finfo detects
     */
    public const CLIENT_TYPES = ['application/pdf', 'image/png', 'image/jpeg', 'image/jpg', 'image/pjpeg'];

    private ?AttachmentService $attachmentService = null;

    public function getAttachmentService(): AttachmentService
    {
        return $this->attachmentService ??= new AttachmentService();
    }

    /**
     * The exception the request names, as the caller may see it (WfoHr and WfoViewer: any) and, for writes,
     * change it (WfoHr: not their own)
     */
    protected function getException(bool $write): WfoException
    {
        $service = $this->getExceptionService();
        $exception = $service->getException($this->getExceptionId());
        if ($write) {
            $service->assertNotOwnRecord($exception);
        }
        return $exception;
    }

    /**
     * @OA\Get(
     *     path="/api/v2/wfo/exceptions/{exceptionId}/attachments",
     *     tags={"WFO/Exceptions"},
     *     summary="List an exception's attachments (metadata only)",
     *     operationId="list-wfo-exception-attachments",
     *     @OA\PathParameter(name="exceptionId", @OA\Schema(type="integer")),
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
        $attachments = $this->getAttachmentService()->getExceptionAttachments($this->getException(false));
        return new EndpointCollectionResult(
            WfoAttachmentModel::class,
            $attachments,
            new ParameterBag([CommonParams::PARAMETER_TOTAL => count($attachments)])
        );
    }

    public function getValidationRuleForGetAll(): ParamRuleCollection
    {
        return new ParamRuleCollection($this->getExceptionIdRule());
    }

    /**
     * @OA\Post(
     *     path="/api/v2/wfo/exceptions/{exceptionId}/attachments",
     *     tags={"WFO/Exceptions"},
     *     summary="Attach one file to an exception",
     *     description="Only while the exception is pending. PDF, PNG or JPEG as detected from the content, agreeing with the extension; at most wfo.attachment_max_mb; at most 5 per exception (422).",
     *     operationId="add-wfo-exception-attachment",
     *     @OA\PathParameter(name="exceptionId", @OA\Schema(type="integer")),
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
        $exception = $this->getException(true);
        $file = $this->getRequestParams()->getAttachment(RequestParams::PARAM_TYPE_BODY, self::PARAMETER_ATTACHMENT);
        return new EndpointResourceResult(
            WfoAttachmentModel::class,
            $this->getAttachmentService()->addExceptionAttachment(
                $exception,
                $file->getFilename(),
                (string)$file->getContent()
            )
        );
    }

    public function getValidationRuleForCreate(): ParamRuleCollection
    {
        return new ParamRuleCollection(
            $this->getExceptionIdRule(),
            new ParamRule(
                self::PARAMETER_ATTACHMENT,
                new Rule(Rules::BASE_64_ATTACHMENT, [
                    self::CLIENT_TYPES,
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
     *     path="/api/v2/wfo/exceptions/{exceptionId}/attachments",
     *     tags={"WFO/Exceptions"},
     *     summary="Remove attachments while the exception is pending",
     *     operationId="delete-wfo-exception-attachments",
     *     @OA\PathParameter(name="exceptionId", @OA\Schema(type="integer")),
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
        $exception = $this->getException(true);
        $ids = $this->getAttachmentService()->deleteExceptionAttachments(
            $exception,
            $this->getRequestParams()->getArray(RequestParams::PARAM_TYPE_BODY, CommonParams::PARAMETER_IDS)
        );
        return new EndpointResourceResult(ArrayModel::class, $ids);
    }

    public function getValidationRuleForDelete(): ParamRuleCollection
    {
        return new ParamRuleCollection(
            $this->getExceptionIdRule(),
            new ParamRule(CommonParams::PARAMETER_IDS, new Rule(Rules::INT_ARRAY)),
        );
    }

    protected function getExceptionId(): int
    {
        return $this->getRequestParams()->getInt(RequestParams::PARAM_TYPE_ATTRIBUTE, self::PARAMETER_EXCEPTION_ID);
    }

    private function getExceptionIdRule(): ParamRule
    {
        return new ParamRule(self::PARAMETER_EXCEPTION_ID, new Rule(Rules::POSITIVE));
    }
}
