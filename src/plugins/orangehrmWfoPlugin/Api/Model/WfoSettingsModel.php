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

namespace OrangeHRM\Wfo\Api\Model;

use OrangeHRM\Core\Api\V2\Serializer\ModelConstructorArgsAwareInterface;
use OrangeHRM\Core\Api\V2\Serializer\Normalizable;
use OrangeHRM\Wfo\Service\WfoSettingsService;

/**
 * Fork patch (WFO)
 *
 * @OA\Schema(
 *     schema="Wfo-SettingsModel",
 *     type="object",
 *     @OA\Property(property="goLiveDate", type="string", format="date", nullable=true),
 *     @OA\Property(property="makeupWeeks", type="integer"),
 *     @OA\Property(property="allowMakeupBefore", type="boolean"),
 *     @OA\Property(property="settlingWorkDays", type="integer"),
 *     @OA\Property(property="halfDayExcuses", type="boolean"),
 *     @OA\Property(property="exceptionBackdateDays", type="integer"),
 *     @OA\Property(property="attachmentMaxMb", type="integer"),
 *     @OA\Property(property="hometownVisibility", type="string", enum={"link", "approvers_only"}),
 *     @OA\Property(property="hometownWarnDays", type="integer"),
 *     @OA\Property(property="blockMinDays", type="integer"),
 *     @OA\Property(property="blockPlanDeadlineDays", type="integer")
 * )
 */
class WfoSettingsModel implements Normalizable, ModelConstructorArgsAwareInterface
{
    /**
     * @var array<string, string> see WfoSettingsService::getSettings()
     */
    private array $settings;

    /**
     * @param array<string, string> $settings
     */
    public function __construct(array $settings)
    {
        $this->settings = $settings;
    }

    public function toArray(): array
    {
        $s = $this->settings;
        return [
            'goLiveDate' => $s[WfoSettingsService::CONFIG_GO_LIVE_DATE] === '' ? null
                : $s[WfoSettingsService::CONFIG_GO_LIVE_DATE],
            'makeupWeeks' => (int)$s[WfoSettingsService::MAKEUP_WEEKS],
            'allowMakeupBefore' => $s[WfoSettingsService::ALLOW_MAKEUP_BEFORE] === '1',
            'settlingWorkDays' => (int)$s[WfoSettingsService::SETTLING_WORK_DAYS],
            'halfDayExcuses' => $s[WfoSettingsService::HALF_DAY_EXCUSES] === '1',
            'exceptionBackdateDays' => (int)$s[WfoSettingsService::CONFIG_EXCEPTION_BACKDATE_DAYS],
            'attachmentMaxMb' => (int)$s[WfoSettingsService::CONFIG_ATTACHMENT_MAX_MB],
            'hometownVisibility' => $s[WfoSettingsService::CONFIG_HOMETOWN_VISIBILITY],
            'hometownWarnDays' => (int)$s[WfoSettingsService::CONFIG_HOMETOWN_WARN_DAYS],
            'blockMinDays' => (int)$s[WfoSettingsService::CONFIG_BLOCK_MIN_DAYS],
            'blockPlanDeadlineDays' => (int)$s[WfoSettingsService::CONFIG_BLOCK_PLAN_DEADLINE_DAYS],
        ];
    }
}
