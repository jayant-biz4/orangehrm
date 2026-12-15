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
 * One `ohrm_wfo_period_result` row without id, employee, snapshots and evaluated_at. Dates 'Y-m-d'.
 */
final class PeriodResult
{
    public string $periodStart;
    public string $periodEnd;
    public ?int $policyVersionId = null;
    public int $required = 0;
    public int $achieved = 0;
    public int $excused = 0;
    public int $madeUp = 0;
    public int $openMisses = 0;
    public int $violations = 0;
    public int $noApprovalFlags = 0;
    public ?int $coverage = null;
    public ?string $pace = null;
    public string $status;
    public bool $isFinal = false;
}
