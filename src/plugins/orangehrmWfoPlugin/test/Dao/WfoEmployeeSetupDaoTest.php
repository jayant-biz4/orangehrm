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

namespace OrangeHRM\Tests\Wfo\Dao;

use DateTime;
use OrangeHRM\Config\Config;
use OrangeHRM\Entity\WfoSchedule;
use OrangeHRM\Entity\Employee;
use OrangeHRM\Entity\WfoAssignment;
use OrangeHRM\Entity\WfoClientPosting;
use OrangeHRM\Entity\WfoHistory;
use OrangeHRM\Entity\WfoPolicy;
use OrangeHRM\Entity\WfoPolicyVersion;
use OrangeHRM\Tests\Util\TestCase;
use OrangeHRM\Tests\Util\TestDataService;
use OrangeHRM\Wfo\Dao\WfoEmployeeSetupDao;

/**
 * @group Wfo
 * @group Dao
 */
class WfoEmployeeSetupDaoTest extends TestCase
{
    private WfoEmployeeSetupDao $dao;

    protected function setUp(): void
    {
        $this->dao = new WfoEmployeeSetupDao();
        TestDataService::populate(
            Config::get(Config::PLUGINS_DIR) . '/orangehrmWfoPlugin/test/fixtures/WfoSetup.yaml'
        );
    }

    protected function tearDown(): void
    {
        TestDataService::truncateSpecificTables([
            WfoClientPosting::class,
            WfoSchedule::class,
            WfoAssignment::class,
            WfoPolicyVersion::class,
            WfoPolicy::class,
            WfoHistory::class,
            Employee::class,
        ]);
    }

    public function testGetAssignmentOnPicksLatestEffective(): void
    {
        $this->assertEquals(2, $this->dao->getAssignmentOn(1, new DateTime('2027-01-05'))->getId());
        $this->assertEquals(1, $this->dao->getAssignmentOn(1, new DateTime('2026-12-31'))->getId());
        $this->assertNull($this->dao->getAssignmentOn(1, new DateTime('2026-12-06')));
    }

    public function testGetScheduleOnPicksLatestEffective(): void
    {
        $this->assertEquals(2, $this->dao->getScheduleOn(1, new DateTime('2027-01-05'))->getId());
        $this->assertEquals(1, $this->dao->getScheduleOn(1, new DateTime('2026-12-31'))->getId());
    }

    public function testGetAssignmentsAndSchedulesNewestFirst(): void
    {
        $this->assertEquals([2, 1], array_map(fn ($a) => $a->getId(), $this->dao->getAssignments(1)));
        $this->assertEquals([2, 1], array_map(fn ($s) => $s->getId(), $this->dao->getSchedules(1)));
    }

    public function testPostingsOverlappingOpenEnded(): void
    {
        $postings = $this->dao->getPostingsOverlapping(1, new DateTime('2027-03-01'), new DateTime('2027-03-05'));
        $this->assertEquals([2], array_map(fn ($p) => $p->getId(), $postings));
        $this->assertCount(
            0,
            $this->dao->getPostingsOverlapping(1, new DateTime('2027-03-01'), new DateTime('2027-03-05'), 2)
        );
    }

    public function testPostingsOverlappingClosedRange(): void
    {
        $postings = $this->dao->getPostingsOverlapping(1, new DateTime('2026-12-31'), new DateTime('2027-01-11'));
        $this->assertEquals([1, 2], array_map(fn ($p) => $p->getId(), $postings));
        $this->assertCount(0, $this->dao->getPostingsOverlapping(1, new DateTime('2027-01-01'), new DateTime('2027-01-10')));
    }

    public function testWeekdaysRoundTrip(): void
    {
        $weekdays = WfoSchedule::weekdaysFromNames(['Tue', 'Thu']);
        $this->assertEquals(10, $weekdays);

        $schedule = (new WfoSchedule())->setWeekdays($weekdays);
        $this->assertEquals(['Tue', 'Thu'], $schedule->getWeekdayNames());
    }
}
