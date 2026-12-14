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

namespace OrangeHRM\Tests\Admin\Api;

use OrangeHRM\Admin\Api\ModulesAPI;
use OrangeHRM\Core\Event\ModuleEvent;
use OrangeHRM\Core\Event\ModuleStatusChange;
use OrangeHRM\Entity\OAuthClient;
use OrangeHRM\Framework\Services;
use OrangeHRM\Tests\Util\EndpointIntegrationTestCase;
use OrangeHRM\Tests\Util\Integration\TestCaseParams;
use OrangeHRM\Tests\Util\Mock\MockAuthUser;
use OrangeHRM\Tests\Util\TestDataService;
use OrangeHRM\Framework\Event\EventDispatcher;

/**
 * @group Admin
 * @group APIv2
 */
class ModulesAPITest extends EndpointIntegrationTestCase
{
    protected function setUp(): void
    {
        TestDataService::truncateSpecificTables([OAuthClient::class]);
    }

    /**
     * @dataProvider dataProviderForTestGetAll
     */
    public function testGetAll(TestCaseParams $testCaseParams): void
    {
        $this->populateFixtures('ModulesAPI.yaml');
        $this->createKernelWithMockServices([Services::AUTH_USER => $this->getMockAuthUser($testCaseParams)]);
        $this->registerServices($testCaseParams);
        $api = $this->getApiEndpointMock(ModulesAPI::class, $testCaseParams);
        $this->assertValidTestCase($api, 'getAll', $testCaseParams);
    }

    public function dataProviderForTestGetAll(): array
    {
        return $this->getTestCases('ModulesAPITestCases.yaml', 'GetAll');
    }

    /**
     * @dataProvider dataProviderForTestUpdate
     */
    public function testUpdate(TestCaseParams $testCaseParams): void
    {
        $this->populateFixtures('ModulesAPI.yaml');
        $authUser = $this->getMockBuilder(MockAuthUser::class)
            ->onlyMethods(['getUserId', 'getEmpNumber','removeAttribute', 'getAttribute'])
            ->disableOriginalConstructor()
            ->getMock();
        $authUser->expects($this->atMost(2))
            ->method('removeAttribute')
            ->willReturnMap([
                ['core.menu.side_panel'],
                ['core.menu.top_ribbon_keys']
            ]);
        $authUser->expects($this->atMost(1))
            ->method('getAttribute')
            ->with('core.menu.top_ribbon_keys')
            ->willReturn([]);
        $this->createKernelWithMockServices([Services::AUTH_USER => $authUser]);
        $this->registerServices($testCaseParams);
        $api = $this->getApiEndpointMock(ModulesAPI::class, $testCaseParams);
        $this->assertValidTestCase($api, 'update', $testCaseParams);
    }

    public function dataProviderForTestUpdate(): array
    {
        return $this->getTestCases('ModulesAPITestCases.yaml', 'Update');
    }

    /**
     * Fork patch (attendance sources): switching the eSSL device module off fires the module status event (the
     * attendance source status log listens to it); the missing Teams bot key changes nothing
     */
    public function testUpdateEsslDeviceDispatchesStatusChange(): void
    {
        $this->populateFixtures('ModulesAPI.yaml');
        $dispatcher = new EventDispatcher();
        $changed = [];
        $dispatcher->addListener(
            ModuleEvent::MODULE_STATUS_CHANGE,
            function (ModuleStatusChange $change) use (&$changed) {
                $changed[$change->getCurrentModule()->getName()] = $change->getCurrentModule()->getStatus();
            }
        );
        $authUser = $this->getMockBuilder(MockAuthUser::class)
            ->onlyMethods(['getUserId', 'getEmpNumber', 'removeAttribute', 'getAttribute'])
            ->disableOriginalConstructor()
            ->getMock();
        $authUser->method('getAttribute')->willReturn([]);
        $this->createKernelWithMockServices([
            Services::AUTH_USER => $authUser,
            Services::EVENT_DISPATCHER => $dispatcher,
        ]);
        $testCaseParams = $this->getTestCases('ModulesAPITestCases.yaml', 'Update')
            ['disable eSSL device module, Teams bot key missing'][0];
        $this->registerServices($testCaseParams);
        $api = $this->getApiEndpointMock(ModulesAPI::class, $testCaseParams);
        $api->update();
        $this->assertEquals(['essl_device' => false], $changed);
    }

    public function testCreate(): void
    {
        $api = new ModulesAPI($this->getRequest());
        $this->expectNotImplementedException();
        $api->create();
    }

    public function testGetValidationRuleForCreate(): void
    {
        $api = new ModulesAPI($this->getRequest());
        $this->expectNotImplementedException();
        $api->getValidationRuleForCreate();
    }

    public function testGetOne(): void
    {
        $api = new ModulesAPI($this->getRequest());
        $this->expectNotImplementedException();
        $api->getOne();
    }

    public function testGetValidationRuleForGetOne(): void
    {
        $api = new ModulesAPI($this->getRequest());
        $this->expectNotImplementedException();
        $api->getValidationRuleForGetOne();
    }

    public function testDelete(): void
    {
        $api = new ModulesAPI($this->getRequest());
        $this->expectNotImplementedException();
        $api->delete();
    }

    public function testGetValidationRuleForDelete(): void
    {
        $api = new ModulesAPI($this->getRequest());
        $this->expectNotImplementedException();
        $api->getValidationRuleForDelete();
    }
}
