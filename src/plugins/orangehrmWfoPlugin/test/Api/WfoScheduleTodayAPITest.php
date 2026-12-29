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
use OrangeHRM\Entity\WfoModuleLog;
use OrangeHRM\Entity\WfoPolicy;
use OrangeHRM\Entity\WfoPolicyVersion;
use OrangeHRM\Entity\WfoRoleRule;
use OrangeHRM\Entity\WfoSchedule;
use OrangeHRM\Framework\Services;
use OrangeHRM\Pim\Service\EmployeeService;
use OrangeHRM\Tests\Util\EndpointIntegrationTestCase;
use OrangeHRM\Tests\Util\Integration\TestCaseParams;
use OrangeHRM\Tests\Util\TestDataService;
use OrangeHRM\Wfo\Api\WfoScheduleTodayAPI;

/**
 * Fork patch (WFO)
 *
 * WfoEmployeeSetup.yaml with the clock on Mon 2026-12-21: employee 1 (Standard) is due by schedule, 7 is at Acme.
 *
 * @group Wfo
 * @group APIv2
 */
class WfoScheduleTodayAPITest extends EndpointIntegrationTestCase
{
    protected function setUp(): void
    {
        TestDataService::truncateSpecificTables([WfoSchedule::class, WfoHistory::class, WfoModuleLog::class]);
    }

    protected function tearDown(): void
    {
        TestDataService::truncateSpecificTables([
            WfoModuleLog::class,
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

    private function getApi(array $query, bool $withClock = true): WfoScheduleTodayAPI
    {
        $this->populateFixtures('WfoEmployeeSetup.yaml', null, true);
        TestDataService::truncateSpecificTables([WfoSchedule::class, WfoModuleLog::class]);
        $connection = $this->getEntityManager()->getConnection();
        $connection->executeStatement("INSERT INTO ohrm_wfo_module_log (status, changed_at) VALUES ('1', '2026-12-01 00:00:00')");
        $connection->executeStatement(
            "INSERT INTO ohrm_wfo_schedule (emp_number, effective_from, weekdays, created_at) VALUES
                (1, '2026-12-14', 3, '2026-12-01 00:00:00'), (7, '2026-12-14', 3, '2026-12-01 00:00:00')"
        );
        $testCaseParams = new TestCaseParams();
        $testCaseParams->setUserId(1);
        $withClock && $testCaseParams->setNowFromArray(['datetime' => '2026-12-21 05:00:00', 'timezone' => 'UTC']);
        $this->createKernelWithMockServices([
            Services::AUTH_USER => $this->getMockAuthUser($testCaseParams),
            Services::EMPLOYEE_SERVICE => new EmployeeService(),
            Services::COMPANY_STRUCTURE_SERVICE => new CompanyStructureService(),
        ]);
        $withClock && $this->registerMockDateTimeHelper($testCaseParams);
        return $this->getApiEndpointMockBuilder(WfoScheduleTodayAPI::class, [
            RequestParams::PARAM_TYPE_QUERY => $query,
        ])->onlyMethods([])->getMock();
    }

    public function testGetAll(): void
    {
        $api = $this->getApi([]);
        $this->assertTrue($this->validate([], $api->getValidationRuleForGetAll()));
        $result = $api->getAll();

        $rows = $result->normalize();
        $this->assertSame([1, 7], array_column($rows, 'empNumber'));
        $this->assertSame([
            'empNumber' => 1,
            'employeeId' => 'E001',
            'name' => 'Hema Ops',
            'jobTitle' => null,
            'subunit' => 'HR',
            'locations' => [],
            'why' => 'SCHEDULE',
            'leavePending' => false,
            'clientName' => null,
            'weekdays' => ['Mon', 'Tue'],
        ], $rows[0]);
        $this->assertSame(['POSTING', 'Acme'], [$rows[1]['why'], $rows[1]['clientName']]);
        $meta = $result->getMeta();
        $this->assertSame(
            ['total' => 2, 'date' => '2026-12-21', 'dueInOffice' => 1, 'makeup' => 0, 'atClient' => 1],
            [
                'total' => $meta->get('total'),
                'date' => $meta->get('date'),
                'dueInOffice' => $meta->get('dueInOffice'),
                'makeup' => $meta->get('makeup'),
                'atClient' => $meta->get('atClient'),
            ]
        );
    }

    public function testFilters(): void
    {
        $query = ['locationId' => '1', 'subunitId' => '3', 'jobTitleId' => '2', 'empNumber' => '7'];
        $this->assertTrue($this->validate($query, $this->getApi($query, false)->getValidationRuleForGetAll()));
        $this->assertSame([7], array_column($this->getApi(['empNumber' => '7'])->getAll()->normalize(), 'empNumber'));
    }

    public function testRefusesBadFilters(): void
    {
        $query = ['empNumber' => 'x'];
        $this->expectInvalidParamException();
        $this->validate($query, $this->getApi($query, false)->getValidationRuleForGetAll());
    }
}
