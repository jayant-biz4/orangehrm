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

namespace OrangeHRM\EsslDevice\Api;

use DateTime;
use DateTimeZone;
use Exception;
use OrangeHRM\Attendance\Service\AttendanceSourceService;
use OrangeHRM\Attendance\Source\PunchOrigin;
use OrangeHRM\Attendance\Source\SourceResolver;
use OrangeHRM\Core\Api\V2\CollectionEndpoint;
use OrangeHRM\Core\Api\V2\Endpoint;
use OrangeHRM\Core\Api\V2\EndpointResourceResult;
use OrangeHRM\Core\Api\V2\EndpointResult;
use OrangeHRM\Core\Api\V2\Exception\ForbiddenException;
use OrangeHRM\Core\Api\V2\Model\ArrayModel;
use OrangeHRM\Core\Api\V2\RequestParams;
use OrangeHRM\Core\Api\V2\Validator\ParamRule;
use OrangeHRM\Core\Api\V2\Validator\ParamRuleCollection;
use OrangeHRM\Core\Api\V2\Validator\Rule;
use OrangeHRM\Core\Api\V2\Validator\Rules;
use OrangeHRM\Core\Traits\ORM\EntityManagerHelperTrait;
use OrangeHRM\EsslDevice\Service\DeviceImportService;
use OrangeHRM\EsslDevice\Service\EsslDeviceSettingsService;

/**
 * Fork patch (eSSL device), see docs/fork-essl-device.md.
 *
 * POST raw punches from the attendance device:
 * {"timezone": "Asia/Kolkata",
 *  "punches": [{"empCode": "1123", "timestamp": "2026-12-07T11:46:00"}]}
 * `dayStartsAt` (HH:MM) is optional and ignored: the work day starts at the `essl_device.day_start` setting.
 * Re-sending punches is safe: each day's record is rebuilt from every punch seen so far.
 * "presenceOnly": true (default false) writes device presence only and leaves every attendance record alone:
 * the back-fill of presence for past days.
 */
class DeviceImportAPI extends Endpoint implements CollectionEndpoint
{
    use EntityManagerHelperTrait;

    public const PARAMETER_TIMEZONE = 'timezone';
    public const PARAMETER_DAY_STARTS_AT = 'dayStartsAt';
    public const PARAMETER_PUNCHES = 'punches';
    public const PARAMETER_PRESENCE_ONLY = 'presenceOnly';
    public const PARAMETER_EMP_CODE = 'empCode';
    public const PARAMETER_TIMESTAMP = 'timestamp';
    public const PARAM_RULE_MAX_PUNCHES = 1000;
    public const PARAM_RULE_EMP_CODE_MAX_LENGTH = 50;

    /** One import at a time: per-location clients sync at the same moments */
    public const LOCK_NAME = 'essl_device_import';
    public const LOCK_TIMEOUT_SECONDS = 30;

    private ?DeviceImportService $deviceImportService = null;
    private ?AttendanceSourceService $attendanceSourceService = null;
    private ?EsslDeviceSettingsService $esslDeviceSettingsService = null;

    public function getDeviceImportService(): DeviceImportService
    {
        return $this->deviceImportService ??= new DeviceImportService();
    }

    public function getEsslDeviceSettingsService(): EsslDeviceSettingsService
    {
        return $this->esslDeviceSettingsService ??= new EsslDeviceSettingsService();
    }

    public function getAttendanceSourceService(): AttendanceSourceService
    {
        return $this->attendanceSourceService ??= new AttendanceSourceService();
    }

    /**
     * @inheritDoc
     */
    public function create(): EndpointResult
    {
        $timezone = new DateTimeZone(
            $this->getRequestParams()->getString(RequestParams::PARAM_TYPE_BODY, self::PARAMETER_TIMEZONE)
        );
        $punches = $this->getRequestParams()->getArray(RequestParams::PARAM_TYPE_BODY, self::PARAMETER_PUNCHES);
        $presenceOnly = $this->getRequestParams()->getBoolean(RequestParams::PARAM_TYPE_BODY, self::PARAMETER_PRESENCE_ONLY);
        $origin = $this->getPunchOrigin();
        // The server's setting decides: `dayStartsAt` from an old client config is accepted and ignored
        $dayStartsAt = $this->getEsslDeviceSettingsService()->getDayStart();

        $connection = $this->getEntityManager()->getConnection();
        $locked = $connection->fetchOne('SELECT GET_LOCK(?, ?)', [self::LOCK_NAME, $this->getLockTimeoutSeconds()]);
        if ((string)$locked !== '1') {
            throw $this->getBadRequestException('Another import is running, retry');
        }
        try {
            $this->beginTransaction();
            try {
                $result = $this->getDeviceImportService()->import($punches, $timezone, $dayStartsAt, $origin, $presenceOnly);
                $this->getEsslDeviceSettingsService()->recordImport(new DateTime('now', new DateTimeZone('UTC')));
                $this->commitTransaction();
            } catch (Exception $e) {
                $this->rollBackTransaction();
                throw $e;
            }
        } finally {
            $connection->fetchOne('SELECT RELEASE_LOCK(?)', [self::LOCK_NAME]);
        }
        return new EndpointResourceResult(ArrayModel::class, $result);
    }

    /**
     * Only while the eSSL device module is on, and only from the clients listed in
     * `essl_device.oauth_client_ids` (one per office location)
     * @throws ForbiddenException
     */
    protected function getPunchOrigin(): PunchOrigin
    {
        $sourceService = $this->getAttendanceSourceService();
        if (!$sourceService->isActive(DeviceImportService::SOURCE_KEY)) {
            throw $this->getForbiddenException('The eSSL device module is disabled');
        }
        $origin = (new SourceResolver($sourceService))->resolve($this->getRequest()->getHttpRequest());
        if ($origin->getSourceKey() !== DeviceImportService::SOURCE_KEY) {
            throw $this->getForbiddenException('Only eSSL device clients may import punches');
        }
        return $origin;
    }

    protected function getLockTimeoutSeconds(): int
    {
        return self::LOCK_TIMEOUT_SECONDS;
    }

    /**
     * @inheritDoc
     */
    public function getValidationRuleForCreate(): ParamRuleCollection
    {
        return new ParamRuleCollection(
            new ParamRule(self::PARAMETER_TIMEZONE, new Rule(Rules::TIMEZONE_NAME)),
            $this->getValidationDecorator()->notRequiredParamRule(
                new ParamRule(
                    self::PARAMETER_DAY_STARTS_AT,
                    new Rule(Rules::REGEX, [EsslDeviceSettingsService::TIME_PATTERN])
                )
            ),
            new ParamRule(
                self::PARAMETER_PUNCHES,
                new Rule(Rules::ARRAY_TYPE),
                new Rule(Rules::CALLBACK, [[$this, 'isValidPunchList']])
            ),
            $this->getValidationDecorator()->notRequiredParamRule(
                new ParamRule(self::PARAMETER_PRESENCE_ONLY, new Rule(Rules::BOOL_TYPE))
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
            $format = DeviceImportService::TIMESTAMP_FORMAT;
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
