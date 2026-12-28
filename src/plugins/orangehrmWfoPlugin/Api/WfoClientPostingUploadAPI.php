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
use OrangeHRM\Core\Api\V2\EndpointResult;
use OrangeHRM\Core\Api\V2\EndpointResourceResult;
use OrangeHRM\Core\Api\V2\Model\ArrayModel;
use OrangeHRM\Core\Api\V2\RequestParams;
use OrangeHRM\Core\Api\V2\Validator\ParamRule;
use OrangeHRM\Core\Api\V2\Validator\ParamRuleCollection;
use OrangeHRM\Core\Api\V2\Validator\Rule;
use OrangeHRM\Core\Api\V2\Validator\Rules;
use OrangeHRM\Wfo\Service\PostingUploadService;

/**
 * Fork patch (WFO)
 * Client postings by file (WfoHr only): POST checks a file without saving, PUT saves its valid rows
 */
class WfoClientPostingUploadAPI extends Endpoint implements CrudEndpoint
{
    public const PARAMETER_FILE = 'file';
    public const PARAMETER_UPLOAD_ID = 'uploadId';
    public const PARAMETER_SAVE_VALID_ROWS = 'saveValidRows';

    private ?PostingUploadService $postingUploadService = null;

    public function getPostingUploadService(): PostingUploadService
    {
        return $this->postingUploadService ??= new PostingUploadService();
    }

    /**
     * @OA\Post(
     *     path="/api/v2/wfo/client-posting-uploads",
     *     tags={"WFO/Schedules"},
     *     summary="Check a client postings upload",
     *     description="Reads the file (.xlsx or .csv, at most 2 MB, 2,000 rows; columns Employee Id, Client, From, To,
     *         optional Note; Name is ignored) and checks every row without saving. A row overlapping existing
     *         postings of the employee is a warning: it lists what each overlapped posting becomes (DELETE, END,
     *         START, SPLIT). The rows are kept for an hour, for the uploader only.",
     *     operationId="check-wfo-client-posting-upload",
     *     @OA\RequestBody(
     *         @OA\JsonContent(
     *             type="object",
     *             @OA\Property(property="file", ref="#/components/schemas/Base64Attachment"),
     *             required={"file"}
     *         )
     *     ),
     *     @OA\Response(
     *         response="200",
     *         description="uploadId (null with fileError when the file can't be read), counts {total, valid,
     *             warnings, errors} and rows {line, employeeId, empNumber, name, clientName, fromDate, toDate, note,
     *             errors[], overwrites[], status OK|WARNING|ERROR}",
     *         @OA\JsonContent(@OA\Property(property="data", type="object"))
     *     )
     * )
     *
     * @inheritDoc
     */
    public function create(): EndpointResourceResult
    {
        $file = $this->getRequestParams()->getAttachment(RequestParams::PARAM_TYPE_BODY, self::PARAMETER_FILE);
        return new EndpointResourceResult(
            ArrayModel::class,
            $this->getPostingUploadService()->check(basename($file->getFilename()), (string)$file->getContent())
        );
    }

    public function getValidationRuleForCreate(): ParamRuleCollection
    {
        return new ParamRuleCollection(
            new ParamRule(CommonParams::PARAMETER_ID),
            new ParamRule(
                self::PARAMETER_FILE,
                new Rule(
                    Rules::BASE_64_ATTACHMENT,
                    [
                        WfoScheduleUploadAPI::FILE_TYPES,
                        WfoScheduleUploadAPI::FILE_EXTENSIONS,
                        100,
                        null,
                        true,
                        WfoScheduleUploadAPI::MAX_FILE_SIZE,
                    ]
                )
            ),
        );
    }

    /**
     * @OA\Put(
     *     path="/api/v2/wfo/client-posting-uploads",
     *     tags={"WFO/Schedules"},
     *     summary="Save a checked client postings upload",
     *     description="Checks the rows again and saves each valid one with its overwrites. With rows in error,
     *         saveValidRows must be true (422). 404 when the upload expired, was saved or is someone else's.",
     *     operationId="save-wfo-client-posting-upload",
     *     @OA\RequestBody(
     *         @OA\JsonContent(
     *             type="object",
     *             @OA\Property(property="uploadId", type="string"),
     *             @OA\Property(property="saveValidRows", type="boolean", default=false),
     *             required={"uploadId"}
     *         )
     *     ),
     *     @OA\Response(
     *         response="200",
     *         description="counts {total, saved, failed} and rows (as checked, with saved)",
     *         @OA\JsonContent(@OA\Property(property="data", type="object"))
     *     ),
     *     @OA\Response(response="404", ref="#/components/responses/RecordNotFound")
     * )
     *
     * @inheritDoc
     */
    public function update(): EndpointResourceResult
    {
        $params = $this->getRequestParams();
        return new EndpointResourceResult(
            ArrayModel::class,
            $this->getPostingUploadService()->save(
                $params->getString(RequestParams::PARAM_TYPE_BODY, self::PARAMETER_UPLOAD_ID),
                $params->getBoolean(RequestParams::PARAM_TYPE_BODY, self::PARAMETER_SAVE_VALID_ROWS, false)
            )
        );
    }

    public function getValidationRuleForUpdate(): ParamRuleCollection
    {
        return new ParamRuleCollection(
            new ParamRule(CommonParams::PARAMETER_ID),
            new ParamRule(self::PARAMETER_UPLOAD_ID, new Rule(Rules::REGEX, ['/^[0-9a-f]{32}$/'])),
            $this->getValidationDecorator()->notRequiredParamRule(
                new ParamRule(self::PARAMETER_SAVE_VALID_ROWS, new Rule(Rules::BOOL_TYPE))
            ),
        );
    }

    public function getAll(): EndpointResult
    {
        throw $this->getNotImplementedException();
    }

    public function getValidationRuleForGetAll(): ParamRuleCollection
    {
        throw $this->getNotImplementedException();
    }

    public function getOne(): EndpointResult
    {
        throw $this->getNotImplementedException();
    }

    public function getValidationRuleForGetOne(): ParamRuleCollection
    {
        throw $this->getNotImplementedException();
    }

    public function delete(): EndpointResult
    {
        throw $this->getNotImplementedException();
    }

    public function getValidationRuleForDelete(): ParamRuleCollection
    {
        throw $this->getNotImplementedException();
    }
}
