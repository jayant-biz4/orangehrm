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
use OrangeHRM\Core\Api\V2\EndpointResourceResult;
use OrangeHRM\Core\Api\V2\EndpointResult;
use OrangeHRM\Core\Api\V2\Model\ArrayModel;
use OrangeHRM\Core\Api\V2\RequestParams;
use OrangeHRM\Core\Api\V2\Validator\ParamRule;
use OrangeHRM\Core\Api\V2\Validator\ParamRuleCollection;
use OrangeHRM\Core\Api\V2\Validator\Rule;
use OrangeHRM\Core\Api\V2\Validator\Rules;
use OrangeHRM\Wfo\Service\ScheduleUploadService;

/**
 * Fork patch (WFO)
 * Schedule spreadsheet upload: POST checks the file, PUT saves it
 */
class WfoScheduleUploadAPI extends Endpoint implements CrudEndpoint
{
    public const PARAMETER_FILE = 'file';
    public const PARAMETER_UPLOAD_ID = 'uploadId';
    public const PARAMETER_SAVE_VALID_ROWS = 'saveValidRows';

    public const MAX_FILE_SIZE = 2 * 1024 * 1024;
    public const FILE_EXTENSIONS = ['csv', 'xlsx'];
    // What browsers send for .csv and .xlsx
    public const FILE_TYPES = [
        'text/csv',
        'application/csv',
        'text/plain',
        'application/vnd.ms-excel',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'application/octet-stream',
        '',
    ];

    private ?ScheduleUploadService $scheduleUploadService = null;

    public function getScheduleUploadService(): ScheduleUploadService
    {
        return $this->scheduleUploadService ??= new ScheduleUploadService();
    }

    /**
     * @OA\Post(
     *     path="/api/v2/wfo/schedule-uploads",
     *     tags={"WFO/Schedules"},
     *     summary="Check a schedule upload",
     *     description="Reads the file (.xlsx or .csv, at most 2 MB, 2,000 rows) and checks every row without saving. Columns:
     *         Employee Id, Policy (name or Exempt), Weekdays, Client, Client from, Client to, Effective from.",
     *     operationId="check-wfo-schedule-upload",
     *     @OA\RequestBody(
     *         @OA\JsonContent(
     *             type="object",
     *             @OA\Property(property="file", ref="#/components/schemas/Base64Attachment"),
     *             required={"file"}
     *         )
     *     ),
     *     @OA\Response(
     *         response="200",
     *         description="Success: uploadId (valid for an hour) and each row with its errors",
     *         @OA\JsonContent(
     *             @OA\Property(
     *                 property="data",
     *                 type="object",
     *                 @OA\Property(property="uploadId", type="string", nullable=true),
     *                 @OA\Property(property="fileName", type="string"),
     *                 @OA\Property(property="fileError", type="string", nullable=true, description="Why the file can't be read; then no uploadId"),
     *                 @OA\Property(property="rows", type="array", @OA\Items(type="object"))
     *             )
     *         )
     *     ),
     *     @OA\Response(response="422", description="Not a .xlsx or .csv attachment of up to 2 MB")
     * )
     *
     * @inheritDoc
     */
    public function create(): EndpointResourceResult
    {
        $file = $this->getRequestParams()->getAttachment(RequestParams::PARAM_TYPE_BODY, self::PARAMETER_FILE);
        return new EndpointResourceResult(
            ArrayModel::class,
            $this->getScheduleUploadService()->upload(basename($file->getFilename()), (string)$file->getContent())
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
                    [self::FILE_TYPES, self::FILE_EXTENSIONS, 100, null, true, self::MAX_FILE_SIZE]
                )
            ),
        );
    }

    /**
     * @OA\Put(
     *     path="/api/v2/wfo/schedule-uploads",
     *     tags={"WFO/Schedules"},
     *     summary="Save a checked schedule upload",
     *     description="Checks every row again and saves each valid row (policy, schedule and posting together).
     *         When rows have errors, saves only with saveValidRows true. Audited.",
     *     operationId="save-wfo-schedule-upload",
     *     @OA\RequestBody(
     *         @OA\JsonContent(
     *             type="object",
     *             @OA\Property(property="uploadId", type="string"),
     *             @OA\Property(property="saveValidRows", type="boolean"),
     *             required={"uploadId"}
     *         )
     *     ),
     *     @OA\Response(response="200", description="Success: each row with its errors and whether it was saved"),
     *     @OA\Response(response="404", ref="#/components/responses/RecordNotFound"),
     *     @OA\Response(response="422", description="Rows have errors and saveValidRows is not true")
     * )
     *
     * @inheritDoc
     */
    public function update(): EndpointResourceResult
    {
        $params = $this->getRequestParams();
        return new EndpointResourceResult(
            ArrayModel::class,
            $this->getScheduleUploadService()->save(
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
