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

use OpenApi\Annotations as OA;
use OrangeHRM\Core\Api\V2\Serializer\Normalizable;

/**
 * Fork patch (WFO)
 * @OA\Schema(
 *     schema="Wfo-MySummaryModel",
 *     type="object",
 *     @OA\Property(property="goLiveDate", type="string", format="date", nullable=true),
 *     @OA\Property(property="started", type="boolean"),
 *     @OA\Property(
 *         property="policy",
 *         type="object",
 *         nullable=true,
 *         @OA\Property(property="name", type="string"),
 *         @OA\Property(property="period", type="string", enum={"W", "M", "Q"}),
 *         @OA\Property(property="scheduleType", type="string", enum={"FIXED", "FLEX", "BLOCK"}),
 *         @OA\Property(property="requiredDays", type="integer")
 *     ),
 *     @OA\Property(property="exempt", type="boolean"),
 *     @OA\Property(
 *         property="upcoming",
 *         type="object",
 *         nullable=true,
 *         description="The next assignment after today",
 *         @OA\Property(property="policyName", type="string", nullable=true),
 *         @OA\Property(property="exempt", type="boolean"),
 *         @OA\Property(property="effectiveFrom", type="string", format="date")
 *     ),
 *     @OA\Property(
 *         property="schedule",
 *         type="object",
 *         nullable=true,
 *         @OA\Property(property="weekdays", type="array", @OA\Items(type="string")),
 *         @OA\Property(property="effectiveFrom", type="string", format="date")
 *     ),
 *     @OA\Property(
 *         property="clientPosting",
 *         type="object",
 *         nullable=true,
 *         @OA\Property(property="clientName", type="string"),
 *         @OA\Property(property="fromDate", type="string", format="date"),
 *         @OA\Property(property="toDate", type="string", format="date", nullable=true)
 *     ),
 *     @OA\Property(property="showOtherRequestsLink", type="boolean"),
 *     @OA\Property(
 *         property="currentPeriod",
 *         type="object",
 *         nullable=true,
 *         @OA\Property(property="periodStart", type="string", format="date"),
 *         @OA\Property(property="periodEnd", type="string", format="date"),
 *         @OA\Property(property="required", type="integer"),
 *         @OA\Property(property="achieved", type="integer"),
 *         @OA\Property(property="excused", type="integer"),
 *         @OA\Property(property="madeUp", type="integer"),
 *         @OA\Property(property="openMisses", type="integer"),
 *         @OA\Property(property="violations", type="integer"),
 *         @OA\Property(property="status", type="string", enum={"IN_PROGRESS", "COMPLIANT", "VIOLATION", "NOT_EVALUATED"})
 *     ),
 *     @OA\Property(
 *         property="previousPeriod",
 *         type="object",
 *         nullable=true,
 *         @OA\Property(property="periodStart", type="string", format="date"),
 *         @OA\Property(property="periodEnd", type="string", format="date"),
 *         @OA\Property(property="required", type="integer"),
 *         @OA\Property(property="achieved", type="integer"),
 *         @OA\Property(property="excused", type="integer"),
 *         @OA\Property(property="madeUp", type="integer"),
 *         @OA\Property(property="openMisses", type="integer"),
 *         @OA\Property(property="violations", type="integer"),
 *         @OA\Property(property="status", type="string", enum={"IN_PROGRESS", "COMPLIANT", "VIOLATION", "NOT_EVALUATED"})
 *     ),
 *     @OA\Property(
 *         property="upcomingDays",
 *         type="array",
 *         description="Expected (NOT_YET) dates in the next 28 days",
 *         @OA\Items(type="string", format="date")
 *     ),
 *     @OA\Property(
 *         property="openMakeUps",
 *         type="array",
 *         @OA\Items(
 *             type="object",
 *             @OA\Property(property="date", type="string", format="date"),
 *             @OA\Property(property="windowEnd", type="string", format="date", nullable=true)
 *         )
 *     ),
 *     @OA\Property(property="resultsAsOf", type="string", format="date", description="Last evaluated date")
 * )
 */
class WfoMySummaryModel implements Normalizable
{
    private array $summary;

    public function __construct(array $summary)
    {
        $this->summary = $summary;
    }

    public function toArray(): array
    {
        return $this->summary;
    }
}
