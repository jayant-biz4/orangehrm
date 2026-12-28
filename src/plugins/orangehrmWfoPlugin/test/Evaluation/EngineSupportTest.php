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

namespace OrangeHRM\Tests\Wfo\Evaluation;

use PHPUnit\Framework\TestCase;
use OrangeHRM\Wfo\Evaluation\EngineSupport;

/**
 * Fork patch (WFO)
 * @group Wfo
 */
class EngineSupportTest extends TestCase
{
    /**
     * Mon-Fri full, Sat half, Sun off; 2027-01-18 is a Monday
     */
    public function testCountWorkDays(): void
    {
        $workWeek = [1 => 0, 2 => 0, 3 => 0, 4 => 0, 5 => 0, 6 => 4, 7 => 8];
        $this->assertSame(5, EngineSupport::countWorkDays($workWeek, '2027-01-18', '2027-01-22'));
        // a half day counts
        $this->assertSame(6, EngineSupport::countWorkDays($workWeek, '2027-01-18', '2027-01-24'));
        $this->assertSame(0, EngineSupport::countWorkDays($workWeek, '2027-01-24', '2027-01-24'));
        // across a month end: Fri, Sat (half), Mon, Tue
        $this->assertSame(4, EngineSupport::countWorkDays($workWeek, '2027-01-29', '2027-02-02'));
        // an empty range, and a missing work week (nothing works)
        $this->assertSame(0, EngineSupport::countWorkDays($workWeek, '2027-01-19', '2027-01-18'));
        $this->assertSame(0, EngineSupport::countWorkDays([], '2027-01-18', '2027-01-22'));
    }
}
