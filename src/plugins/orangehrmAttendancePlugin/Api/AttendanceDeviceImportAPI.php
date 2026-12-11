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

namespace OrangeHRM\Attendance\Api;

use DateTime;
use DateTimeZone;
use Exception;
use OrangeHRM\Attendance\Service\AttendanceDeviceImportService;
use OrangeHRM\Core\Api\V2\CollectionEndpoint;
use OrangeHRM\Core\Api\V2\Endpoint;
use OrangeHRM\Core\Api\V2\EndpointResourceResult;
use OrangeHRM\Core\Api\V2\EndpointResult;
use OrangeHRM\Core\Api\V2\Model\ArrayModel;
use OrangeHRM\Core\Api\V2\RequestParams;
use OrangeHRM\Core\Api\V2\Validator\ParamRule;
use OrangeHRM\Core\Api\V2\Validator\ParamRuleCollection;
use OrangeHRM\Core\Api\V2\Validator\Rule;
use OrangeHRM\Core\Api\V2\Validator\Rules;
use OrangeHRM\Core\Traits\ORM\EntityManagerHelperTrait;

/**
 * Fork patch (eSSL device import), see docs/fork-attendance-device-import.md.
 *
 * POST raw punches from the attendance device:
 * {"timezone": "Asia/Kolkata", "dayStartsAt": "08:00",
 *  "punches": [{"empCode": "1123", "timestamp": "2026-12-07T11:46:00"}]}
 * Re-sending punches is safe: each day's record is rebuilt from every punch seen so far.
 */
class AttendanceDeviceImportAPI extends Endpoint implements CollectionEndpoint
{
    use EntityManagerHelperTrait;

    public const PARAMETER_TIMEZONE = 'timezone';
    public const PARAMETER_DAY_STARTS_AT = 'dayStartsAt';
    public const PARAMETER_PUNCHES = 'punches';
    public const PARAMETER_EMP_CODE = 'empCode';
    public const PARAMETER_TIMESTAMP = 'timestamp';
    public const PARAM_RULE_MAX_PUNCHES = 1000;
    public const PARAM_RULE_EMP_CODE_MAX_LENGTH = 50;

    private ?AttendanceDeviceImportService $deviceImportService = null;

    /**
     * @return AttendanceDeviceImportService
     */
    public function getDeviceImportService(): AttendanceDeviceImportService
    {
        return $this->deviceImportService ??= new AttendanceDeviceImportService();
    }

    /**
     * @inheritDoc
     */
    public function create(): EndpointResult
    {
        $timezone = new DateTimeZone(
            $this->getRequestParams()->getString(RequestParams::PARAM_TYPE_BODY, self::PARAMETER_TIMEZONE)
        );
        $dayStartsAt = $this->getRequestParams()->getString(RequestParams::PARAM_TYPE_BODY, self::PARAMETER_DAY_STARTS_AT);
        $punches = $this->getRequestParams()->getArray(RequestParams::PARAM_TYPE_BODY, self::PARAMETER_PUNCHES);

        $this->beginTransaction();
        try {
            $result = $this->getDeviceImportService()->import($punches, $timezone, $dayStartsAt);
            $this->commitTransaction();
        } catch (Exception $e) {
            $this->rollBackTransaction();
            throw $e;
        }
        return new EndpointResourceResult(ArrayModel::class, $result);
    }

    /**
     * @inheritDoc
     */
    public function getValidationRuleForCreate(): ParamRuleCollection
    {
        return new ParamRuleCollection(
            new ParamRule(self::PARAMETER_TIMEZONE, new Rule(Rules::TIMEZONE_NAME)),
            new ParamRule(
                self::PARAMETER_DAY_STARTS_AT,
                new Rule(Rules::REGEX, ['/^([01][0-9]|2[0-3]):[0-5][0-9]$/'])
            ),
            new ParamRule(
                self::PARAMETER_PUNCHES,
                new Rule(Rules::ARRAY_TYPE),
                new Rule(Rules::CALLBACK, [[$this, 'isValidPunchList']])
            )
        );
    }

    /**
     * @param mixed $punches
     * @return bool
     */
    public function isValidPunchList($punches): bool
    {
        if (!is_array($punches) || count($punches) === 0 || count($punches) > self::PARAM_RULE_MAX_PUNCHES) {
            return false;
        }
        foreach ($punches as $punch) {
            if (!is_array($punch)
                || !is_string($punch[self::PARAMETER_EMP_CODE] ?? null)
                || !is_string($punch[self::PARAMETER_TIMESTAMP] ?? null)
            ) {
                return false;
            }
            $empCode = $punch[self::PARAMETER_EMP_CODE];
            if (trim($empCode) !== $empCode || $empCode === ''
                || mb_strlen($empCode) > self::PARAM_RULE_EMP_CODE_MAX_LENGTH
            ) {
                return false;
            }
            $format = AttendanceDeviceImportService::TIMESTAMP_FORMAT;
            $timestamp = DateTime::createFromFormat('!' . $format, $punch[self::PARAMETER_TIMESTAMP]);
            if ($timestamp === false || $timestamp->format($format) !== $punch[self::PARAMETER_TIMESTAMP]) {
                return false;
            }
        }
        return true;
    }

    /**
     * @inheritDoc
     */
    public function getAll(): EndpointResult
    {
        throw $this->getNotImplementedException();
    }

    /**
     * @inheritDoc
     */
    public function getValidationRuleForGetAll(): ParamRuleCollection
    {
        throw $this->getNotImplementedException();
    }

    /**
     * @inheritDoc
     */
    public function delete(): EndpointResult
    {
        throw $this->getNotImplementedException();
    }

    /**
     * @inheritDoc
     */
    public function getValidationRuleForDelete(): ParamRuleCollection
    {
        throw $this->getNotImplementedException();
    }
}
