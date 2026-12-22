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

use DateTime;
use OrangeHRM\Admin\Service\UserService;
use OrangeHRM\Core\Api\V2\RequestParams;
use OrangeHRM\Core\Authorization\Helper\UserRoleManagerHelper;
use OrangeHRM\Core\Authorization\Manager\UserRoleManagerFactory;
use OrangeHRM\Core\Service\ConfigService;
use OrangeHRM\Core\Service\DateTimeHelperService;
use OrangeHRM\Entity\Employee;
use OrangeHRM\Framework\Services;
use OrangeHRM\Pim\Api\EmployeePersonalDetailAPI;
use OrangeHRM\Pim\Service\EmployeeService;
use OrangeHRM\Tests\Util\EndpointIntegrationTestCase;
use OrangeHRM\Tests\Util\Integration\TestCaseParams;

/**
 * Fork patch (leave policy rules): who may change the dates that decide dated leave.
 *
 * @group Pim
 * @group APIv2
 */
class EmployeePersonalDetailAPITest extends EndpointIntegrationTestCase
{
    private const ADMIN = 1;
    private const SUPERVISOR = 2;
    private const EMPLOYEE = 3;

    protected function setUp(): void
    {
        $this->populateFixtures('EmployeePersonalDetailAPI.yml');
    }

    /**
     * @param int $userId
     * @param int $empNumber
     * @param array $body
     * @return EmployeePersonalDetailAPI
     */
    private function getApi(int $userId, int $empNumber, array $body): EmployeePersonalDetailAPI
    {
        $testCaseParams = new TestCaseParams();
        $testCaseParams->setUserId($userId);
        $dateTimeHelper = $this->getMockBuilder(DateTimeHelperService::class)->onlyMethods(['getNow'])->getMock();
        $dateTimeHelper->method('getNow')->willReturnCallback(static fn () => new DateTime('2026-12-22 10:00:00'));
        $this->createKernelWithMockServices([
            Services::AUTH_USER => $this->getMockAuthUser($testCaseParams),
            Services::DATETIME_HELPER_SERVICE => $dateTimeHelper,
            Services::EMPLOYEE_SERVICE => new EmployeeService(),
            Services::CONFIG_SERVICE => new ConfigService(),
            Services::USER_ROLE_MANAGER_HELPER => new UserRoleManagerHelper(),
            Services::USER_SERVICE => new UserService(),
        ]);
        $this->getContainer()->register(Services::USER_ROLE_MANAGER)
            ->setFactory([UserRoleManagerFactory::class, 'getNewUserRoleManager']);
        return $this->getApiEndpointMockBuilder(
            EmployeePersonalDetailAPI::class,
            [
                RequestParams::PARAM_TYPE_ATTRIBUTE => [EmployeePersonalDetailAPI::PARAMETER_EMP_NUMBER => $empNumber],
                RequestParams::PARAM_TYPE_BODY => $body,
            ]
        )->onlyMethods([])->getMock();
    }

    /**
     * @return array{0: string|null, 1: string|null} [birthday, marriage anniversary] after the update
     */
    private function update(int $userId, int $empNumber, array $body): array
    {
        $body = array_merge(['firstName' => 'First', 'lastName' => 'Last'], $body);
        $api = $this->getApi($userId, $empNumber, $body);
        $this->validate(array_merge(['empNumber' => $empNumber], $body), $api->getValidationRuleForUpdate());
        $api->update();
        $this->getEntityManager()->clear();
        /** @var Employee $employee */
        $employee = $this->getEntityManager()->find(Employee::class, $empNumber);
        return [
            $employee->getBirthday() ? $employee->getBirthday()->format('Y-m-d') : null,
            $employee->getMarriageAnniversary() ? $employee->getMarriageAnniversary()->format('Y-m-d') : null,
        ];
    }

    public function testEmployeeCannotChangeOwnDates(): void
    {
        $this->assertSame(
            ['1990-05-14', '2015-06-15'],
            $this->update(3, self::EMPLOYEE, ['birthday' => '1990-05-20', 'marriageAnniversary' => '2015-06-20'])
        );
    }

    public function testEmployeeCannotClearOwnDates(): void
    {
        $this->assertSame(
            ['1990-05-14', '2015-06-15'],
            $this->update(3, self::EMPLOYEE, ['birthday' => null, 'marriageAnniversary' => null])
        );
    }

    public function testAdminCanChangeDates(): void
    {
        $this->assertSame(
            ['1990-05-20', '2015-06-20'],
            $this->update(1, self::EMPLOYEE, ['birthday' => '1990-05-20', 'marriageAnniversary' => '2015-06-20'])
        );
    }

    public function testAdminCanChangeOwnDates(): void
    {
        $this->assertSame(
            ['1980-01-20', '2005-02-20'],
            $this->update(1, self::ADMIN, ['birthday' => '1980-01-20', 'marriageAnniversary' => '2005-02-20'])
        );
    }

    public function testSupervisorCanChangeSubordinateDates(): void
    {
        $this->assertSame(
            ['1990-05-20', '2015-06-20'],
            $this->update(2, self::EMPLOYEE, ['birthday' => '1990-05-20', 'marriageAnniversary' => '2015-06-20'])
        );
    }

    public function testSupervisorCannotChangeOwnDates(): void
    {
        $this->assertSame(
            ['1981-03-12', '2006-04-13'],
            $this->update(2, self::SUPERVISOR, ['birthday' => '1981-03-20', 'marriageAnniversary' => '2006-04-20'])
        );
    }

    public function testAnniversaryNotSentIsKept(): void
    {
        $this->assertSame(
            ['1990-05-20', '2015-06-15'],
            $this->update(1, self::EMPLOYEE, ['birthday' => '1990-05-20'])
        );
    }

    public function testAnniversaryTodayIsAccepted(): void
    {
        $this->assertSame(
            ['1990-05-14', '2026-12-22'],
            $this->update(1, self::EMPLOYEE, ['birthday' => '1990-05-14', 'marriageAnniversary' => '2026-12-22'])
        );
    }

    public function testAnniversaryInTheFutureIsRejected(): void
    {
        $body = ['firstName' => 'First', 'lastName' => 'Last', 'marriageAnniversary' => '2026-12-23'];
        $api = $this->getApi(1, self::EMPLOYEE, $body);
        $this->assertInvalidParamException(
            fn () => $this->validate(array_merge(['empNumber' => self::EMPLOYEE], $body), $api->getValidationRuleForUpdate()),
            ['marriageAnniversary']
        );
    }

    public function testStoredFutureAnniversaryDoesNotBlockSaving(): void
    {
        // A licence expiry moved by the one-off data move may be in the future; the form always sends
        // the stored value back, also for an employee who cannot change it
        $this->getEntityManager()->getConnection()->update(
            'hs_hr_employee',
            ['emp_marriage_anniversary' => '2030-01-01'],
            ['emp_number' => self::EMPLOYEE]
        );
        $this->assertSame(
            ['1990-05-14', '2030-01-01'],
            $this->update(3, self::EMPLOYEE, ['birthday' => '1990-05-14', 'marriageAnniversary' => '2030-01-01'])
        );
    }
}
