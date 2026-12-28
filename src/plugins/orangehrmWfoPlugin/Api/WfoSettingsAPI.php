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

use DateTime;
use OrangeHRM\Attendance\Source\AttendanceSourceView;
use OrangeHRM\Core\Api\CommonParams;
use OrangeHRM\Core\Api\V2\Endpoint;
use OrangeHRM\Core\Api\V2\EndpointResourceResult;
use OrangeHRM\Core\Api\V2\Exception\NotImplementedException;
use OrangeHRM\Core\Api\V2\RequestParams;
use OrangeHRM\Core\Api\V2\ResourceEndpoint;
use OrangeHRM\Core\Api\V2\Validator\ParamRule;
use OrangeHRM\Core\Api\V2\Validator\ParamRuleCollection;
use OrangeHRM\Core\Api\V2\Validator\Rule;
use OrangeHRM\Core\Api\V2\Validator\Rules;
use OrangeHRM\Wfo\Api\Model\WfoSettingsModel;
use OrangeHRM\Wfo\Service\WfoSettingsService;
use OrangeHRM\Wfo\Traits\Service\WfoClockTrait;
use OrangeHRM\Wfo\Traits\Service\WfoSettingsServiceTrait;

/**
 * Fork patch (WFO)
 */
class WfoSettingsAPI extends Endpoint implements ResourceEndpoint
{
    use WfoSettingsServiceTrait;
    use WfoClockTrait;

    public const PARAMETER_EFFECTIVE_FROM = 'effectiveFrom';
    public const PARAMETER_GO_LIVE_DATE = 'goLiveDate';
    public const PARAMETER_MAKEUP_WEEKS = 'makeupWeeks';
    public const PARAMETER_ALLOW_MAKEUP_BEFORE = 'allowMakeupBefore';
    public const PARAMETER_SETTLING_WORK_DAYS = 'settlingWorkDays';
    public const PARAMETER_HALF_DAY_EXCUSES = 'halfDayExcuses';
    public const PARAMETER_EXCEPTION_BACKDATE_DAYS = 'exceptionBackdateDays';
    public const PARAMETER_ATTACHMENT_MAX_MB = 'attachmentMaxMb';
    public const PARAMETER_HOMETOWN_VISIBILITY = 'hometownVisibility';
    public const PARAMETER_HOMETOWN_WARN_DAYS = 'hometownWarnDays';
    public const PARAMETER_BLOCK_MIN_DAYS = 'blockMinDays';
    public const PARAMETER_BLOCK_PLAN_DEADLINE_DAYS = 'blockPlanDeadlineDays';
    public const PARAMETER_PRESENCE_SOURCES = 'presenceSources';

    /**
     * @OA\Get(
     *     path="/api/v2/wfo/settings",
     *     tags={"WFO/Settings"},
     *     summary="Get WFO settings",
     *     operationId="get-wfo-settings",
     *     @OA\Response(
     *         response="200",
     *         description="Success",
     *         @OA\JsonContent(
     *             @OA\Property(property="data", ref="#/components/schemas/Wfo-SettingsModel"),
     *             @OA\Property(property="meta", type="object")
     *         )
     *     )
     * )
     *
     * @inheritDoc
     */
    public function getOne(): EndpointResourceResult
    {
        $service = $this->getWfoSettingsService();
        $availableSources = array_map(
            fn (AttendanceSourceView $source) => ['key' => $source->getKey(), 'active' => $source->isActive()],
            $this->getOfficePresenceSources()
        );
        return new EndpointResourceResult(
            WfoSettingsModel::class,
            [$service->getSettings($this->getWfoClock()->today()), $availableSources, $service->hasActivePresenceSource()]
        );
    }

    /**
     * @return AttendanceSourceView[] active or not
     */
    private function getOfficePresenceSources(): array
    {
        return $this->getWfoSettingsService()->getAttendanceSourceService()->getSources(false, true);
    }

    public function getValidationRuleForGetOne(): ParamRuleCollection
    {
        return new ParamRuleCollection(
            new ParamRule(CommonParams::PARAMETER_ID),
        );
    }

    /**
     * @OA\Put(
     *     path="/api/v2/wfo/settings",
     *     tags={"WFO/Settings"},
     *     summary="Update WFO settings",
     *     description="Evaluation settings take effect from effectiveFrom (today or later). Other settings apply at once.",
     *     operationId="update-wfo-settings",
     *     @OA\RequestBody(
     *         @OA\JsonContent(
     *             type="object",
     *             required={"effectiveFrom", "makeupWeeks", "allowMakeupBefore", "settlingWorkDays", "halfDayExcuses",
     *                 "exceptionBackdateDays", "attachmentMaxMb", "hometownVisibility", "hometownWarnDays",
     *             "blockMinDays", "blockPlanDeadlineDays"},
     *             @OA\Property(property="effectiveFrom", type="string", format="date"),
     *             @OA\Property(property="goLiveDate", type="string", format="date", nullable=true),
     *             @OA\Property(property="makeupWeeks", type="integer"),
     *             @OA\Property(property="allowMakeupBefore", type="boolean"),
     *             @OA\Property(property="settlingWorkDays", type="integer"),
     *             @OA\Property(property="halfDayExcuses", type="boolean"),
     *             @OA\Property(property="exceptionBackdateDays", type="integer"),
     *             @OA\Property(property="attachmentMaxMb", type="integer"),
     *             @OA\Property(property="hometownVisibility", type="string", enum={"link", "approvers_only"}),
     *             @OA\Property(property="hometownWarnDays", type="integer"),
     *             @OA\Property(property="blockMinDays", type="integer"),
     *             @OA\Property(property="blockPlanDeadlineDays", type="integer"),
     *             @OA\Property(
     *                 property="presenceSources",
     *                 description="Office presence sources; omit to keep the current ones",
     *                 type="array",
     *                 @OA\Items(type="string")
     *             )
     *         )
     *     ),
     *     @OA\Response(
     *         response="200",
     *         description="Success",
     *         @OA\JsonContent(
     *             @OA\Property(property="data", ref="#/components/schemas/Wfo-SettingsModel"),
     *             @OA\Property(property="meta", type="object")
     *         )
     *     )
     * )
     *
     * @inheritDoc
     */
    public function update(): EndpointResourceResult
    {
        $body = RequestParams::PARAM_TYPE_BODY;
        $params = $this->getRequestParams();
        $goLiveDate = $params->getDateTimeOrNull($body, self::PARAMETER_GO_LIVE_DATE);
        $presenceSources = $params->getArrayOrNull($body, self::PARAMETER_PRESENCE_SOURCES);

        $this->getWfoSettingsService()->saveSettings(
            [
                WfoSettingsService::MAKEUP_WEEKS => $params->getInt($body, self::PARAMETER_MAKEUP_WEEKS),
                WfoSettingsService::ALLOW_MAKEUP_BEFORE => $params->getBoolean(
                    $body,
                    self::PARAMETER_ALLOW_MAKEUP_BEFORE
                ) ? '1' : '0',
                WfoSettingsService::SETTLING_WORK_DAYS => $params->getInt($body, self::PARAMETER_SETTLING_WORK_DAYS),
                WfoSettingsService::HALF_DAY_EXCUSES => $params->getBoolean(
                    $body,
                    self::PARAMETER_HALF_DAY_EXCUSES
                ) ? '1' : '0',
                WfoSettingsService::CONFIG_GO_LIVE_DATE => $goLiveDate === null ? '' : $goLiveDate->format('Y-m-d'),
                WfoSettingsService::CONFIG_EXCEPTION_BACKDATE_DAYS => $params->getInt(
                    $body,
                    self::PARAMETER_EXCEPTION_BACKDATE_DAYS
                ),
                WfoSettingsService::CONFIG_ATTACHMENT_MAX_MB => $params->getInt(
                    $body,
                    self::PARAMETER_ATTACHMENT_MAX_MB
                ),
                WfoSettingsService::CONFIG_HOMETOWN_VISIBILITY => $params->getString(
                    $body,
                    self::PARAMETER_HOMETOWN_VISIBILITY
                ),
                WfoSettingsService::CONFIG_HOMETOWN_WARN_DAYS => $params->getInt(
                    $body,
                    self::PARAMETER_HOMETOWN_WARN_DAYS
                ),
                WfoSettingsService::CONFIG_BLOCK_MIN_DAYS => $params->getInt($body, self::PARAMETER_BLOCK_MIN_DAYS),
                WfoSettingsService::CONFIG_BLOCK_PLAN_DEADLINE_DAYS => $params->getInt(
                    $body,
                    self::PARAMETER_BLOCK_PLAN_DEADLINE_DAYS
                ),
            ] + ($presenceSources === null ? [] : [
                WfoSettingsService::CONFIG_PRESENCE_SOURCES => $this->getWfoSettingsService()
                    ->normalisePresenceSources($presenceSources),
            ]),
            $params->getDateTime($body, self::PARAMETER_EFFECTIVE_FROM)
        );
        return $this->getOne();
    }

    public function getValidationRuleForUpdate(): ParamRuleCollection
    {
        return new ParamRuleCollection(
            new ParamRule(CommonParams::PARAMETER_ID),
            $this->getValidationDecorator()->requiredParamRule(
                new ParamRule(
                    self::PARAMETER_EFFECTIVE_FROM,
                    new Rule(Rules::API_DATE),
                    new Rule(Rules::CALLBACK, [
                        fn (string $date) => $date >= $this->getWfoClock()->today()->format('Y-m-d')
                    ])
                )
            ),
            $this->getValidationDecorator()->notRequiredParamRule(
                new ParamRule(
                    self::PARAMETER_GO_LIVE_DATE,
                    new Rule(Rules::API_DATE),
                    new Rule(Rules::CALLBACK, [
                        fn (string $date) => (new DateTime($date))->format('N') === '1'
                    ])
                )
            ),
            $this->getIntRule(self::PARAMETER_MAKEUP_WEEKS, 1, 8),
            $this->getValidationDecorator()->requiredParamRule(
                new ParamRule(self::PARAMETER_ALLOW_MAKEUP_BEFORE, new Rule(Rules::BOOL_TYPE))
            ),
            $this->getIntRule(self::PARAMETER_SETTLING_WORK_DAYS, 0, 10),
            $this->getValidationDecorator()->requiredParamRule(
                new ParamRule(self::PARAMETER_HALF_DAY_EXCUSES, new Rule(Rules::BOOL_TYPE))
            ),
            $this->getIntRule(self::PARAMETER_EXCEPTION_BACKDATE_DAYS, 0, 365),
            $this->getIntRule(self::PARAMETER_ATTACHMENT_MAX_MB, 1, 10),
            $this->getValidationDecorator()->requiredParamRule(
                new ParamRule(
                    self::PARAMETER_HOMETOWN_VISIBILITY,
                    new Rule(Rules::IN, [[
                        WfoSettingsService::HOMETOWN_VISIBILITY_LINK,
                        WfoSettingsService::HOMETOWN_VISIBILITY_APPROVERS_ONLY,
                    ]])
                )
            ),
            $this->getIntRule(self::PARAMETER_HOMETOWN_WARN_DAYS, 1, 365),
            $this->getIntRule(self::PARAMETER_BLOCK_MIN_DAYS, 1, 20),
            $this->getIntRule(self::PARAMETER_BLOCK_PLAN_DEADLINE_DAYS, 0, 60),
            $this->getValidationDecorator()->notRequiredParamRule(
                new ParamRule(
                    self::PARAMETER_PRESENCE_SOURCES,
                    new Rule(Rules::ARRAY_TYPE),
                    new Rule(Rules::CALLBACK, [fn (array $keys) => $this->isValidPresenceSources($keys)])
                )
            ),
        );
    }

    /**
     * A non-empty list of office presence source keys
     */
    private function isValidPresenceSources(array $keys): bool
    {
        $available = array_map(
            fn (AttendanceSourceView $source) => $source->getKey(),
            $this->getOfficePresenceSources()
        );
        if ($keys === []) {
            return false;
        }
        foreach ($keys as $key) {
            if (!is_string($key) || !in_array($key, $available, true)) {
                return false;
            }
        }
        return true;
    }

    private function getIntRule(string $key, int $min, int $max): ParamRule
    {
        return $this->getValidationDecorator()->requiredParamRule(
            new ParamRule($key, new Rule(Rules::INT_TYPE), new Rule(Rules::BETWEEN, [$min, $max]))
        );
    }

    public function delete(): EndpointResourceResult
    {
        throw new NotImplementedException();
    }

    public function getValidationRuleForDelete(): ParamRuleCollection
    {
        throw new NotImplementedException();
    }
}
