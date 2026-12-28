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

namespace OrangeHRM\Wfo\Evaluation;

/**
 * Fork patch (WFO)
 *
 * One `ohrm_wfo_day_result` row without id, employee, snapshots and evaluated_at. Dates 'Y-m-d', times 'H:i:s'.
 */
final class DayResult
{
    public string $date;
    public ?int $policyVersionId = null;
    public string $expected;
    public bool $makeupNamed = false;
    public string $status;
    public ?string $reason = null;
    public ?string $presentSource = null;
    public bool $webPunchOnly = false;
    public ?string $deviceIn = null;
    public ?string $deviceOut = null;
    public ?string $makeupDay = null;
    public ?string $makeupFor = null;
    public ?string $windowEnd = null;
    public bool $flagNoApproval = false;
    public bool $isFinal = false;
}
