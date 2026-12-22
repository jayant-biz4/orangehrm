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

use OrangeHRM\Authentication\Auth\User;
use OrangeHRM\Core\Api\CommonParams;
use OrangeHRM\Core\Authorization\Manager\BasicUserRoleManager;
use OrangeHRM\Core\Service\DateTimeHelperService;
use OrangeHRM\Entity\Employee;
use OrangeHRM\Framework\Services;
use OrangeHRM\Leave\Api\OptionalHolidayPickAPI;
use OrangeHRM\Leave\Entitlement\LeaveBalance;
use OrangeHRM\Leave\Service\LeaveEntitlementService;
use OrangeHRM\Leave\Service\LeavePolicyService;
use OrangeHRM\Leave\Service\OptionalHolidayService;
use OrangeHRM\Tests\Util\EndpointTestCase;

/**
 * Fork patch (leave policy rules)
 *
 * @group Leave
 * @group APIv2
 */
class OptionalHolidayPickAPITest extends EndpointTestCase
{
    private const PICKS = [['id' => 1, 'date' => '2027-07-16', 'name' => 'Holiday', 'status' => 'available']];

    private function registerServices(?int $optionalTypeId, bool $accessible, ?int $loggedInEmpNumber = 1): void
    {
        $authUser = $this->getMockBuilder(User::class)
            ->onlyMethods(['getEmpNumber'])
            ->disableOriginalConstructor()
            ->getMock();
        $authUser->method('getEmpNumber')->willReturn($loggedInEmpNumber);

        $userRoleManager = $this->getMockBuilder(BasicUserRoleManager::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['isEntityAccessible'])
            ->getMock();
        $userRoleManager->method('isEntityAccessible')
            ->with(Employee::class, 2)
            ->willReturn($accessible);

        $optionalHolidayService = $this->createMock(OptionalHolidayService::class);
        $optionalHolidayService->method('getOptionalHolidayPicks')->willReturn(self::PICKS);

        $policyService = $this->createMock(LeavePolicyService::class);
        $policyService->method('getIntSetting')->willReturn($optionalTypeId);

        $entitlementService = $this->createMock(LeaveEntitlementService::class);
        $leaveBalance = $this->createMock(LeaveBalance::class);
        $leaveBalance->method('getBalance')->willReturn(2.0);
        $entitlementService->method('getLeaveBalance')->willReturn($leaveBalance);

        $this->createKernelWithMockServices([
            Services::AUTH_USER => $authUser,
            Services::USER_ROLE_MANAGER => $userRoleManager,
            Services::DATETIME_HELPER_SERVICE => new DateTimeHelperService(),
            Services::LEAVE_ENTITLEMENT_SERVICE => $entitlementService,
            OptionalHolidayService::SERVICE_ID => $optionalHolidayService,
            LeavePolicyService::SERVICE_ID => $policyService,
        ]);
    }

    private function getApi(array $query): OptionalHolidayPickAPI
    {
        return new OptionalHolidayPickAPI($this->getRequest($query));
    }

    public function testGetAllOwnPicks(): void
    {
        $this->registerServices(5, false);
        $result = $this->getApi(['fromDate' => '2027-01-01', 'toDate' => '2027-12-31'])->getAll();

        $this->assertEquals(self::PICKS, $result->normalize());
        $this->assertEquals(
            ['balance' => 2.0, 'leaveTypeId' => 5, 'empNumber' => 1],
            $result->getMeta()->all()
        );
    }

    public function testGetAllTypeNotConfigured(): void
    {
        $this->registerServices(null, false);
        $result = $this->getApi(['fromDate' => '2027-01-01', 'toDate' => '2027-12-31'])->getAll();

        $this->assertSame(
            ['balance' => null, 'leaveTypeId' => null, 'empNumber' => 1],
            $result->getMeta()->all()
        );
    }

    public function testGetAllAccessibleOtherEmployee(): void
    {
        $this->registerServices(5, true);
        $result = $this->getApi(['empNumber' => 2, 'fromDate' => '2027-01-01', 'toDate' => '2027-12-31'])->getAll();

        $this->assertSame(2, $result->getMeta()->get(CommonParams::PARAMETER_EMP_NUMBER));
    }

    public function testGetAllInaccessibleOtherEmployeeIsForbidden(): void
    {
        $this->registerServices(5, false);
        $api = $this->getApi(['empNumber' => 2, 'fromDate' => '2027-01-01', 'toDate' => '2027-12-31']);

        $this->expectForbiddenException();
        $api->getAll();
    }

    public function testValidation(): void
    {
        $this->registerServices(5, false);
        $query = ['fromDate' => '2027-01-01', 'toDate' => '2027-12-31'];
        $this->assertTrue($this->validate($query, $this->getApi($query)->getValidationRuleForGetAll()));

        $query = ['toDate' => '2027-12-31'];
        $this->assertInvalidParamException(
            fn () => $this->validate($query, $this->getApi($query)->getValidationRuleForGetAll()),
            ['fromDate']
        );

        $query = ['fromDate' => '2027-12-31', 'toDate' => '2027-01-01'];
        $this->assertInvalidParamException(
            fn () => $this->validate($query, $this->getApi($query)->getValidationRuleForGetAll()),
            ['fromDate']
        );
    }

    public function testValidationInvalidToDate(): void
    {
        $this->registerServices(5, false);
        $query = ['fromDate' => '2027-01-01', 'toDate' => 'abc'];
        $this->assertInvalidParamException(
            fn () => $this->validate($query, $this->getApi($query)->getValidationRuleForGetAll()),
            ['fromDate', 'toDate']
        );
    }

    public function testGetAllUserWithoutEmployeeRecordIsForbidden(): void
    {
        $this->registerServices(5, false, null);
        $api = $this->getApi(['fromDate' => '2027-01-01', 'toDate' => '2027-12-31']);

        $this->expectForbiddenException();
        $api->getAll();
    }

    public function testCreateNotImplemented(): void
    {
        $this->expectNotImplementedException();
        $this->getApi([])->create();
    }

    public function testDeleteNotImplemented(): void
    {
        $this->expectNotImplementedException();
        $this->getApi([])->delete();
    }
}
