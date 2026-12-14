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

use OrangeHRM\Entity\Employee;
use OrangeHRM\Entity\User;
use OrangeHRM\Entity\WfoHistory;
use OrangeHRM\Entity\WfoPolicy;
use OrangeHRM\Entity\WfoPolicyVersion;
use OrangeHRM\Framework\Services;
use OrangeHRM\Tests\Util\EndpointIntegrationTestCase;
use OrangeHRM\Tests\Util\Integration\TestCaseParams;
use OrangeHRM\Tests\Util\TestDataService;
use OrangeHRM\Wfo\Api\WfoDefaultPolicyAPI;

/**
 * @group Wfo
 * @group APIv2
 */
class WfoDefaultPolicyAPITest extends EndpointIntegrationTestCase
{
    protected function setUp(): void
    {
        TestDataService::truncateSpecificTables([WfoHistory::class]);
    }

    protected function tearDown(): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            "DELETE FROM hs_hr_config WHERE name = 'wfo.default_policy'"
        );
        TestDataService::truncateSpecificTables([
            WfoHistory::class,
            WfoPolicyVersion::class,
            WfoPolicy::class,
            User::class,
            Employee::class,
        ]);
    }

    private function getApi(TestCaseParams $testCaseParams): WfoDefaultPolicyAPI
    {
        $this->populateFixtures('WfoEmployeeSetup.yaml', null, true);
        $this->createKernelWithMockServices([Services::AUTH_USER => $this->getMockAuthUser($testCaseParams)]);
        $this->registerServices($testCaseParams);
        $this->registerMockDateTimeHelper($testCaseParams);
        return $this->getApiEndpointMock(WfoDefaultPolicyAPI::class, $testCaseParams);
    }

    /**
     * @dataProvider dataProviderForTestGetOne
     */
    public function testGetOne(TestCaseParams $testCaseParams): void
    {
        $this->assertValidTestCase($this->getApi($testCaseParams), 'getOne', $testCaseParams);
    }

    public function dataProviderForTestGetOne(): array
    {
        return $this->getTestCases('WfoDefaultPolicyAPITestCases.yaml', 'GetOne');
    }

    /**
     * @dataProvider dataProviderForTestUpdate
     */
    public function testUpdate(TestCaseParams $testCaseParams): void
    {
        $this->assertValidTestCase($this->getApi($testCaseParams), 'update', $testCaseParams);
    }

    public function dataProviderForTestUpdate(): array
    {
        return $this->getTestCases('WfoDefaultPolicyAPITestCases.yaml', 'Update');
    }
}
