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

namespace OrangeHRM\Tests\Pim\Api;

use OrangeHRM\Config\Config;
use OrangeHRM\Core\Api\CommonParams;
use OrangeHRM\Core\Api\V2\Exception\InvalidParamException;
use OrangeHRM\Core\Api\V2\RequestParams;
use OrangeHRM\Core\Service\DateTimeHelperService;
use OrangeHRM\Entity\Employee;
use OrangeHRM\Entity\JobTitle;
use OrangeHRM\Entity\JobTitleSubunit;
use OrangeHRM\Entity\Subunit;
use OrangeHRM\Framework\Services;
use OrangeHRM\Pim\Api\EmployeeJobDetailAPI;
use OrangeHRM\Pim\Service\EmployeeService;
use OrangeHRM\Tests\Util\EndpointTestCase;
use OrangeHRM\Tests\Util\TestDataService;

/**
 * Fork patch (job title sub-units): a new job title and sub-unit pair must be allowed
 * @group Pim
 * @group APIv2
 */
class EmployeeJobDetailSubunitGuardTest extends EndpointTestCase
{
    protected function setUp(): void
    {
        TestDataService::truncateSpecificTables([
            JobTitleSubunit::class,
            Employee::class,
            JobTitle::class,
            Subunit::class,
        ]);
        TestDataService::populate(
            Config::get(Config::PLUGINS_DIR) . '/orangehrmPimPlugin/test/fixtures/EmployeeJobDetailSubunitGuard.yml'
        );
    }

    public function dataProvider(): array
    {
        return [
            'new pair, title not used in the unit' => [2, 1, 4, false],
            'new pair, title used in the unit' => [2, 1, 2, true],
            'new pair, another unit' => [2, 1, 3, false],
            'new pair, title used everywhere' => [1, 2, 1, true],
            'pair the employee already has is kept' => [1, 1, 4, true],
            'moving an employee with a pair not allowed to another one' => [1, 1, 1, false],
            'no sub unit' => [2, 1, null, true],
        ];
    }

    /**
     * @dataProvider dataProvider
     */
    public function testUpdate(int $empNumber, int $jobTitleId, ?int $subunitId, bool $allowed): void
    {
        $employeeService = $this->getMockBuilder(EmployeeService::class)
            ->onlyMethods(['updateEmployeeJobDetails'])
            ->getMock();
        $employeeService->expects($allowed ? $this->once() : $this->never())
            ->method('updateEmployeeJobDetails');
        $this->createKernelWithMockServices([
            Services::EMPLOYEE_SERVICE => $employeeService,
            Services::DATETIME_HELPER_SERVICE => new DateTimeHelperService(),
        ]);
        $api = $this->getApiEndpointMockBuilder(EmployeeJobDetailAPI::class, [
            RequestParams::PARAM_TYPE_ATTRIBUTE => [CommonParams::PARAMETER_EMP_NUMBER => $empNumber],
            RequestParams::PARAM_TYPE_BODY => [
                EmployeeJobDetailAPI::PARAMETER_JOB_TITLE_ID => $jobTitleId,
                EmployeeJobDetailAPI::PARAMETER_SUBUNIT_ID => $subunitId,
            ],
        ])->onlyMethods([])->getMock();

        if (!$allowed) {
            $this->expectException(InvalidParamException::class);
        }
        $api->update();
    }
}
