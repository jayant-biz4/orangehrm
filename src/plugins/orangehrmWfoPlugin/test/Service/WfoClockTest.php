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

use DateTime;
use DateTimeImmutable;
use DateTimeZone;
use OrangeHRM\Core\Service\DateTimeHelperService;
use OrangeHRM\Framework\Services;
use OrangeHRM\Tests\Util\KernelTestCase;
use OrangeHRM\Wfo\Service\WfoClock;

/**
 * @group Wfo
 * @group Service
 */
class WfoClockTest extends KernelTestCase
{
    public function testTodayUsesIndiaDate(): void
    {
        $helper = $this->getMockBuilder(DateTimeHelperService::class)
            ->onlyMethods(['getNow'])
            ->getMock();
        $helper->method('getNow')
            ->willReturn(new DateTime('2026-12-31 20:00:00', new DateTimeZone('UTC')));
        $this->createKernelWithMockServices([Services::DATETIME_HELPER_SERVICE => $helper]);

        $today = (new WfoClock())->today();

        $this->assertEquals('2027-01-01 00:00:00', $today->format('Y-m-d H:i:s'));
        $this->assertEquals(WfoClock::TIMEZONE, $today->getTimezone()->getName());
    }

    public function testToLocalDate(): void
    {
        $local = (new WfoClock())->toLocalDate(new DateTimeImmutable('2026-12-31T19:00:00Z'));

        $this->assertEquals('2027-01-01', $local->format('Y-m-d'));
    }
}
