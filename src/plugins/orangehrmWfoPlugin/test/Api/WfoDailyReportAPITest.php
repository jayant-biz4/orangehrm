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

use OrangeHRM\Admin\Service\UserService;
use OrangeHRM\Config\Config;
use OrangeHRM\Core\Api\V2\Exception\ForbiddenException;
use OrangeHRM\Core\Api\V2\Exception\InvalidParamException;
use OrangeHRM\Core\Api\V2\Request;
use OrangeHRM\Core\Api\V2\Validator\Validator;
use OrangeHRM\Core\Authorization\Manager\BasicUserRoleManager;
use OrangeHRM\Core\Controller\Rest\V2\AbstractRestController;
use OrangeHRM\Core\Helper\ClassHelper;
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
use OrangeHRM\Tests\Util\TestDataService;
use OrangeHRM\Tests\Wfo\Service\EvaluationServiceTest;
use OrangeHRM\Tests\Wfo\Service\ReportServiceTest;
use OrangeHRM\Time\Service\ProjectService;
use OrangeHRM\Wfo\Api\WfoDailyReportAPI;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * /api/v2/wfo/reports/daily (fixture WfoEvaluation.yaml, now Tue 2027-01-12 13:30 in India: asOf 2027-01-11)
 * and its gate (WfoEmployeeSetup.yaml: user 1 WFO HR, 5 Admin, 7 plain ESS)
 * @group Wfo
 * @group APIv2
 */
class WfoDailyReportAPITest extends KernelTestCase
{
    protected function setUp(): void
    {
        EvaluationServiceTest::populate($this->getEntityManager()->getConnection());
        EvaluationServiceTest::mockNow($this, ReportServiceTest::NOW_UTC);
    }

    protected function tearDown(): void
    {
        EvaluationServiceTest::cleanUp($this->getEntityManager()->getConnection());
        TestDataService::truncateSpecificTables([WfoCorrection::class, WfoHistory::class]);
        parent::tearDown();
    }

    private function getAll(array $query): array
    {
        $api = new WfoDailyReportAPI(new Request(new HttpRequest($query)));
        $this->assertTrue(Validator::validate($query, $api->getValidationRuleForGetAll()));
        $result = $api->getAll();
        return [$result->normalize(), $result->getMeta()->all()];
    }

    public function testTodayIsProvisionalWithTheOverlay(): void
    {
        $connection = $this->getEntityManager()->getConnection();
        ReportServiceTest::insertDay($connection, 1, ReportServiceTest::TODAY);
        ReportServiceTest::insertDay($connection, 2, ReportServiceTest::TODAY);
        ReportServiceTest::insertDay($connection, 3, ReportServiceTest::TODAY, ['expected' => 'NONE', 'status' => 'EXTRA']);

        [$data, $meta] = $this->getAll(['date' => ReportServiceTest::TODAY, 'limit' => 1]);
        $this->assertSame([[
            'empNumber' => 2,
            'employeeId' => 'E002',
            'name' => 'Ben Present',
            'location' => null,
            'subunit' => null,
            'jobTitle' => null,
            'policy' => 'Standard',
            'reason' => 'SCHEDULED',
            'status' => 'NOT_YET',
            'statusReason' => null,
            'webPunchOnly' => false,
            'deviceIn' => null,
            'deviceOut' => null,
            'final' => false,
            'correction' => null,
        ]], $data);
        $this->assertSame([
            'total' => 2,
            'totals' => ['expected' => 2, 'attended' => 1, 'excused' => 0, 'missed' => 0],
            'asOf' => '2027-01-11',
            'provisional' => true,
        ], $meta);

        [$data, $meta] = $this->getAll(['date' => ReportServiceTest::TODAY, 'tab' => 'extra', 'status' => 'EXTRA']);
        $this->assertSame([3], array_column($data, 'empNumber'));
        $this->assertSame(1, $meta['total']);
    }

    public function testFinalDateIsNotProvisional(): void
    {
        ReportServiceTest::insertDay(
            $this->getEntityManager()->getConnection(),
            1,
            '2027-01-05',
            ['status' => 'MISSED_OPEN', 'is_final' => 1]
        );
        [$data, $meta] = $this->getAll(['date' => '2027-01-05']);
        $this->assertSame(['MISSED_OPEN'], array_column($data, 'status'));
        $this->assertFalse($meta['provisional']);
    }

    /**
     * Review Focus 1
     */
    public function testDateWithoutRowsIsAnEmptyList(): void
    {
        [$data, $meta] = $this->getAll(['date' => '2026-06-01', 'subunitId' => 1]);
        $this->assertSame([], $data);
        $this->assertSame(0, $meta['total']);
        $this->assertSame(['expected' => 0, 'attended' => 0, 'excused' => 0, 'missed' => 0], $meta['totals']);
        $this->assertFalse($meta['provisional']);
    }

    public function testInvalidParams(): void
    {
        $rules = (new WfoDailyReportAPI(new Request(new HttpRequest())))->getValidationRuleForGetAll();
        foreach ([[], ['date' => 'today'], ['date' => '2027-01-05', 'tab' => 'all'], ['date' => '2027-01-05', 'status' => 'GONE']] as $query) {
            try {
                Validator::validate($query, $rules);
                $this->fail('InvalidParamException expected for ' . json_encode($query));
            } catch (InvalidParamException $e) {
                $this->addToAssertionCount(1);
            }
        }
    }

    private function populateUsers(): void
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
        // the Admin (user 5) is also a WFO viewer
        $connection->insert('ohrm_wfo_role_rule', [
            'role' => WfoRoleRule::ROLE_VIEWER,
            'rule_type' => WfoRoleRule::RULE_TYPE_USER,
            'ref_id' => 5,
            'created_at' => '2026-12-01 00:00:00',
        ]);
    }

    private function authorize(int $userId): void
    {
        $kernel = $this->createKernelWithMockServices([
            Services::CLASS_HELPER => new ClassHelper(),
            Services::USER_SERVICE => new UserService(),
            Services::EMPLOYEE_SERVICE => new EmployeeService(),
            Services::PROJECT_SERVICE => new ProjectService(),
        ]);
        $manager = new BasicUserRoleManager();
        $manager->setUser($this->getEntityManager()->find(User::class, $userId));
        $this->getContainer()->set(Services::USER_ROLE_MANAGER, $manager);

        $request = HttpRequest::create('/api/v2/wfo/reports/daily', 'GET');
        $request->attributes->set('_api', WfoDailyReportAPI::class);
        $controller = $this->getMockBuilder(AbstractRestController::class)
            ->disableOriginalConstructor()
            ->getMockForAbstractClass();
        (new ApiAuthorizationSubscriber())->onControllerEvent(
            new ControllerEvent($kernel, [$controller, 'handle'], $request, HttpKernelInterface::MAIN_REQUEST)
        );
    }

    private function truncateUsers(): void
    {
        TestDataService::truncateSpecificTables([
            WfoRoleRule::class, User::class, Employee::class, EmployeeTerminationRecord::class, JobTitle::class,
        ]);
    }

    public function testWfoHrAndViewerMayRead(): void
    {
        $this->populateUsers();
        try {
            $this->authorize(1);
            $this->authorize(5);
            $this->addToAssertionCount(1);
        } finally {
            $this->truncateUsers();
        }
    }

    public function testPlainEssMayNotRead(): void
    {
        $this->populateUsers();
        try {
            $this->expectException(ForbiddenException::class);
            $this->authorize(7);
        } finally {
            $this->truncateUsers();
        }
    }

    public function testAdminWithoutTheViewerRoleMayNotRead(): void
    {
        $this->populateUsers();
        try {
            $this->getEntityManager()->getConnection()->executeStatement(
                "DELETE FROM ohrm_wfo_role_rule WHERE role = 'VIEWER'"
            );
            $this->expectException(ForbiddenException::class);
            $this->authorize(5);
        } finally {
            $this->truncateUsers();
        }
    }
}
