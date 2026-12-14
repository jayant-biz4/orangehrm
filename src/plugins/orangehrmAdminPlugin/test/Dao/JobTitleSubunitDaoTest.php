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

namespace OrangeHRM\Tests\Admin\Dao;

use OrangeHRM\Admin\Dao\JobTitleSubunitDao;
use OrangeHRM\Config\Config;
use OrangeHRM\Entity\Employee;
use OrangeHRM\Entity\EmployeeTerminationRecord;
use OrangeHRM\Entity\JobTitle;
use OrangeHRM\Entity\JobTitleSubunit;
use OrangeHRM\Entity\Subunit;
use OrangeHRM\Entity\TerminationReason;
use OrangeHRM\Tests\Util\TestCase;
use OrangeHRM\Tests\Util\TestDataService;

/**
 * Fork patch (job title sub-units)
 * @group Admin
 * @group Dao
 */
class JobTitleSubunitDaoTest extends TestCase
{
    private JobTitleSubunitDao $dao;

    protected function setUp(): void
    {
        $this->dao = new JobTitleSubunitDao();
        TestDataService::truncateSpecificTables([
            JobTitleSubunit::class,
            Employee::class,
            EmployeeTerminationRecord::class,
            TerminationReason::class,
            JobTitle::class,
            Subunit::class,
        ]);
        TestDataService::populate(
            Config::get(Config::PLUGINS_DIR) . '/orangehrmAdminPlugin/test/fixtures/JobTitleSubunitDao.yml'
        );
    }

    public function testIsAllowed(): void
    {
        // Developer is used in Engineering and Backend
        $this->assertTrue($this->dao->isAllowed(1, 2));
        $this->assertTrue($this->dao->isAllowed(1, 3));
        $this->assertFalse($this->dao->isAllowed(1, 4));
        $this->assertFalse($this->dao->isAllowed(1, 1));
        // Clerk has no sub-units: used everywhere
        $this->assertTrue($this->dao->isAllowed(2, 4));
        $this->assertTrue($this->dao->isAllowed(2, 1));
    }

    public function testGetAllowedSubunitIdsByJobTitle(): void
    {
        $allowed = $this->dao->getAllowedSubunitIdsByJobTitle();
        ksort($allowed);
        sort($allowed[1]);
        $this->assertSame([1 => [2, 3], 3 => [4]], $allowed);
        $this->assertSame([3 => [4]], $this->dao->getAllowedSubunitIdsByJobTitle([3, 2]));
    }

    public function testGetEmployeesOutsideSubunits(): void
    {
        // Not the terminated employee, the one without a sub-unit, or the one in Backend
        $this->assertSame(
            [2],
            array_map(fn (Employee $employee) => $employee->getEmpNumber(), $this->dao->getEmployeesOutsideSubunits(1))
        );
        $this->assertSame([], $this->dao->getEmployeesOutsideSubunits(2));
    }

    public function testSaveJobTitleWithSubunits(): void
    {
        $jobTitle = $this->getEntityReference(JobTitle::class, 1);
        $this->dao->saveJobTitleWithSubunits($jobTitle, [4, 3, 4]);
        $this->assertSame(['Backend', 'Sales'], $this->subunitNames(1));

        // null keeps them
        $this->dao->saveJobTitleWithSubunits($jobTitle, null);
        $this->assertSame(['Backend', 'Sales'], $this->subunitNames(1));

        // empty removes them: used everywhere again
        $this->dao->saveJobTitleWithSubunits($jobTitle, []);
        $this->assertSame([], $this->subunitNames(1));
        $this->assertTrue($this->dao->isAllowed(1, 4));
    }

    /**
     * @return string[]
     */
    private function subunitNames(int $jobTitleId): array
    {
        return array_map(fn (Subunit $subunit) => $subunit->getName(), $this->dao->getSubunits($jobTitleId));
    }
}
