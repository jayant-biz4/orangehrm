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

namespace OrangeHRM\Tests\Wfo\Service;

use DateTime;
use DateTimeZone;
use OrangeHRM\Admin\Service\CompanyStructureService;
use OrangeHRM\Admin\Service\UserService;
use OrangeHRM\Config\Config;
use OrangeHRM\Core\Api\V2\Exception\ForbiddenException;
use OrangeHRM\Core\Api\V2\Exception\InvalidParamException;
use OrangeHRM\Core\Service\DateTimeHelperService;
use OrangeHRM\Entity\Employee;
use OrangeHRM\Entity\EmployeeTerminationRecord;
use OrangeHRM\Entity\JobTitle;
use OrangeHRM\Entity\User;
use OrangeHRM\Entity\WfoAssignment;
use OrangeHRM\Entity\WfoBulkAssignment;
use OrangeHRM\Entity\WfoBulkAssignmentSkip;
use OrangeHRM\Entity\WfoClientPosting;
use OrangeHRM\Entity\WfoHistory;
use OrangeHRM\Entity\WfoPolicy;
use OrangeHRM\Entity\WfoPolicyVersion;
use OrangeHRM\Entity\WfoRoleRule;
use OrangeHRM\Entity\WfoSchedule;
use OrangeHRM\Framework\Services;
use OrangeHRM\Pim\Service\EmployeeService;
use OrangeHRM\Tests\Util\KernelTestCase;
use OrangeHRM\Tests\Util\Mock\MockAuthUser;
use OrangeHRM\Tests\Util\TestDataService;

/**
 * WfoEmployeeSetup.yaml: today is 2026-12-12; the auth user is HR user 1 (employee 1) unless actAs() says otherwise
 */
abstract class AbstractWfoEmployeeSetupTestCase extends KernelTestCase
{
    protected function setUp(): void
    {
        TestDataService::populate(
            Config::get(Config::PLUGINS_DIR) . '/orangehrmWfoPlugin/test/fixtures/WfoEmployeeSetup.yaml'
        );
        TestDataService::truncateSpecificTables([
            WfoSchedule::class,
            WfoHistory::class,
            WfoBulkAssignmentSkip::class,
            WfoBulkAssignment::class,
        ]);
        $this->actAs(1, 1);
    }

    protected function tearDown(): void
    {
        TestDataService::truncateSpecificTables([
            WfoClientPosting::class,
            WfoSchedule::class,
            WfoBulkAssignmentSkip::class,
            WfoBulkAssignment::class,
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
        parent::tearDown();
    }

    /**
     * Rebuilds the kernel with the given user logged in
     */
    protected function actAs(int $userId, int $empNumber): void
    {
        $authUser = $this->getMockBuilder(MockAuthUser::class)
            ->onlyMethods(['getUserId', 'getEmpNumber'])
            ->disableOriginalConstructor()
            ->getMock();
        $authUser->method('getUserId')->willReturn($userId);
        $authUser->method('getEmpNumber')->willReturn($empNumber);
        $helper = $this->getMockBuilder(DateTimeHelperService::class)
            ->onlyMethods(['getNow'])
            ->getMock();
        $helper->method('getNow')->willReturn(new DateTime('2026-12-12 10:00:00', new DateTimeZone('UTC')));
        $this->createKernelWithMockServices([
            Services::AUTH_USER => $authUser,
            Services::DATETIME_HELPER_SERVICE => $helper,
            Services::EMPLOYEE_SERVICE => new EmployeeService(),
            Services::COMPANY_STRUCTURE_SERVICE => new CompanyStructureService(),
            Services::USER_SERVICE => new UserService(),
        ]);
    }

    protected function assertInvalid(callable $fn, string $param): void
    {
        try {
            $fn();
            $this->fail('InvalidParamException expected');
        } catch (InvalidParamException $e) {
            $this->assertArrayHasKey($param, $e->getErrorBag());
        }
    }

    protected function assertForbidden(callable $fn): void
    {
        try {
            $fn();
            $this->fail('ForbiddenException expected');
        } catch (ForbiddenException $e) {
            $this->assertTrue(true);
        }
    }

    protected function historyCount(string $entity, string $action): int
    {
        return count($this->getEntityManager()->getRepository(WfoHistory::class)
            ->findBy(['entity' => $entity, 'action' => $action]));
    }
}
