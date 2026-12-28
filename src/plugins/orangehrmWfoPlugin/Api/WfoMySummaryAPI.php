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
use OrangeHRM\Core\Api\V2\Endpoint;
use OrangeHRM\Core\Api\V2\EndpointResourceResult;
use OrangeHRM\Core\Api\V2\Exception\ForbiddenException;
use OrangeHRM\Core\Api\V2\Exception\NotImplementedException;
use OrangeHRM\Core\Api\V2\ResourceEndpoint;
use OrangeHRM\Core\Api\V2\Validator\ParamRule;
use OrangeHRM\Core\Api\V2\Validator\ParamRuleCollection;
use OrangeHRM\Core\Traits\Auth\AuthUserTrait;
use OrangeHRM\Wfo\Api\Model\WfoMySummaryModel;
use OrangeHRM\Wfo\Dao\WfoEmployeeSetupDao;
use OrangeHRM\Wfo\Dao\WfoPolicyDao;
use OrangeHRM\Wfo\Service\ReportService;
use OrangeHRM\Wfo\Service\WfoSettingsService;
use OrangeHRM\Wfo\Traits\Service\MyWfoServiceTrait;
use OrangeHRM\Wfo\Traits\Service\WfoClockTrait;
use OrangeHRM\Wfo\Traits\Service\WfoSettingsServiceTrait;

/**
 * Fork patch (WFO)
 * ESS reads (data group apiv2_wfo_my_summary). Only the logged-in user's own employee is ever read.
 */
class WfoMySummaryAPI extends Endpoint implements ResourceEndpoint
{
    use AuthUserTrait;
    use MyWfoServiceTrait;
    use WfoClockTrait;
    use WfoSettingsServiceTrait;

    /**
     * Upcoming expected days shown: the next four weeks (plan ruling 6)
     */
    public const UPCOMING_DAYS = 28;

    private ?WfoEmployeeSetupDao $wfoEmployeeSetupDao = null;
    private ?WfoPolicyDao $wfoPolicyDao = null;
    private ?ReportService $reportService = null;

    public function getWfoEmployeeSetupDao(): WfoEmployeeSetupDao
    {
        return $this->wfoEmployeeSetupDao ??= new WfoEmployeeSetupDao();
    }

    public function getWfoPolicyDao(): WfoPolicyDao
    {
        return $this->wfoPolicyDao ??= new WfoPolicyDao();
    }

    public function getReportService(): ReportService
    {
        return $this->reportService ??= new ReportService();
    }

    /**
     * @OA\Get(
     *     path="/api/v2/wfo/my/summary",
     *     tags={"WFO/My WFO"},
     *     summary="The logged-in employee's WFO policy, schedule, client posting and stored results",
     *     operationId="get-wfo-my-summary",
     *     @OA\Response(
     *         response="200",
     *         description="Success",
     *         @OA\JsonContent(
     *             @OA\Property(property="data", ref="#/components/schemas/Wfo-MySummaryModel"),
     *             @OA\Property(property="meta", type="object")
     *         )
     *     ),
     *     @OA\Response(response="403", ref="#/components/responses/ForbiddenResponse")
     * )
     *
     * @inheritDoc
     */
    public function getOne(): EndpointResourceResult
    {
        $empNumber = $this->getAuthUser()->getEmpNumber();
        if ($empNumber === null) {
            throw new ForbiddenException();
        }
        $today = $this->getWfoClock()->today();
        $setupDao = $this->getWfoEmployeeSetupDao();

        $assignment = $setupDao->getAssignmentOn($empNumber, $today);
        $policy = $assignment?->getPolicy();
        $version = $policy === null ? null : $this->getWfoPolicyDao()->getPolicyVersionOn($policy->getId(), $today);
        $upcoming = $setupDao->getNextAssignmentAfter($empNumber, $today);
        $schedule = $setupDao->getScheduleOn($empNumber, $today);
        $posting = $setupDao->getPostingsOverlapping($empNumber, $today, $today)[0] ?? null;
        $goLiveDate = $this->getWfoSettingsService()->getGoLiveDate()?->format('Y-m-d');
        $reportService = $this->getReportService();
        $myWfoService = $this->getMyWfoService();
        $reportDao = $reportService->getWfoReportDao();
        $todayYmd = $today->format('Y-m-d');
        $currentPeriod = $reportDao->getPeriodResultOn($empNumber, $todayYmd);

        return new EndpointResourceResult(
            WfoMySummaryModel::class,
            [
                'goLiveDate' => $goLiveDate,
                'started' => $goLiveDate !== null && $goLiveDate <= $today->format('Y-m-d'),
                'policy' => $version === null ? null : [
                    'name' => $policy->getName(),
                    'period' => $version->getPeriod(),
                    'scheduleType' => $version->getScheduleType(),
                    'requiredDays' => $version->getRequiredDays(),
                ],
                'exempt' => $assignment !== null && $policy === null,
                // The next change, so a dated assignment shows before it starts
                'upcoming' => $upcoming === null ? null : [
                    'policyName' => $upcoming->getPolicy()?->getName(),
                    'exempt' => $upcoming->getPolicy() === null,
                    'effectiveFrom' => $upcoming->getEffectiveFrom()->format('Y-m-d'),
                ],
                'schedule' => $schedule === null ? null : [
                    'weekdays' => $schedule->getWeekdayNames(),
                    'effectiveFrom' => $schedule->getEffectiveFrom()->format('Y-m-d'),
                ],
                'clientPosting' => $posting === null ? null : [
                    'clientName' => $posting->getClientName(),
                    'fromDate' => $posting->getFromDate()->format('Y-m-d'),
                    'toDate' => $posting->getToDate()?->format('Y-m-d'),
                ],
                'showOtherRequestsLink' => $this->getWfoSettingsService()->getConfig(
                    WfoSettingsService::CONFIG_HOMETOWN_VISIBILITY
                ) === WfoSettingsService::HOMETOWN_VISIBILITY_LINK,
                // Stored results (plan ruling 6); the period rows are as of the last evaluation
                'currentPeriod' => $currentPeriod,
                'previousPeriod' => $reportDao->getLastPeriodResultBefore(
                    $empNumber,
                    $currentPeriod['periodStart'] ?? $todayYmd
                ),
                'upcomingDays' => $reportDao->getNotYetDates(
                    $empNumber,
                    $todayYmd,
                    $today->modify('+' . self::UPCOMING_DAYS . ' days')->format('Y-m-d')
                ),
                'openMakeUps' => $reportService->getOpenMakeUps($empNumber),
                'resultsAsOf' => $reportService->getAsOf(),
                // The My WFO dashboard (plan "My WFO redesign", rulings 1-4)
                'thisWeek' => $myWfoService->getThisWeek($empNumber),
                'today' => $myWfoService->getToday($empNumber),
                'upcomingOfficeDays' => $myWfoService->getUpcomingOfficeDays($empNumber),
                'missedDays' => $myWfoService->getMissedDays($empNumber),
            ]
        );
    }

    public function getValidationRuleForGetOne(): ParamRuleCollection
    {
        return new ParamRuleCollection(
            new ParamRule(CommonParams::PARAMETER_ID),
        );
    }

    public function update(): EndpointResourceResult
    {
        throw new NotImplementedException();
    }

    public function getValidationRuleForUpdate(): ParamRuleCollection
    {
        throw new NotImplementedException();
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
