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
use OrangeHRM\Core\Api\CommonParams;
use OrangeHRM\Core\Api\V2\Endpoint;
use OrangeHRM\Core\Api\V2\EndpointResourceResult;
use OrangeHRM\Core\Api\V2\Model\ArrayModel;
use OrangeHRM\Core\Api\V2\RequestParams;
use OrangeHRM\Core\Api\V2\ResourceEndpoint;
use OrangeHRM\Core\Api\V2\Validator\ParamRule;
use OrangeHRM\Core\Api\V2\Validator\ParamRuleCollection;
use OrangeHRM\Core\Api\V2\Validator\Rule;
use OrangeHRM\Core\Api\V2\Validator\Rules;
use InvalidArgumentException;
use OrangeHRM\Core\Traits\Auth\AuthUserTrait;
use OrangeHRM\Core\Traits\LoggerTrait;
use OrangeHRM\EsslDevice\Service\EsslDeviceSettingsService;

/**
 * Fork patch (eSSL device), see docs/fork-essl-device.md.
 * The settings page of Admin > Configuration > eSSL Device. Admin only (API permission).
 */
class EsslDeviceSettingsAPI extends Endpoint implements ResourceEndpoint
{
    use LoggerTrait;
    use AuthUserTrait;

    public const PARAMETER_DAY_START = 'dayStart';
    public const PARAMETER_PUNCH_OUT_FROM = 'punchOutFrom';

    private ?EsslDeviceSettingsService $esslDeviceSettingsService = null;

    public function getEsslDeviceSettingsService(): EsslDeviceSettingsService
    {
        return $this->esslDeviceSettingsService ??= new EsslDeviceSettingsService();
    }

    /**
     * @inheritDoc
     */
    public function getOne(): EndpointResourceResult
    {
        $service = $this->getEsslDeviceSettingsService();
        $lastImportAt = $service->getLastImportAt();
        return new EndpointResourceResult(ArrayModel::class, [
            'dayStart' => $service->getDayStart(),
            'punchOutFrom' => $service->getPunchOutFrom(),
            'clients' => $service->getClientNames(),
            'lastImportAt' => $lastImportAt === null ? null : $lastImportAt->format('Y-m-d\TH:i:s\Z'),
            'syncStale' => $service->isSyncStale(new DateTime('now', new DateTimeZone('UTC'))),
            'moduleEnabled' => $service->isModuleEnabled(),
        ]);
    }

    /**
     * @inheritDoc
     */
    public function getValidationRuleForGetOne(): ParamRuleCollection
    {
        return new ParamRuleCollection(new ParamRule(CommonParams::PARAMETER_ID));
    }

    /**
     * @inheritDoc
     */
    public function update(): EndpointResourceResult
    {
        $service = $this->getEsslDeviceSettingsService();
        $dayStart = $this->getRequestParams()->getString(RequestParams::PARAM_TYPE_BODY, self::PARAMETER_DAY_START);
        $punchOutFrom = $this->getRequestParams()->getString(RequestParams::PARAM_TYPE_BODY, self::PARAMETER_PUNCH_OUT_FROM);
        $oldDayStart = $service->getDayStart();
        $oldPunchOutFrom = $service->getPunchOutFrom();
        try {
            $service->save($dayStart, $punchOutFrom);
        } catch (InvalidArgumentException $e) {
            throw $this->getInvalidParamException(self::PARAMETER_PUNCH_OUT_FROM, $e->getMessage());
        }
        // Warning level: production keeps no lower level, and this is the audit line of the change
        $this->getLogger()->warning(sprintf(
            'eSSL device settings changed by user %s: day start %s -> %s, punch out from %s -> %s',
            $this->getActingUserId(),
            $oldDayStart,
            $dayStart,
            $oldPunchOutFrom,
            $punchOutFrom
        ));
        return $this->getOne();
    }

    protected function getActingUserId(): ?int
    {
        return $this->getAuthUser()->getUserId();
    }

    /**
     * @inheritDoc
     */
    public function getValidationRuleForUpdate(): ParamRuleCollection
    {
        return new ParamRuleCollection(
            new ParamRule(CommonParams::PARAMETER_ID),
            new ParamRule(self::PARAMETER_DAY_START, new Rule(Rules::REGEX, [EsslDeviceSettingsService::TIME_PATTERN])),
            new ParamRule(self::PARAMETER_PUNCH_OUT_FROM, new Rule(Rules::REGEX, [EsslDeviceSettingsService::TIME_PATTERN]))
        );
    }

    /**
     * @inheritDoc
     */
    public function delete(): EndpointResourceResult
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
