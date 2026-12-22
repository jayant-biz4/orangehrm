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

namespace OrangeHRM\Leave\Exception;

use Exception;

class LeaveAllocationServiceException extends Exception
{
    /**
     * @return static
     */
    public static function overlappingLeavesFound(): self
    {
        return new self('Overlapping Leave Request Found');
    }

    /**
     * @return static
     */
    public static function workShiftLengthExceeded(): self
    {
        return new self('Work Shift Length Exceeded');
    }

    /**
     * @return static
     */
    public static function leaveBalanceExceeded(): self
    {
        return new self('Leave Balance Exceeded');
    }

    /**
     * @return static
     */
    public static function leaveQuotaWillExceed(): self
    {
        return new self('Leave Quota will Exceed');
    }

    /**
     * @return static
     */
    public static function noWorkingDaysSelected(): self
    {
        return new self('Failed to Submit: No Working Days Selected');
    }

    /**
     * @return static
     */
    public static function cannotApplyLeaveBeyondMaxAllowedLeavePeriodEndDate(string $endDate): self
    {
        return new self("Cannot Apply Leave Beyond $endDate");
    }

    /**
     * @return static
     */
    public static function cannotAssignLeaveBeyondMaxAllowedLeavePeriodEndDate(string $endDate): self
    {
        return new self("Cannot Assign Leave Beyond $endDate");
    }

    // Fork patch (leave policy rules), see docs/fork-leave-policy.md

    /**
     * @return static
     */
    public static function casualLeaveMonthlyLimitExceeded(int $maxDays): self
    {
        return new self("Casual leave is limited to $maxDays days per month");
    }

    /**
     * @return static
     */
    public static function casualLeaveNotForVacation(): self
    {
        return new self('Please use EL if you want long duration leaves. Casual leaves are meant to be used for urgent work etc.');
    }

    /**
     * @return static
     */
    public static function datedLeaveOutsideWindow(string $leaveTypeName, string $window): self
    {
        return new self("$leaveTypeName can only be taken on $window");
    }

    /**
     * @return static
     */
    public static function workAnniversaryLeaveOutsideYear(string $leaveTypeName, string $from, string $to): self
    {
        return new self("$leaveTypeName can only be taken from $from to $to");
    }

    /**
     * @return static
     */
    public static function datedLeaveSourceDateMissing(string $leaveTypeName, string $dateName): self
    {
        return new self("$leaveTypeName: no $dateName on record");
    }

    /**
     * @return static
     */
    public static function optionalLeaveNotOnOptionalHoliday(): self
    {
        return new self('Optional Holiday leave can only be taken on a declared optional holiday');
    }
}
