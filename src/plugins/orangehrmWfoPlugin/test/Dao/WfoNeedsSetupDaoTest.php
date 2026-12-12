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
use OrangeHRM\Entity\AttendanceRecord;
use OrangeHRM\Entity\Country;
use OrangeHRM\Entity\Employee;
use OrangeHRM\Entity\EmployeeTerminationRecord;
use OrangeHRM\Entity\JobTitle;
use OrangeHRM\Entity\Location;
use OrangeHRM\Entity\User;
use OrangeHRM\Entity\WfoAssignment;
use OrangeHRM\Entity\WfoClientPosting;
use OrangeHRM\Entity\WfoHistory;
use OrangeHRM\Entity\WfoJobTitleDefault;
use OrangeHRM\Entity\WfoPolicy;
use OrangeHRM\Entity\WfoPolicyVersion;
use OrangeHRM\Entity\WfoSchedule;
use OrangeHRM\Tests\Util\KernelTestCase;
use OrangeHRM\Tests\Util\TestDataService;
use OrangeHRM\Wfo\Dao\WfoNeedsSetupDao;
use OrangeHRM\Wfo\Dto\WfoNeedsSetupSearchFilterParams;

/**
 * @group Wfo
 * @group Dao
 */
class WfoNeedsSetupDaoTest extends KernelTestCase
{
    private WfoNeedsSetupDao $dao;

    protected function setUp(): void
    {
        TestDataService::populate(
            Config::get(Config::PLUGINS_DIR) . '/orangehrmWfoPlugin/test/fixtures/WfoNeedsSetup.yaml'
        );
        $this->dao = new WfoNeedsSetupDao();
    }

    protected function tearDown(): void
    {
        TestDataService::truncateSpecificTables([
            AttendanceRecord::class,
            WfoClientPosting::class,
            WfoSchedule::class,
            WfoAssignment::class,
            WfoJobTitleDefault::class,
            WfoPolicyVersion::class,
            WfoPolicy::class,
            WfoHistory::class,
            User::class,
            Location::class,
            Country::class,
            Employee::class,
            EmployeeTerminationRecord::class,
            JobTitle::class,
        ]);
        parent::tearDown();
    }

    private function rows(?string $reason = null): array
    {
        $params = new WfoNeedsSetupSearchFilterParams();
        $params->setReason($reason);
        $rows = [];
        foreach ($this->dao->getNeedsSetup($params, new DateTime('2026-12-12')) as $row) {
            $rows[$row['empNumber']] = $row;
        }
        return $rows;
    }

    public function testEachReasonAndSetUpEmployeesAbsent(): void
    {
        $rows = $this->rows();
        $expected = [
            10 => ['NO_POLICY'],
            12 => ['NO_VALID_SCHEDULE'],
            13 => ['NO_VALID_SCHEDULE'],
            14 => ['INACTIVE_POLICY'],
            15 => ['DIFFERS_FROM_JOB_TITLE_DEFAULT'],
            16 => ['NO_LOCATION'],
            17 => ['NOT_SEEN_ON_DEVICE'],
            20 => ['DIFFERS_FROM_JOB_TITLE_DEFAULT'],
        ];
        $this->assertEqualsCanonicalizing(array_keys($expected), array_keys($rows));
        foreach ($expected as $empNumber => $reasons) {
            $this->assertEquals($reasons, $rows[$empNumber]['reasons'], "employee $empNumber");
        }
        $this->assertEquals(
            ['empNumber' => 10, 'name' => 'Nina Policyless', 'employeeId' => 'E010', 'reasons' => ['NO_POLICY']],
            $rows[10]
        );
    }

    public function testExemptEmployeeNeverSeenOnDeviceIsNotFlagged(): void
    {
        $this->assertArrayNotHasKey(22, $this->rows());
        $this->assertArrayNotHasKey(22, $this->rows('NOT_SEEN_ON_DEVICE'));
    }

    public function testFilterByReason(): void
    {
        $this->assertEquals([14], array_keys($this->rows('INACTIVE_POLICY')));
        $this->assertEqualsCanonicalizing([12, 13], array_keys($this->rows('NO_VALID_SCHEDULE')));
    }

    public function testSortedByLastNameThenFirstName(): void
    {
        $params = new WfoNeedsSetupSearchFilterParams();
        $this->assertEquals(
            [13, 15, 20, 14, 16, 12, 10, 17],
            array_column($this->dao->getNeedsSetup($params, new DateTime('2026-12-12')), 'empNumber')
        );
    }

    public function testPostingTodayExcludesNoPolicyButNotOtherReasons(): void
    {
        $this->assertArrayNotHasKey(11, $this->rows('NO_POLICY'));
        $this->assertArrayHasKey(10, $this->rows('NO_POLICY'));
    }
}
