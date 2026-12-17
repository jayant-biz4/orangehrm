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
 *     @OA\Property(property="resultsAsOf", type="string", format="date", description="Last evaluated date"),
 *     @OA\Property(
 *         property="thisWeek",
 *         type="array",
 *         description="The current Monday to Sunday, work-week days only",
 *         @OA\Items(
 *             type="object",
 *             @OA\Property(property="date", type="string", format="date"),
 *             @OA\Property(property="officeDay", type="boolean"),
 *             @OA\Property(property="status", type="string", nullable=true, description="Overlaid day status"),
 *             @OA\Property(property="statusReason", type="string", nullable=true),
 *             @OA\Property(property="isToday", type="boolean")
 *         )
 *     ),
 *     @OA\Property(
 *         property="today",
 *         type="object",
 *         @OA\Property(property="date", type="string", format="date"),
 *         @OA\Property(property="officeDay", type="boolean"),
 *         @OA\Property(property="status", type="string", nullable=true, description="Overlaid day status"),
 *         @OA\Property(property="punchIn", type="string", nullable=true, description="Earliest presence today, HH:mm"),
 *         @OA\Property(
 *             property="nextOfficeDay",
 *             type="object",
 *             nullable=true,
 *             @OA\Property(property="date", type="string", format="date"),
 *             @OA\Property(property="holidayName", type="string", nullable=true)
 *         )
 *     ),
 *     @OA\Property(
 *         property="upcomingOfficeDays",
 *         type="array",
 *         description="The next 8 expected days after today with named make-up dates, ascending",
 *         @OA\Items(
 *             type="object",
 *             @OA\Property(property="date", type="string", format="date"),
 *             @OA\Property(property="kind", type="string", enum={"OFFICE", "MAKEUP"}),
 *             @OA\Property(
 *                 property="holiday",
 *                 type="object",
 *                 nullable=true,
 *                 @OA\Property(property="name", type="string"),
 *                 @OA\Property(property="half", type="boolean")
 *             ),
 *             @OA\Property(
 *                 property="optionalHoliday",
 *                 type="object",
 *                 nullable=true,
 *                 @OA\Property(property="name", type="string")
 *             ),
 *             @OA\Property(
 *                 property="exception",
 *                 type="object",
 *                 nullable=true,
 *                 description="The active (pending or approved) exception on the date",
 *                 @OA\Property(property="id", type="integer"),
 *                 @OA\Property(property="status", type="string")
 *             )
 *         )
 *     ),
 *     @OA\Property(
 *         property="missedDays",
 *         type="array",
 *         description="The last 6 expected days up to the last evaluated date that are missed, made up, a violation or waived, newest first",
 *         @OA\Items(
 *             type="object",
 *             @OA\Property(property="date", type="string", format="date"),
 *             @OA\Property(property="status", type="string", enum={"MISSED_OPEN", "MADE_UP", "VIOLATION", "EXCUSED"}),
 *             @OA\Property(property="windowEnd", type="string", format="date", nullable=true),
 *             @OA\Property(property="makeupDay", type="string", format="date", nullable=true),
 *             @OA\Property(property="flagNoApproval", type="boolean"),
 *             @OA\Property(
 *                 property="exception",
 *                 type="object",
 *                 nullable=true,
 *                 description="The active (pending or approved) exception on the date",
 *                 @OA\Property(property="id", type="integer"),
 *                 @OA\Property(property="status", type="string"),
 *                 @OA\Property(property="category", type="string")
 *             ),
 *             @OA\Property(property="canApply", type="boolean", description="No active exception and within the backdate window"),
 *             @OA\Property(property="canEdit", type="boolean", description="The exception is pending")
 *         )
 *     )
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
