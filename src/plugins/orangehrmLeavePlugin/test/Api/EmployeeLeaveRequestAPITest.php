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

namespace OrangeHRM\Tests\Leave\Api;

use OrangeHRM\Framework\Services;
use OrangeHRM\Leave\Service\LeavePolicyService;
use OrangeHRM\Leave\Api\EmployeeLeaveRequestAPI;
use OrangeHRM\ORM\Doctrine;
use OrangeHRM\Tests\Util\EndpointIntegrationTestCase;
use OrangeHRM\Tests\Util\Integration\TestCaseParams;

/**
 * @group Leave
 * @group APIv2
 */
class EmployeeLeaveRequestAPITest extends EndpointIntegrationTestCase
{
    /**
     * @dataProvider dataProviderForTestUpdate
     */
    public function testUpdate(TestCaseParams $testCaseParams): void
    {
        $this->populateFixtures('EmployeeLeaveRequestAPITest.yaml');
        $this->createKernelWithMockServices([Services::AUTH_USER => $this->getMockAuthUser($testCaseParams)]);

        $this->registerServices($testCaseParams);
        $this->registerMockDateTimeHelper($testCaseParams);
        $api = $this->getApiEndpointMock(EmployeeLeaveRequestAPI::class, $testCaseParams);
        $this->assertValidTestCase($api, 'update', $testCaseParams);
    }

    public function dataProviderForTestUpdate(): array
    {
        return $this->getTestCases('EmployeeLeaveRequestAPITestCases.yaml', 'Update');
    }

    public function testDelete(): void
    {
        $api = new EmployeeLeaveRequestAPI($this->getRequest());
        $this->expectNotImplementedException();
        $api->delete();
    }

    public function testGetValidationRuleForDelete(): void
    {
        $api = new EmployeeLeaveRequestAPI($this->getRequest());
        $this->expectNotImplementedException();
        $api->getValidationRuleForDelete();
    }

    /**
     * @dataProvider dataProviderForTestGetOne
     */
    public function testGetOne(TestCaseParams $testCaseParams): void
    {
        $this->populateFixtures('EmployeeLeaveRequestAPITest.yaml');
        $this->createKernelWithMockServices([Services::AUTH_USER => $this->getMockAuthUser($testCaseParams)]);
        $this->registerServices($testCaseParams);
        $this->registerMockDateTimeHelper($testCaseParams);
        $api = $this->getApiEndpointMock(EmployeeLeaveRequestAPI::class, $testCaseParams);
        $this->assertValidTestCase($api, 'getOne', $testCaseParams);
    }

    public function dataProviderForTestGetOne(): array
    {
        return $this->getTestCases('EmployeeLeaveRequestAPITestCases.yaml', 'GetOne');
    }

    /**
     * @dataProvider dataProviderForTestCreate
     */
    public function testCreate(TestCaseParams $testCaseParams): void
    {
        $this->populateFixtures('AssignLeaveAPITest.yaml');
        $this->createKernelWithMockServices([Services::AUTH_USER => $this->getMockAuthUser($testCaseParams)]);
        $this->registerServices($testCaseParams);
        $this->registerMockDateTimeHelper($testCaseParams);
        $api = $this->getApiEndpointMock(EmployeeLeaveRequestAPI::class, $testCaseParams);
        $this->assertValidTestCase($api, 'create', $testCaseParams);
    }

    public function dataProviderForTestCreate(): array
    {
        return $this->getTestCases('AssignLeaveAPITestCases.yaml', 'Create');
    }

    /**
     * @dataProvider dataProviderForTestGetAll
     */
    public function testGetAll(TestCaseParams $testCaseParams): void
    {
        $this->populateFixtures('EmployeeLeaveRequestAPITest.yaml');
        $this->createKernelWithMockServices([Services::AUTH_USER => $this->getMockAuthUser($testCaseParams)]);
        $this->registerServices($testCaseParams);
        $this->registerMockDateTimeHelper($testCaseParams);
        $api = $this->getApiEndpointMock(EmployeeLeaveRequestAPI::class, $testCaseParams);
        $this->assertValidTestCase($api, 'getAll', $testCaseParams);
    }

    /**
     * @return array
     */
    public function dataProviderForTestGetAll(): array
    {
        return $this->getTestCases('EmployeeLeaveRequestAPITestCases.yaml', 'GetAll');
    }

    /**
     * Fork patch (leave policy rules): Medical (6) is the casual leave type
     */
    public static function enableCasualLeaveRulesPreHook(): void
    {
        $connection = Doctrine::getEntityManager()->getConnection();
        foreach ([
            LeavePolicyService::KEY_CASUAL_LEAVE_TYPE_ID => '6',
            LeavePolicyService::KEY_CASUAL_MAX_DAYS_PER_MONTH => '2',
            LeavePolicyService::KEY_CASUAL_MAX_CONSECUTIVE_DAYS => '2',
        ] as $name => $value) {
            $connection->insert('hs_hr_config', ['name' => $name, 'value' => $value]);
        }
    }

    /**
     * Fork patch (leave policy rules): Medical (6) is the marriage anniversary leave type; employee 3
     * married on a Monday in 2015 (2021-10-11 is a Monday too)
     */
    public static function enableMarriageAnniversaryRulePreHook(): void
    {
        $connection = Doctrine::getEntityManager()->getConnection();
        $connection->insert(
            'hs_hr_config',
            ['name' => LeavePolicyService::KEY_MARRIAGE_ANNIVERSARY_LEAVE_TYPE_ID, 'value' => '6']
        );
        $connection->update('hs_hr_employee', ['emp_marriage_anniversary' => '2015-10-11'], ['emp_number' => 3]);
    }
}
