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
use OrangeHRM\Entity\Employee;
use OrangeHRM\Entity\WfoAssignment;
use OrangeHRM\Entity\WfoClientPosting;
use OrangeHRM\Entity\WfoHistory;
use OrangeHRM\Entity\WfoPolicy;
use OrangeHRM\Entity\WfoPolicyVersion;
use OrangeHRM\Entity\WfoSchedule;
use OrangeHRM\Tests\Util\TestCase;
use OrangeHRM\Tests\Util\TestDataService;
use OrangeHRM\Wfo\Dao\WfoPolicyDao;

/**
 * @group Wfo
 * @group Dao
 */
class WfoPolicyDaoTest extends TestCase
{
    private WfoPolicyDao $dao;

    protected function setUp(): void
    {
        $this->dao = new WfoPolicyDao();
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

    public function testGetPolicies(): void
    {
        $this->assertEquals([2, 1, 3], array_map(fn ($p) => $p->getId(), $this->dao->getPolicies()));
        $this->assertEquals([1, 3], array_map(fn ($p) => $p->getId(), $this->dao->getPolicies(true)));
    }

    public function testGetPolicyVersionOn(): void
    {
        $this->assertEquals(2, $this->dao->getPolicyVersionOn(1, new DateTime('2027-01-05'))->getId());
        $this->assertEquals(1, $this->dao->getPolicyVersionOn(1, new DateTime('2026-12-31'))->getId());
        $this->assertNull($this->dao->getPolicyVersionOn(1, new DateTime('2026-12-06')));
    }

    public function testIsPolicyInUse(): void
    {
        $this->assertTrue($this->dao->isPolicyInUse(1));
        $this->assertTrue($this->dao->isPolicyInUse(2));
        $this->assertFalse($this->dao->isPolicyInUse(3));
    }
}
