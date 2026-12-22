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

namespace OrangeHRM\Tests\Leave\Service;

use DateTime;
use OrangeHRM\Config\Config;
use OrangeHRM\Framework\Services;
use OrangeHRM\Leave\Service\HolidayService;
use OrangeHRM\Leave\Service\LeavePolicyService;
use OrangeHRM\Leave\Service\OptionalHolidayService;
use OrangeHRM\Pim\Service\EmployeeService;
use OrangeHRM\Tests\Util\KernelTestCase;
use OrangeHRM\Tests\Util\TestDataService;

/**
 * Fork patch (leave policy rules): which optional holidays apply to an employee (real database).
 *
 * @group Leave
 * @group Service
 */
class OptionalHolidayServiceTest extends KernelTestCase
{
    protected function setUp(): void
    {
        TestDataService::populate(
            Config::get(Config::PLUGINS_DIR) . '/orangehrmLeavePlugin/test/fixtures/OptionalHolidayService.yml'
        );
        $this->createKernelWithMockServices([
            Services::HOLIDAY_SERVICE => new HolidayService(),
            Services::EMPLOYEE_SERVICE => new EmployeeService(),
        ]);
    }

    public function testOrgWideAndOwnLocationMatchOtherLocationDoesNot(): void
    {
        $dates = (new OptionalHolidayService())->getOptionalHolidayDatesForEmployee(
            1,
            new DateTime('2026-12-01'),
            new DateTime('2026-12-31')
        );
        sort($dates);
        $this->assertSame(['2026-12-21', '2026-12-22'], $dates);
    }

    public function testEmployeeWithoutLocationGetsOrgWideOnly(): void
    {
        $dates = (new OptionalHolidayService())->getOptionalHolidayDatesForEmployee(
            2,
            new DateTime('2026-12-01'),
            new DateTime('2026-12-31')
        );
        $this->assertSame(['2026-12-21'], $dates);
    }

    public function testGetOptionalHolidayPicksStatuses(): void
    {
        $picks = $this->getPicks(1);

        $this->assertSame(
            [
                ['id' => 5, 'date' => '2027-01-14', 'name' => 'Past org-wide', 'status' => 'past'],
                ['id' => 6, 'date' => '2027-04-07', 'name' => 'Colombo taken', 'status' => 'taken'],
                ['id' => 8, 'date' => '2027-07-16', 'name' => 'Org-wide pending', 'status' => 'pending'],
                ['id' => 9, 'date' => '2027-10-29', 'name' => 'Colombo available', 'status' => 'available'],
            ],
            $picks
        );
    }

    public function testGetOptionalHolidayPicksEmployeeWithoutLocation(): void
    {
        $this->assertSame([5, 8], array_column($this->getPicks(2), 'id'));
    }

    public function testGetOptionalHolidayPicksWithoutConfiguredType(): void
    {
        $picks = $this->getPicks(1, null);

        $this->assertSame(['past', 'past', 'available', 'available'], array_column($picks, 'status'));
    }

    private function getPicks(int $empNumber, ?int $optionalTypeId = 1): array
    {
        $policyService = $this->getMockBuilder(LeavePolicyService::class)
            ->onlyMethods(['getIntSetting'])
            ->getMock();
        $policyService->method('getIntSetting')->willReturn($optionalTypeId);
        $this->createKernelWithMockServices([
            Services::HOLIDAY_SERVICE => new HolidayService(),
            Services::EMPLOYEE_SERVICE => new EmployeeService(),
            LeavePolicyService::SERVICE_ID => $policyService,
        ]);
        return (new OptionalHolidayService())->getOptionalHolidayPicks(
            $empNumber,
            new DateTime('2027-01-06'),
            new DateTime('2027-12-31'),
            new DateTime('2027-06-14')
        );
    }
}
