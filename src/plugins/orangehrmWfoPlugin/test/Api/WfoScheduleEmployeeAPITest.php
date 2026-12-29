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

namespace OrangeHRM\Tests\Wfo\Api;

use OrangeHRM\Admin\Service\CompanyStructureService;
use OrangeHRM\Core\Api\V2\RequestParams;
use OrangeHRM\Entity\Employee;
use OrangeHRM\Entity\EmployeeTerminationRecord;
use OrangeHRM\Entity\JobTitle;
use OrangeHRM\Entity\User;
use OrangeHRM\Entity\WfoAssignment;
use OrangeHRM\Entity\WfoClientPosting;
use OrangeHRM\Entity\WfoHistory;
use OrangeHRM\Entity\WfoPolicy;
use OrangeHRM\Entity\WfoPolicyVersion;
use OrangeHRM\Entity\WfoRoleRule;
use OrangeHRM\Entity\WfoSchedule;
use OrangeHRM\Framework\Services;
use OrangeHRM\Pim\Service\EmployeeService;
use OrangeHRM\Tests\Util\EndpointIntegrationTestCase;
use OrangeHRM\Tests\Util\Integration\TestCaseParams;
use OrangeHRM\Tests\Util\TestDataService;
use OrangeHRM\Wfo\Api\WfoScheduleEmployeeAPI;

/**
 * @group Wfo
 * @group APIv2
 */
class WfoScheduleEmployeeAPITest extends EndpointIntegrationTestCase
{
    protected function setUp(): void
    {
        TestDataService::truncateSpecificTables([WfoSchedule::class, WfoHistory::class]);
    }

    protected function tearDown(): void
    {
        TestDataService::truncateSpecificTables([
            WfoClientPosting::class,
            WfoSchedule::class,
            WfoAssignment::class,
            WfoPolicyVersion::class,
            WfoPolicy::class,
            WfoRoleRule::class,
            WfoHistory::class,
            User::class,
            Employee::class,
            EmployeeTerminationRecord::class,
            JobTitle::class,
        ]);
    }

    private function getApi(array $query, bool $withClock = true): WfoScheduleEmployeeAPI
    {
        $this->populateFixtures('WfoEmployeeSetup.yaml', null, true);
        $testCaseParams = new TestCaseParams();
        $testCaseParams->setUserId(1);
        $withClock && $testCaseParams->setNowFromArray(['datetime' => '2026-12-12 10:00:00', 'timezone' => 'UTC']);
        $this->createKernelWithMockServices([
            Services::AUTH_USER => $this->getMockAuthUser($testCaseParams),
            Services::EMPLOYEE_SERVICE => new EmployeeService(),
            Services::COMPANY_STRUCTURE_SERVICE => new CompanyStructureService(),
        ]);
        $withClock && $this->registerMockDateTimeHelper($testCaseParams);
        return $this->getApiEndpointMockBuilder(WfoScheduleEmployeeAPI::class, [
            RequestParams::PARAM_TYPE_QUERY => $query,
        ])->onlyMethods([])->getMock();
    }

    public function testListsTheFilteredEmployeesWithTheirRows(): void
    {
        $query = ['subunitId' => '3', 'jobTitleId' => '2', 'notSetOnly' => 'true'];
        $api = $this->getApi($query);
        $this->assertTrue($this->validate($query, $api->getValidationRuleForGetAll()));
        $result = $api->getAll();
        $rows = $result->normalize();
        $this->assertCount(1, $rows);
        $this->assertSame(7, $rows[0]['empNumber']);
        $this->assertSame('Plain Engineer', $rows[0]['name']);
        $this->assertSame('FIXED', $rows[0]['policy']['type']);
        $this->assertSame('NONE', $rows[0]['source']['type']);
        $this->assertSame(1, $result->getMeta()->get('total'));
    }

    public function testShowParameter(): void
    {
        // 7 is FIXED and nothing is set for it
        $query = ['show' => 'notSet', 'subunitId' => '3', 'jobTitleId' => '2'];
        $api = $this->getApi($query);
        $this->assertTrue($this->validate($query, $api->getValidationRuleForGetAll()));
        $this->assertSame([7], array_column($api->getAll()->normalize(), 'empNumber'));

        $query = ['show' => 'changesComing', 'subunitId' => '3', 'jobTitleId' => '2'];
        $api = $this->getApi($query);
        $this->assertSame([], $api->getAll()->normalize());

        foreach (['tracked', 'exempt'] as $show) {
            $query = ['show' => $show];
            $this->assertTrue($this->validate($query, $this->getApi($query, false)->getValidationRuleForGetAll()));
        }

        $query = ['show' => 'bogus'];
        $this->expectInvalidParamException();
        $this->validate($query, $this->getApi($query, false)->getValidationRuleForGetAll());
    }

    public function testRefusesBadFilters(): void
    {
        $query = ['subunitId' => 'x'];
        $this->expectInvalidParamException();
        $this->validate($query, $this->getApi($query, false)->getValidationRuleForGetAll());
    }
}
