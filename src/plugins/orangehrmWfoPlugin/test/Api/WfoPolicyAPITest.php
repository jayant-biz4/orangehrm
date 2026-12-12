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

use OrangeHRM\Core\Api\V2\Exception\InvalidParamException;
use OrangeHRM\Entity\Employee;
use OrangeHRM\Entity\JobTitle;
use OrangeHRM\Entity\User;
use OrangeHRM\Entity\WfoHistory;
use OrangeHRM\Entity\WfoJobTitleDefault;
use OrangeHRM\Entity\WfoPolicy;
use OrangeHRM\Entity\WfoPolicyVersion;
use OrangeHRM\Framework\Services;
use OrangeHRM\Tests\Util\EndpointIntegrationTestCase;
use OrangeHRM\Tests\Util\Integration\TestCaseParams;
use OrangeHRM\Tests\Util\TestDataService;
use OrangeHRM\Wfo\Api\WfoJobTitleDefaultAPI;
use OrangeHRM\Wfo\Api\WfoPolicyAPI;
use OrangeHRM\Wfo\Api\WfoPolicyVersionAPI;

/**
 * @group Wfo
 * @group APIv2
 */
class WfoPolicyAPITest extends EndpointIntegrationTestCase
{
    protected function setUp(): void
    {
        TestDataService::truncateSpecificTables([WfoHistory::class]);
    }

    protected function tearDown(): void
    {
        TestDataService::truncateSpecificTables([
            WfoJobTitleDefault::class,
            WfoPolicyVersion::class,
            WfoPolicy::class,
            WfoHistory::class,
            User::class,
            Employee::class,
            JobTitle::class,
        ]);
    }

    private function assertTestCase(string $apiClass, string $operation, TestCaseParams $testCaseParams): void
    {
        $this->populateFixtures('WfoPolicies.yaml', null, true);
        $this->createKernelWithMockServices([Services::AUTH_USER => $this->getMockAuthUser($testCaseParams)]);
        $this->registerServices($testCaseParams);
        $this->registerMockDateTimeHelper($testCaseParams);
        $api = $this->getApiEndpointMock($apiClass, $testCaseParams);
        $this->assertValidTestCase($api, $operation, $testCaseParams);
    }

    /**
     * @dataProvider dataProviderForTestGetAll
     */
    public function testGetAll(TestCaseParams $testCaseParams): void
    {
        $this->assertTestCase(WfoPolicyAPI::class, 'getAll', $testCaseParams);
    }

    public function dataProviderForTestGetAll(): array
    {
        return $this->getTestCases('WfoPolicyAPITestCases.yaml', 'GetAll');
    }

    /**
     * @dataProvider dataProviderForTestCreate
     */
    public function testCreate(TestCaseParams $testCaseParams): void
    {
        $this->assertTestCase(WfoPolicyAPI::class, 'create', $testCaseParams);
    }

    public function dataProviderForTestCreate(): array
    {
        return $this->getTestCases('WfoPolicyAPITestCases.yaml', 'Create');
    }

    /**
     * @dataProvider dataProviderForTestUpdate
     */
    public function testUpdate(TestCaseParams $testCaseParams): void
    {
        $this->assertTestCase(WfoPolicyAPI::class, 'update', $testCaseParams);
    }

    public function dataProviderForTestUpdate(): array
    {
        return $this->getTestCases('WfoPolicyAPITestCases.yaml', 'Update');
    }

    public function testUpdateActivatingWithoutVersionFailsAndKeepsName(): void
    {
        $testCaseParams = $this->getTestCases('WfoPolicyAPITestCases.yaml', 'Update')['Rename a policy'][0];
        $testCaseParams->setBody(['name' => 'Renamed', 'description' => null, 'isActive' => true]);
        $this->populateFixtures('WfoPolicies.yaml', null, true);
        $this->createKernelWithMockServices([Services::AUTH_USER => $this->getMockAuthUser($testCaseParams)]);
        $api = $this->getApiEndpointMock(WfoPolicyAPI::class, $testCaseParams);
        try {
            $api->update();
            $this->fail('InvalidParamException expected');
        } catch (InvalidParamException $e) {
            $this->assertEquals(['isActive'], array_keys($e->getErrorBag()));
        }
        $this->getEntityManager()->clear();
        $this->assertEquals('Standard', $this->getEntityManager()->find(WfoPolicy::class, 1)->getName());
    }

    /**
     * @dataProvider dataProviderForTestVersionCreate
     */
    public function testVersionCreate(TestCaseParams $testCaseParams): void
    {
        $this->assertTestCase(WfoPolicyVersionAPI::class, 'create', $testCaseParams);
    }

    public function dataProviderForTestVersionCreate(): array
    {
        return $this->getTestCases('WfoPolicyVersionAPITestCases.yaml', 'Create');
    }

    /**
     * @dataProvider dataProviderForTestJobTitleDefaultGetAll
     */
    public function testJobTitleDefaultGetAll(TestCaseParams $testCaseParams): void
    {
        $this->assertTestCase(WfoJobTitleDefaultAPI::class, 'getAll', $testCaseParams);
    }

    public function dataProviderForTestJobTitleDefaultGetAll(): array
    {
        return $this->getTestCases('WfoJobTitleDefaultAPITestCases.yaml', 'GetAll');
    }

    /**
     * @dataProvider dataProviderForTestJobTitleDefaultUpdate
     */
    public function testJobTitleDefaultUpdate(TestCaseParams $testCaseParams): void
    {
        $this->assertTestCase(WfoJobTitleDefaultAPI::class, 'update', $testCaseParams);
    }

    public function dataProviderForTestJobTitleDefaultUpdate(): array
    {
        return $this->getTestCases('WfoJobTitleDefaultAPITestCases.yaml', 'Update');
    }
}
