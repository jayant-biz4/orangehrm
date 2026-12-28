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

use OrangeHRM\Attendance\Service\AttendanceQueryService;
use OrangeHRM\Core\Api\CommonParams;
use OrangeHRM\Core\Api\V2\CollectionEndpoint;
use OrangeHRM\Core\Api\V2\Endpoint;
use OrangeHRM\Core\Api\V2\EndpointCollectionResult;
use OrangeHRM\Core\Api\V2\EndpointResourceResult;
use OrangeHRM\Core\Api\V2\Exception\NotImplementedException;
use OrangeHRM\Core\Api\V2\ParameterBag;
use OrangeHRM\Core\Api\V2\RequestParams;
use OrangeHRM\Core\Api\V2\Validator\ParamRule;
use OrangeHRM\Core\Api\V2\Validator\ParamRuleCollection;
use OrangeHRM\Core\Api\V2\Validator\Rule;
use OrangeHRM\Core\Api\V2\Validator\Rules;
use OrangeHRM\Wfo\Api\Model\WfoNeedsSetupModel;
use OrangeHRM\Wfo\Dao\WfoNeedsSetupDao;
use OrangeHRM\Wfo\Dto\WfoNeedsSetupSearchFilterParams;
use OrangeHRM\Wfo\Traits\Service\AssignmentRuleServiceTrait;
use OrangeHRM\Wfo\Traits\Service\WfoClockTrait;
use OrangeHRM\Wfo\Traits\Service\WfoSettingsServiceTrait;

/**
 * Fork patch (WFO)
 * WfoHr and WfoViewer read (data group apiv2_wfo_needs_setup).
 */
class WfoNeedsSetupAPI extends Endpoint implements CollectionEndpoint
{
    use AssignmentRuleServiceTrait;
    use WfoClockTrait;
    use WfoSettingsServiceTrait;

    public const FILTER_REASON = 'reason';

    private ?WfoNeedsSetupDao $wfoNeedsSetupDao = null;
    private ?AttendanceQueryService $attendanceQueryService = null;

    public function getWfoNeedsSetupDao(): WfoNeedsSetupDao
    {
        return $this->wfoNeedsSetupDao ??= new WfoNeedsSetupDao();
    }

    public function getAttendanceQueryService(): AttendanceQueryService
    {
        return $this->attendanceQueryService ??= new AttendanceQueryService();
    }

    /**
     * @OA\Get(
     *     path="/api/v2/wfo/needs-setup",
     *     tags={"WFO/Needs setup"},
     *     summary="List active employees that need WFO setup",
     *     operationId="list-wfo-needs-setup",
     *     @OA\Parameter(
     *         name="reason",
     *         in="query",
     *         required=false,
     *         @OA\Schema(
     *             type="string",
     *             enum={"NO_POLICY", "NO_VALID_SCHEDULE", "INACTIVE_POLICY", "DIFFERS_FROM_RULES",
     *             "NO_LOCATION", "NOT_SEEN_ON_DEVICE"}
     *         )
     *     ),
     *     @OA\Parameter(ref="#/components/parameters/limit"),
     *     @OA\Parameter(ref="#/components/parameters/offset"),
     *     @OA\Response(
     *         response="200",
     *         description="Success",
     *         @OA\JsonContent(
     *             @OA\Property(property="data", type="array", @OA\Items(ref="#/components/schemas/Wfo-NeedsSetupModel")),
     *             @OA\Property(
     *                 property="meta",
     *                 type="object",
     *                 @OA\Property(property="total", type="integer"),
     *                 @OA\Property(
     *                     property="presenceSourceActive",
     *                     description="False: no office presence source is active, so NOT_SEEN_ON_DEVICE is not given",
     *                     type="boolean"
     *                 )
     *             )
     *         )
     *     )
     * )
     *
     * @inheritDoc
     */
    public function getAll(): EndpointCollectionResult
    {
        $filterParams = new WfoNeedsSetupSearchFilterParams();
        $this->setSortingAndPaginationParams($filterParams);
        $filterParams->setReason(
            $this->getRequestParams()->getStringOrNull(RequestParams::PARAM_TYPE_QUERY, self::FILTER_REASON)
        );
        // Presence is judged only while a configured source can record punches
        $settingsService = $this->getWfoSettingsService();
        $presenceSourceActive = $settingsService->hasActivePresenceSource();
        $seenEmpNumbers = $presenceSourceActive
            ? $this->getAttendanceQueryService()->getEmpNumbersWithRecordsFromSources(
                $settingsService->getPresenceSources()
            )
            : null;
        $outcomes = $this->getAssignmentRuleService()->getExpectedOutcomes();
        $rows = $this->getWfoNeedsSetupDao()->getNeedsSetup(
            $filterParams,
            $this->getWfoClock()->today(),
            $seenEmpNumbers,
            array_map(
                fn (array $outcome) => $outcome['policy'] === null ? null : $outcome['policy']->getId(),
                $outcomes
            )
        );
        // What the rules give each row: why an employee fits a policy, or that nothing decides for them
        foreach ($rows as &$row) {
            $outcome = $outcomes[$row['empNumber']] ?? null;
            $row['rulesGive'] = $outcome === null ? null : [
                'policyName' => $outcome['policy'] === null ? null : $outcome['policy']->getName(),
                'exempt' => $outcome['policy'] === null,
                'rule' => $outcome['rule'] === null ? null : $outcome['rule']->getSortOrder(),
            ];
        }
        unset($row);
        $total = count($rows);
        // Paging comes after the reason filter, so the total is the filtered count
        $page = $filterParams->getLimit() > 0
            ? array_slice($rows, $filterParams->getOffset(), $filterParams->getLimit())
            : array_slice($rows, $filterParams->getOffset());
        return new EndpointCollectionResult(
            WfoNeedsSetupModel::class,
            $page,
            new ParameterBag([
                CommonParams::PARAMETER_TOTAL => $total,
                'presenceSourceActive' => $presenceSourceActive,
            ])
        );
    }

    public function getValidationRuleForGetAll(): ParamRuleCollection
    {
        return new ParamRuleCollection(
            $this->getValidationDecorator()->notRequiredParamRule(
                new ParamRule(self::FILTER_REASON, new Rule(Rules::IN, [WfoNeedsSetupDao::REASONS]))
            ),
            ...$this->getSortingAndPaginationParamsRules([], true)
        );
    }

    /**
     * @inheritDoc
     */
    public function create(): EndpointResourceResult
    {
        throw new NotImplementedException();
    }

    /**
     * @inheritDoc
     */
    public function getValidationRuleForCreate(): ParamRuleCollection
    {
        throw new NotImplementedException();
    }

    /**
     * @inheritDoc
     */
    public function delete(): EndpointResourceResult
    {
        throw new NotImplementedException();
    }

    /**
     * @inheritDoc
     */
    public function getValidationRuleForDelete(): ParamRuleCollection
    {
        throw new NotImplementedException();
    }
}
