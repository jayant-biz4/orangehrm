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
use OrangeHRM\Entity\EmployeeTerminationRecord;
use OrangeHRM\Entity\WfoAssignment;
use OrangeHRM\Entity\WfoClientPosting;
use OrangeHRM\Entity\WfoHistory;
use OrangeHRM\Entity\WfoPolicy;
use OrangeHRM\Entity\WfoPolicyVersion;
use OrangeHRM\Core\Traits\ORM\EntityManagerHelperTrait;
use OrangeHRM\Tests\Util\TestCase;
use OrangeHRM\Tests\Util\TestDataService;
use OrangeHRM\Wfo\Dao\WfoEmployeeSetupDao;
use OrangeHRM\Wfo\Dto\WfoAssignmentSearchFilterParams;

/**
 * @group Wfo
 * @group Dao
 */
class WfoEmployeeSetupDaoTest extends TestCase
{
    use EntityManagerHelperTrait;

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
            EmployeeTerminationRecord::class,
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

    public function testAssignmentListIsByNameThenNewestFirstAndSkipsPastEmployees(): void
    {
        $ids = fn (WfoAssignmentSearchFilterParams $params) => array_map(
            fn (WfoAssignment $assignment) => $assignment->getId(),
            $this->dao->getAssignmentList($params)
        );
        $params = new WfoAssignmentSearchFilterParams();
        $this->assertEquals([2, 1, 3], $ids($params));
        $this->assertEquals(3, $this->dao->getAssignmentListCount($params));
        $params->setLimit(1);
        $params->setOffset(1);
        $this->assertEquals([1], $ids($params));

        $connection = $this->getEntityManager()->getConnection();
        $connection->executeStatement(
            "INSERT INTO ohrm_emp_termination (emp_number, termination_date) VALUES (1, '2026-11-30')"
        );
        $connection->executeStatement(
            'UPDATE hs_hr_employee SET termination_id = LAST_INSERT_ID() WHERE emp_number = 1'
        );
        $this->assertEquals([3], $ids(new WfoAssignmentSearchFilterParams()));
        $this->assertEquals(1, $this->dao->getAssignmentListCount(new WfoAssignmentSearchFilterParams()));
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
