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

use InvalidArgumentException;
use OrangeHRM\Core\Api\CommonParams;
use OrangeHRM\Core\Api\V2\Exception\InvalidParamException;
use OrangeHRM\Core\Api\V2\CrudEndpoint;
use OrangeHRM\Core\Api\V2\Endpoint;
use OrangeHRM\Core\Api\V2\EndpointCollectionResult;
use OrangeHRM\Core\Api\V2\EndpointResourceResult;
use OrangeHRM\Core\Api\V2\EndpointResult;
use OrangeHRM\Core\Api\V2\Model\ArrayModel;
use OrangeHRM\Core\Api\V2\ParameterBag;
use OrangeHRM\Core\Api\V2\RequestParams;
use OrangeHRM\Core\Api\V2\Validator\ParamRule;
use OrangeHRM\Core\Api\V2\Validator\ParamRuleCollection;
use OrangeHRM\Core\Api\V2\Validator\Rule;
use OrangeHRM\Core\Api\V2\Validator\Rules;
use OrangeHRM\Core\Dto\FilterParams;
use OrangeHRM\Wfo\Api\Model\WfoScheduleUploadModel;
use OrangeHRM\Wfo\Exception\ScheduleFileStoreException;
use OrangeHRM\Wfo\Service\ScheduleUploadService;

/**
 * Fork patch (WFO)
 * Schedule spreadsheet uploads (WfoHr only): POST checks a file for a location + sub-unit and effective Monday, PUT
 * saves it; GET lists the saved uploads with their derived status and GET /{id} shows one with its rows
 */
class WfoScheduleUploadAPI extends Endpoint implements CrudEndpoint
{
    public const PARAMETER_FILE = 'file';
    public const PARAMETER_LOCATION_ID = 'locationId';
    public const PARAMETER_SUBUNIT_ID = 'subunitId';
    public const PARAMETER_EFFECTIVE_FROM = 'effectiveFrom';
    public const PARAMETER_UPLOAD_ID = 'uploadId';
    public const FILTER_STATUS = 'status';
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
     *     description="Reads the file (.xlsx or .csv, at most 2 MB, 2,000 rows) and checks every row without saving.
     *         Required columns: Employee Id, and either Day 1, Day 2 ... (one weekday each, as in the template) or
     *         Weekdays (such as Tue,Thu). The template's Name, Location, Sub-unit, Job title, Policy, Office days needed
     *         and Current office days are accepted and ignored. Every employee must be in the
     *         location and sub-unit (and its sub-units) and not covered by a narrower upload.",
     *     operationId="check-wfo-schedule-upload",
     *     @OA\RequestBody(
     *         @OA\JsonContent(
     *             type="object",
     *             @OA\Property(property="file", ref="#/components/schemas/Base64Attachment"),
     *             @OA\Property(property="locationId", type="integer"),
     *             @OA\Property(property="subunitId", type="integer"),
     *             @OA\Property(property="effectiveFrom", type="string", format="date", description="A Monday"),
     *             required={"file", "locationId", "subunitId", "effectiveFrom"}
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
     *     @OA\Response(response="422", description="Not a .xlsx or .csv attachment of up to 2 MB, an unknown location or sub-unit, or a date that is not a Monday")
     * )
     *
     * @inheritDoc
     */
    public function create(): EndpointResourceResult
    {
        $file = $this->getRequestParams()->getAttachment(RequestParams::PARAM_TYPE_BODY, self::PARAMETER_FILE);
        $params = $this->getRequestParams();
        return new EndpointResourceResult(
            ArrayModel::class,
            $this->getScheduleUploadService()->upload(
                basename($file->getFilename()),
                (string)$file->getContent(),
                $params->getInt(RequestParams::PARAM_TYPE_BODY, self::PARAMETER_LOCATION_ID),
                $params->getInt(RequestParams::PARAM_TYPE_BODY, self::PARAMETER_SUBUNIT_ID),
                $params->getDateTime(RequestParams::PARAM_TYPE_BODY, self::PARAMETER_EFFECTIVE_FROM)
            )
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
            new ParamRule(self::PARAMETER_LOCATION_ID, new Rule(Rules::POSITIVE)),
            new ParamRule(self::PARAMETER_SUBUNIT_ID, new Rule(Rules::POSITIVE)),
            new ParamRule(self::PARAMETER_EFFECTIVE_FROM, new Rule(Rules::API_DATE)),
        );
    }

    /**
     * @OA\Put(
     *     path="/api/v2/wfo/schedule-uploads",
     *     tags={"WFO/Schedules"},
     *     summary="Save a checked schedule upload",
     *     description="Stores the original file, records the upload and saves each valid row's schedule from the
     *         upload's date. When rows have errors, saves only with saveValidRows true. Audited. 500 when the file can't be stored (nothing is saved).",
     *     operationId="save-wfo-schedule-upload",
     *     @OA\RequestBody(
     *         @OA\JsonContent(
     *             type="object",
     *             @OA\Property(property="uploadId", type="string"),
     *             @OA\Property(property="saveValidRows", type="boolean"),
     *             required={"uploadId"}
     *         )
     *     ),
     *     @OA\Response(response="200", description="Success: {id, fileName, rows}, each row with its errors and whether it was saved"),
     *     @OA\Response(response="404", ref="#/components/responses/RecordNotFound"),
     *     @OA\Response(response="422", description="Rows have errors and saveValidRows is not true")
     * )
     *
     * @inheritDoc
     */
    public function update(): EndpointResourceResult
    {
        $params = $this->getRequestParams();
        try {
            $result = $this->getScheduleUploadService()->save(
                $params->getString(RequestParams::PARAM_TYPE_BODY, self::PARAMETER_UPLOAD_ID),
                $params->getBoolean(RequestParams::PARAM_TYPE_BODY, self::PARAMETER_SAVE_VALID_ROWS, false)
            );
        } catch (ScheduleFileStoreException $e) {
            // The file couldn't be stored; nothing was saved. A 422 so the page shows the message.
            throw new InvalidParamException(['file' => new InvalidArgumentException($e->getMessage())]);
        }
        return new EndpointResourceResult(ArrayModel::class, $result);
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

    /**
     * @OA\Get(
     *     path="/api/v2/wfo/schedule-uploads",
     *     tags={"WFO/Schedules"},
     *     summary="List the schedule uploads",
     *     description="Newest first. status=active (default): Current and Upcoming ones; all: also the Replaced ones.",
     *     operationId="list-wfo-schedule-uploads",
     *     @OA\Parameter(name="status", in="query", required=false, @OA\Schema(type="string", enum={"active", "all"})),
     *     @OA\Parameter(ref="#/components/parameters/limit"),
     *     @OA\Parameter(ref="#/components/parameters/offset"),
     *     @OA\Response(
     *         response="200",
     *         description="Success",
     *         @OA\JsonContent(
     *             @OA\Property(property="data", type="array", @OA\Items(ref="#/components/schemas/Wfo-ScheduleUploadModel")),
     *             @OA\Property(property="meta", type="object", @OA\Property(property="total", type="integer"))
     *         )
     *     )
     * )
     *
     * @inheritDoc
     */
    public function getAll(): EndpointCollectionResult
    {
        $filterParams = new FilterParams();
        $this->setSortingAndPaginationParams($filterParams);
        $result = $this->getScheduleUploadService()->getUploads(
            $this->getRequestParams()->getString(
                RequestParams::PARAM_TYPE_QUERY,
                self::FILTER_STATUS,
                ScheduleUploadService::STATUS_ACTIVE
            ),
            $filterParams->getLimit() > 0 ? $filterParams->getLimit() : PHP_INT_MAX,
            $filterParams->getOffset()
        );
        return new EndpointCollectionResult(
            WfoScheduleUploadModel::class,
            $result['items'],
            new ParameterBag([CommonParams::PARAMETER_TOTAL => $result['total']])
        );
    }

    public function getValidationRuleForGetAll(): ParamRuleCollection
    {
        return new ParamRuleCollection(
            $this->getValidationDecorator()->notRequiredParamRule(
                new ParamRule(
                    self::FILTER_STATUS,
                    new Rule(Rules::IN, [[ScheduleUploadService::STATUS_ACTIVE, ScheduleUploadService::STATUS_ALL]])
                )
            ),
            ...$this->getSortingAndPaginationParamsRules([], true)
        );
    }

    /**
     * @OA\Get(
     *     path="/api/v2/wfo/schedule-uploads/{id}",
     *     tags={"WFO/Schedules"},
     *     summary="Get a schedule upload with its rows",
     *     description="The header of the list plus rows [{line, employeeId, empNumber, name, weekdays, error, now:
     *         {status IN_FORCE|STARTS|CHANGED_BY_EDIT|CHANGED_BY_UPLOAD|NOT_SAVED, effectiveFrom, by, uploadId, scope, error}}]
     *         and counts per now status.",
     *     operationId="get-wfo-schedule-upload",
     *     @OA\PathParameter(name="id", @OA\Schema(type="integer")),
     *     @OA\Response(response="200", description="Success"),
     *     @OA\Response(response="404", ref="#/components/responses/RecordNotFound")
     * )
     *
     * @inheritDoc
     */
    public function getOne(): EndpointResourceResult
    {
        return new EndpointResourceResult(
            ArrayModel::class,
            $this->getScheduleUploadService()->getUploadDetail(
                $this->getRequestParams()->getInt(RequestParams::PARAM_TYPE_ATTRIBUTE, CommonParams::PARAMETER_ID)
            )
        );
    }

    public function getValidationRuleForGetOne(): ParamRuleCollection
    {
        return new ParamRuleCollection(new ParamRule(CommonParams::PARAMETER_ID, new Rule(Rules::POSITIVE)));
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
