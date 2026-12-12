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
use OrangeHRM\Entity\WfoHistory;
use OrangeHRM\Wfo\Service\ScheduleService;

/**
 * Employee 7 on Standard (FIXED 2), 4 on Managers (FIXED 3), 2 on Monthly flex, 3 has no assignment.
 * Work week: Mon-Thu full, Fri half, Sat and Sun off.
 *
 * @group Wfo
 * @group Service
 */
class ScheduleServiceTest extends AbstractWfoEmployeeSetupTestCase
{
    private function save(int $empNumber, array $weekdays, string $from)
    {
        return (new ScheduleService())->save($empNumber, $weekdays, new DateTime($from));
    }

    public function testSaveSchedule(): void
    {
        $schedule = $this->save(7, ['Thu', 'Tue'], '2026-12-14');
        $this->assertNotNull($schedule->getId());
        $this->assertEquals(['Tue', 'Thu'], $schedule->getWeekdayNames());
        $this->assertEquals(1, $schedule->getCreatedBy()->getId());
        $this->assertEquals(1, $this->historyCount(ScheduleService::HISTORY_ENTITY, WfoHistory::ACTION_CREATE));

        // same date again replaces it
        $again = $this->save(7, ['Mon', 'Wed'], '2026-12-14');
        $this->assertEquals($schedule->getId(), $again->getId());
        $this->assertEquals(['Mon', 'Wed'], $again->getWeekdayNames());
        $this->assertEquals(1, $this->historyCount(ScheduleService::HISTORY_ENTITY, WfoHistory::ACTION_UPDATE));
    }

    public function testScheduleDateMustBeMonday(): void
    {
        $this->assertInvalid(fn () => $this->save(7, ['Tue', 'Thu'], '2026-12-15'), 'effectiveFrom');
    }

    public function testScheduleCountMustMatchVersion(): void
    {
        $this->assertInvalid(fn () => $this->save(4, ['Mon', 'Wed'], '2026-12-14'), 'weekdays');
        // a repeated day counts once
        $this->assertInvalid(fn () => $this->save(4, ['Mon', 'Wed', 'Wed'], '2026-12-14'), 'weekdays');
        $this->assertEquals(
            ['Mon', 'Wed', 'Thu'],
            $this->save(4, ['Mon', 'Wed', 'Thu'], '2026-12-14')->getWeekdayNames()
        );
    }

    public function testScheduleWeekdayMustBeWorkingDay(): void
    {
        $this->assertInvalid(fn () => $this->save(7, ['Tue', 'Sat'], '2026-12-14'), 'weekdays');
        // half day is not a full working day
        $this->assertInvalid(fn () => $this->save(7, ['Mon', 'Fri'], '2026-12-14'), 'weekdays');
        $this->assertInvalid(fn () => $this->save(7, ['Mon', 'Xyz'], '2026-12-14'), 'weekdays');
    }

    public function testScheduleNeedsFixedAssignment(): void
    {
        $this->assertInvalid(fn () => $this->save(2, ['Tue', 'Thu'], '2026-12-14'), 'effectiveFrom');
        $this->assertInvalid(fn () => $this->save(3, ['Tue', 'Thu'], '2026-12-14'), 'effectiveFrom');
        $this->assertInvalid(fn () => $this->save(99, ['Tue', 'Thu'], '2026-12-14'), 'empNumber');
    }

    public function testHrCannotChangeOwnRecords(): void
    {
        $this->assertForbidden(fn () => $this->save(1, ['Tue', 'Thu'], '2026-12-14'));
        $this->assertEquals(0, $this->historyCount(ScheduleService::HISTORY_ENTITY, WfoHistory::ACTION_CREATE));

        $this->actAs(2, 2);
        $this->assertEquals(['Tue', 'Thu'], $this->save(1, ['Tue', 'Thu'], '2026-12-14')->getWeekdayNames());
    }
}
