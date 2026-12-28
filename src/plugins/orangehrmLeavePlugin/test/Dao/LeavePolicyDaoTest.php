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

namespace OrangeHRM\Tests\Leave\Dao;

use DateTime;
use OrangeHRM\Config\Config;
use OrangeHRM\Leave\Dao\LeavePolicyDao;
use OrangeHRM\Tests\Util\TestCase;
use OrangeHRM\Tests\Util\TestDataService;

/**
 * Fork patch (leave policy rules)
 *
 * @group Leave
 * @group Dao
 */
class LeavePolicyDaoTest extends TestCase
{
    protected function setUp(): void
    {
        TestDataService::populate(
            Config::get(Config::PLUGINS_DIR) . '/orangehrmLeavePlugin/test/fixtures/LeavePolicyDao.yml'
        );
    }

    public function testActiveLeaveDaysCountPendingScheduledTakenOnly(): void
    {
        $rows = (new LeavePolicyDao())->getActiveLeaveDays(1, 1, new DateTime('2026-12-01'), new DateTime('2026-12-31'));

        // Rejected (-1), cancelled (0), weekend and holiday rows, other types, other employees and
        // dates outside the range are left out
        $this->assertSame(
            [['2026-12-03', 0.5], ['2026-12-04', 1.0], ['2026-12-07', 1.0]],
            array_map(static fn (array $row) => [$row['date']->format('Y-m-d'), $row['lengthDays']], $rows)
        );
    }

    public function testGetOptionalLeaveStatusByDate(): void
    {
        $map = (new LeavePolicyDao())->getOptionalLeaveStatusByDate(
            1,
            3,
            new DateTime('2027-01-01'),
            new DateTime('2027-12-31')
        );

        // Cancelled and other-type leaves are left out
        $this->assertSame(['2027-04-07' => 3, '2027-07-16' => 1], $map);
    }
}
