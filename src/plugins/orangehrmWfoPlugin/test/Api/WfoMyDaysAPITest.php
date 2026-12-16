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

use DateTime;
use DateTimeZone;
use OrangeHRM\Admin\Service\UserService;
use OrangeHRM\Config\Config;
use OrangeHRM\Core\Api\V2\Exception\ForbiddenException;
use OrangeHRM\Core\Api\V2\Exception\InvalidParamException;
use OrangeHRM\Core\Api\V2\Request;
use OrangeHRM\Core\Api\V2\Validator\Validator;
use OrangeHRM\Core\Authorization\Manager\BasicUserRoleManager;
use OrangeHRM\Core\Controller\Rest\V2\AbstractRestController;
use OrangeHRM\Core\Helper\ClassHelper;
use OrangeHRM\Core\Service\DateTimeHelperService;
use OrangeHRM\Core\Subscriber\ApiAuthorizationSubscriber;
use OrangeHRM\Entity\Employee;
use OrangeHRM\Entity\EmployeeTerminationRecord;
use OrangeHRM\Entity\JobTitle;
use OrangeHRM\Entity\User;
use OrangeHRM\Entity\WfoCorrection;
use OrangeHRM\Entity\WfoHistory;
use OrangeHRM\Entity\WfoRoleRule;
use OrangeHRM\Framework\Http\Request as HttpRequest;
use OrangeHRM\Framework\Services;
use OrangeHRM\Installer\Migration\Fork\Wfo\SchemaUpdate;
use OrangeHRM\Pim\Service\EmployeeService;
use OrangeHRM\Tests\Util\KernelTestCase;
use OrangeHRM\Tests\Util\Mock\MockAuthUser;
use OrangeHRM\Tests\Util\TestDataService;
use OrangeHRM\Tests\Wfo\Service\EvaluationServiceTest;
use OrangeHRM\Tests\Wfo\Service\ReportServiceTest;
use OrangeHRM\Time\Service\ProjectService;
use OrangeHRM\Wfo\Api\WfoMyDaysAPI;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * /api/v2/wfo/my/days (fixture WfoEvaluation.yaml, now Tue 2027-01-12 13:30 in India: asOf 2027-01-11; eSSL
 * records of employee 1 on Thu 7, Mon 11 and Tue 12) and its gate (WfoEmployeeSetup.yaml: user 7 plain ESS)
 * @group Wfo
 * @group APIv2
 */
class WfoMyDaysAPITest extends KernelTestCase
{
    protected function setUp(): void
    {
        $connection = $this->getEntityManager()->getConnection();
        EvaluationServiceTest::populate($connection);
        TestDataService::truncateSpecificTables([WfoHistory::class]);
        ReportServiceTest::insertDay($connection, 1, '2027-01-05', [
            'status' => 'MISSED_OPEN',
            'is_final' => 1,
            'window_end' => '2027-01-19',
        ]);
        ReportServiceTest::insertDay($connection, 1, '2027-01-07', [
            'status' => 'MADE_UP',
            'is_final' => 1,
            'makeup_day' => '2027-01-08',
        ]);
        ReportServiceTest::insertDay($connection, 1, '2027-01-08', [
            'expected' => 'NONE',
            'status' => 'EXTRA',
            'is_final' => 1,
            'makeup_for' => '2027-01-07',
            'device_in' => '09:00:00',
            'device_out' => '18:00:00',
        ]);
        ReportServiceTest::insertDay($connection, 1, ReportServiceTest::TODAY);
        ReportServiceTest::insertDay($connection, 1, '2027-01-14');
        ReportServiceTest::insertDay($connection, 2, '2027-01-11', ['status' => 'ATTENDED', 'is_final' => 1]);
        ReportServiceTest::insertDay($connection, 2, ReportServiceTest::TODAY);
    }

    protected function tearDown(): void
    {
        EvaluationServiceTest::cleanUp($this->getEntityManager()->getConnection());
        TestDataService::truncateSpecificTables([WfoCorrection::class, WfoHistory::class]);
        parent::tearDown();
    }

    private function mockServices(?int $empNumber): void
    {
        $authUser = $this->getMockBuilder(MockAuthUser::class)
            ->onlyMethods(['getEmpNumber'])
            ->disableOriginalConstructor()
            ->getMock();
        $authUser->method('getEmpNumber')->willReturn($empNumber);
        $helper = $this->getMockBuilder(DateTimeHelperService::class)->onlyMethods(['getNow'])->getMock();
        $helper->method('getNow')->willReturn(new DateTime(ReportServiceTest::NOW_UTC, new DateTimeZone('UTC')));
        $this->createKernelWithMockServices([
            Services::AUTH_USER => $authUser,
            Services::DATETIME_HELPER_SERVICE => $helper,
        ]);
    }

    /**
     * @return array{0: array, 1: array} data and meta, without validating the query
     */
    private function getAll(?int $empNumber, array $query = []): array
    {
        $this->mockServices($empNumber);
        $result = (new WfoMyDaysAPI(new Request(new HttpRequest($query))))->getAll();
        return [$result->normalize(), $result->getMeta()->all()];
    }

    public function testOwnRowsNewestFirstUpToTodayWithTheOverlay(): void
    {
        [$data, $meta] = $this->getAll(1);
        $this->assertSame([
            [
                'date' => '2027-01-12',
                'status' => 'ATTENDED',
                'statusReason' => null,
                'deviceIn' => '09:00',
                'deviceOut' => null,
                'windowEnd' => null,
                'makeupDay' => null,
                'makeupFor' => null,
                'final' => false,
            ],
            [
                'date' => '2027-01-08',
                'status' => 'EXTRA',
                'statusReason' => null,
                'deviceIn' => '09:00',
                'deviceOut' => '18:00',
                'windowEnd' => null,
                'makeupDay' => null,
                'makeupFor' => '2027-01-07',
                'final' => true,
            ],
            [
                'date' => '2027-01-07',
                'status' => 'MADE_UP',
                'statusReason' => null,
                'deviceIn' => null,
                'deviceOut' => null,
                'windowEnd' => null,
                'makeupDay' => '2027-01-08',
                'makeupFor' => null,
                'final' => true,
            ],
            [
                'date' => '2027-01-05',
                'status' => 'MISSED_OPEN',
                'statusReason' => null,
                'deviceIn' => null,
                'deviceOut' => null,
                'windowEnd' => '2027-01-19',
                'makeupDay' => null,
                'makeupFor' => null,
                'final' => true,
            ],
        ], $data);
        $this->assertSame(['total' => 4, 'asOf' => '2027-01-11'], $meta);
    }

    /**
     * Review Focus 2: an empNumber in the query never selects another employee's rows
     */
    public function testEmpNumberParameterIsIgnored(): void
    {
        [$data, $meta] = $this->getAll(1, ['empNumber' => 2]);
        $this->assertSame(['2027-01-12', '2027-01-08', '2027-01-07', '2027-01-05'], array_column($data, 'date'));
        $this->assertSame(4, $meta['total']);

        [$data] = $this->getAll(2, ['empNumber' => 1]);
        $this->assertSame(['2027-01-12', '2027-01-11'], array_column($data, 'date'));
        $this->assertSame(['NOT_YET', 'ATTENDED'], array_column($data, 'status'));
    }

    public function testEmpNumberParameterFailsValidation(): void
    {
        $this->mockServices(1);
        $rules = (new WfoMyDaysAPI(new Request(new HttpRequest())))->getValidationRuleForGetAll();
        $this->expectException(InvalidParamException::class);
        Validator::validate(['empNumber' => 2], $rules);
    }

    public function testUserWithoutEmployeeIsForbidden(): void
    {
        $this->expectException(ForbiddenException::class);
        $this->getAll(null);
    }

    public function testDateRangeAndPaging(): void
    {
        [$data, $meta] = $this->getAll(1, ['fromDate' => '2027-01-06', 'toDate' => '2027-01-14']);
        $this->assertSame(['2027-01-14', '2027-01-12', '2027-01-08', '2027-01-07'], array_column($data, 'date'));
        $this->assertSame('NOT_YET', $data[0]['status']);
        $this->assertSame(4, $meta['total']);

        [$data, $meta] = $this->getAll(1, ['limit' => 2, 'offset' => 1]);
        $this->assertSame(['2027-01-08', '2027-01-07'], array_column($data, 'date'));
        $this->assertSame(4, $meta['total']);
    }

    public function testNoRowsYet(): void
    {
        [$data, $meta] = $this->getAll(3);
        $this->assertSame([], $data);
        $this->assertSame(0, $meta['total']);
    }

    public function testValidation(): void
    {
        $this->mockServices(1);
        $rules = (new WfoMyDaysAPI(new Request(new HttpRequest())))->getValidationRuleForGetAll();
        $this->assertTrue(Validator::validate(
            ['fromDate' => '2027-01-01', 'toDate' => '2027-01-31', 'limit' => 10, 'offset' => 0],
            $rules
        ));
        foreach ([['fromDate' => 'yesterday'], ['toDate' => '2027-13-01'], ['limit' => -1]] as $query) {
            try {
                Validator::validate($query, $rules);
                $this->fail('InvalidParamException expected for ' . json_encode($query));
            } catch (InvalidParamException $e) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testPlainEssMayRead(): void
    {
        TestDataService::populate(
            Config::get(Config::PLUGINS_DIR) . '/orangehrmWfoPlugin/test/fixtures/WfoEmployeeSetup.yaml',
            true
        );
        $fixtures = Config::get(Config::TEST_DIR) . '/phpunit/fixtures/';
        TestDataService::populate($fixtures . 'MenuItem.yaml', true);
        TestDataService::populate($fixtures . 'DataGroupPermission.yaml', true);
        $connection = $this->getEntityManager()->getConnection();
        $connection->executeStatement(
            "DELETE FROM ohrm_api_permission WHERE api_name LIKE 'OrangeHRM\\\\\\\\Wfo\\\\\\\\%'"
        );
        (new SchemaUpdate($connection))->apply();
        try {
            $kernel = $this->createKernelWithMockServices([
                Services::CLASS_HELPER => new ClassHelper(),
                Services::USER_SERVICE => new UserService(),
                Services::EMPLOYEE_SERVICE => new EmployeeService(),
                Services::PROJECT_SERVICE => new ProjectService(),
            ]);
            $manager = new BasicUserRoleManager();
            $manager->setUser($this->getEntityManager()->find(User::class, 7));
            $this->getContainer()->set(Services::USER_ROLE_MANAGER, $manager);

            $request = HttpRequest::create('/api/v2/wfo/my/days', 'GET');
            $request->attributes->set('_api', WfoMyDaysAPI::class);
            $controller = $this->getMockBuilder(AbstractRestController::class)
                ->disableOriginalConstructor()
                ->getMockForAbstractClass();
            (new ApiAuthorizationSubscriber())->onControllerEvent(
                new ControllerEvent($kernel, [$controller, 'handle'], $request, HttpKernelInterface::MAIN_REQUEST)
            );
            $this->addToAssertionCount(1);
        } finally {
            TestDataService::truncateSpecificTables([
                WfoRoleRule::class, User::class, Employee::class, EmployeeTerminationRecord::class, JobTitle::class,
            ]);
        }
    }
}
