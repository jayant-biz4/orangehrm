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

namespace OrangeHRM\Tests\Wfo\Service;

use DateTimeImmutable;
use OrangeHRM\Tests\Util\TestCase;
use OrangeHRM\Wfo\Service\WfoPeriod;

/**
 * @group Wfo
 * @group Service
 */
class WfoPeriodTest extends TestCase
{
    public function testIsPeriodStart(): void
    {
        $this->assertTrue(WfoPeriod::isPeriodStart('W', new DateTimeImmutable('2027-01-04')));
        $this->assertFalse(WfoPeriod::isPeriodStart('W', new DateTimeImmutable('2027-01-05')));
        $this->assertTrue(WfoPeriod::isPeriodStart('M', new DateTimeImmutable('2027-02-01')));
        $this->assertFalse(WfoPeriod::isPeriodStart('M', new DateTimeImmutable('2027-02-02')));
        $this->assertTrue(WfoPeriod::isPeriodStart('Q', new DateTimeImmutable('2027-04-01')));
        $this->assertTrue(WfoPeriod::isPeriodStart('Q', new DateTimeImmutable('2027-10-01')));
        $this->assertFalse(WfoPeriod::isPeriodStart('Q', new DateTimeImmutable('2027-02-01')));
    }

    public function testPeriodStart(): void
    {
        $this->assertEquals('2027-01-04', WfoPeriod::periodStart('W', new DateTimeImmutable('2027-01-10'))->format('Y-m-d'));
        $this->assertEquals('2027-02-01', WfoPeriod::periodStart('M', new DateTimeImmutable('2027-02-17'))->format('Y-m-d'));
        $this->assertEquals('2027-01-01', WfoPeriod::periodStart('Q', new DateTimeImmutable('2027-03-31'))->format('Y-m-d'));
        $this->assertEquals('2027-10-01', WfoPeriod::periodStart('Q', new DateTimeImmutable('2027-12-31'))->format('Y-m-d'));
    }

    public function testPeriodEnd(): void
    {
        $this->assertEquals('2027-01-10', WfoPeriod::periodEnd('W', new DateTimeImmutable('2027-01-06'))->format('Y-m-d'));
        $this->assertEquals('2027-02-28', WfoPeriod::periodEnd('M', new DateTimeImmutable('2027-02-10'))->format('Y-m-d'));
        $this->assertEquals('2027-03-31', WfoPeriod::periodEnd('Q', new DateTimeImmutable('2027-02-10'))->format('Y-m-d'));
        $this->assertEquals('2027-12-31', WfoPeriod::periodEnd('Q', new DateTimeImmutable('2027-12-31'))->format('Y-m-d'));
    }
}
