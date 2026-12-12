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
use OrangeHRM\Framework\Services;
use OrangeHRM\Pim\Service\EmployeeService;
use OrangeHRM\Tests\Util\EndpointIntegrationTestCase;
use OrangeHRM\Tests\Util\Integration\TestCaseParams;
use OrangeHRM\Tests\Util\TestDataService;
use OrangeHRM\Wfo\Api\WfoClientPostingAPI;

/**
 * @group Wfo
 * @group APIv2
 */
class WfoClientPostingAPITest extends EndpointIntegrationTestCase
{
    protected function setUp(): void
    {
        TestDataService::truncateSpecificTables([WfoHistory::class]);
    }

    protected function tearDown(): void
    {
        TestDataService::truncateSpecificTables([
            WfoClientPosting::class,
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

    private function assertTestCase(string $operation, TestCaseParams $testCaseParams): void
    {
        $this->populateFixtures('WfoEmployeeSetup.yaml', null, true);
        $this->createKernelWithMockServices([
            Services::AUTH_USER => $this->getMockAuthUser($testCaseParams),
            Services::EMPLOYEE_SERVICE => new EmployeeService(),
            Services::COMPANY_STRUCTURE_SERVICE => new CompanyStructureService(),
        ]);
        $this->registerServices($testCaseParams);
        $this->registerMockDateTimeHelper($testCaseParams);
        $api = $this->getApiEndpointMock(WfoClientPostingAPI::class, $testCaseParams);
        $this->assertValidTestCase($api, $operation, $testCaseParams);
    }

    /**
     * @dataProvider dataProviderForTestGetAll
     */
    public function testGetAll(TestCaseParams $testCaseParams): void
    {
        $this->assertTestCase('getAll', $testCaseParams);
    }

    public function dataProviderForTestGetAll(): array
    {
        return $this->getTestCases('WfoClientPostingAPITestCases.yaml', 'GetAll');
    }

    /**
     * @dataProvider dataProviderForTestGetOne
     */
    public function testGetOne(TestCaseParams $testCaseParams): void
    {
        $this->assertTestCase('getOne', $testCaseParams);
    }

    public function dataProviderForTestGetOne(): array
    {
        return $this->getTestCases('WfoClientPostingAPITestCases.yaml', 'GetOne');
    }

    /**
     * @dataProvider dataProviderForTestCreate
     */
    public function testCreate(TestCaseParams $testCaseParams): void
    {
        $this->assertTestCase('create', $testCaseParams);
    }

    public function dataProviderForTestCreate(): array
    {
        return $this->getTestCases('WfoClientPostingAPITestCases.yaml', 'Create');
    }

    /**
     * @dataProvider dataProviderForTestUpdate
     */
    public function testUpdate(TestCaseParams $testCaseParams): void
    {
        $this->assertTestCase('update', $testCaseParams);
    }

    public function dataProviderForTestUpdate(): array
    {
        return $this->getTestCases('WfoClientPostingAPITestCases.yaml', 'Update');
    }

    /**
     * @dataProvider dataProviderForTestDelete
     */
    public function testDelete(TestCaseParams $testCaseParams): void
    {
        $this->assertTestCase('delete', $testCaseParams);
    }

    public function dataProviderForTestDelete(): array
    {
        return $this->getTestCases('WfoClientPostingAPITestCases.yaml', 'Delete');
    }
}
