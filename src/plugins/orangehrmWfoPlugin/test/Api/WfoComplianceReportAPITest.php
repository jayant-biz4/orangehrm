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
use OrangeHRM\Entity\WfoException;
use OrangeHRM\Entity\WfoRoleRule;
use OrangeHRM\Framework\Http\Request as HttpRequest;
use OrangeHRM\Framework\Services;
use OrangeHRM\Installer\Migration\Fork\Wfo\SchemaUpdate;
use OrangeHRM\Pim\Service\EmployeeService;
use OrangeHRM\Tests\Util\KernelTestCase;
use OrangeHRM\Tests\Util\TestDataService;
use OrangeHRM\Tests\Wfo\Service\ComplianceReportServiceTest;
use OrangeHRM\Tests\Wfo\Service\EvaluationServiceTest;
use OrangeHRM\Tests\Wfo\Service\ReportServiceTest;
use OrangeHRM\Time\Service\ProjectService;
use OrangeHRM\Wfo\Api\WfoComplianceDaysAPI;
use OrangeHRM\Wfo\Api\WfoComplianceReportAPI;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * /api/v2/wfo/reports/compliance and /reports/compliance/{empNumber}/days (rows from
 * ComplianceReportServiceTest::insertStatuses) and their gate (WfoEmployeeSetup.yaml: user 1 WFO HR, 5 Admin
 * and WFO viewer, 7 plain ESS)
 * @group Wfo
 * @group APIv2
 */
class WfoComplianceReportAPITest extends KernelTestCase
{
    private const RANGE = ['fromDate' => ComplianceReportServiceTest::FROM, 'toDate' => ComplianceReportServiceTest::TO];

    protected function setUp(): void
    {
        EvaluationServiceTest::populate($this->getEntityManager()->getConnection());
        EvaluationServiceTest::mockNow($this, ReportServiceTest::NOW_UTC);
    }

    protected function tearDown(): void
    {
        EvaluationServiceTest::cleanUp($this->getEntityManager()->getConnection());
        TestDataService::truncateSpecificTables([WfoCorrection::class, WfoException::class]);
        parent::tearDown();
    }

    public function testReport(): void
    {
        ComplianceReportServiceTest::insertStatuses($this);
        $query = self::RANGE + ['onlyWithViolations' => 'true', 'limit' => '1'];
        $api = new WfoComplianceReportAPI(new Request(new HttpRequest($query)));
        $this->assertTrue(Validator::validate($query, $api->getValidationRuleForGetAll()));
        $result = $api->getAll();
        $this->assertSame([[
            'empNumber' => 2,
            'employeeId' => 'E002',
            'name' => 'Ben Present',
            'terminationId' => null,
            'policy' => 'Standard',
            'required' => 3,
            'attended' => 0,
            'excused' => 0,
            'madeUp' => 1,
            'open' => 1,
            'violations' => 1,
            'missedWithoutApproval' => 2,
            'compliance' => 33.3,
        ]], $result->normalize());
        $this->assertSame(['total' => 1], $result->getMeta()->all());
    }

    public function testDays(): void
    {
        ComplianceReportServiceTest::insertStatuses($this);
        $query = self::RANGE + ['limit' => '2'];
        $api = new WfoComplianceDaysAPI(new Request(new HttpRequest($query, [], ['empNumber' => '2'])));
        $this->assertTrue(Validator::validate($query + ['empNumber' => '2'], $api->getValidationRuleForGetAll()));
        $result = $api->getAll();
        $data = $result->normalize();
        $this->assertSame(['2027-01-05', '2027-01-07'], array_column($data, 'date'));
        $this->assertSame('MADE_UP', $data[0]['status']);
        $this->assertArrayHasKey('exception', $data[0]);
        $this->assertArrayHasKey('correction', $data[0]);
        $this->assertSame(['total' => 6], $result->getMeta()->all());
    }

    /**
     * Ruling E: at most 366 days, both dates included (422 through GenericRestController)
     */
    public function testRangeOverAYearIsRefused(): void
    {
        $query = ['fromDate' => '2027-01-01', 'toDate' => '2028-01-02'];
        $api = new WfoComplianceReportAPI(new Request(new HttpRequest($query)));
        $this->assertTrue(Validator::validate($query, $api->getValidationRuleForGetAll()));
        try {
            $api->getAll();
            $this->fail('InvalidParamException expected');
        } catch (InvalidParamException $e) {
            $this->assertSame('The date range can be at most 366 days', $e->getMessage());
            $this->assertSame(['toDate'], $e->getNormalizedErrorBag()['invalidParamKeys']);
        }
        // 366 days
        $query = ['fromDate' => '2027-01-01', 'toDate' => '2028-01-01'];
        $this->assertSame([], (new WfoComplianceReportAPI(new Request(new HttpRequest($query))))->getAll()->normalize());
    }

    public function testInvalidParams(): void
    {
        foreach ([
            [],
            ['fromDate' => '2027-01-04'],
            ['fromDate' => '2027-01-10', 'toDate' => 'later'],
            ['fromDate' => '2027-01-10', 'toDate' => '2027-01-04'],
            self::RANGE + ['onlyWithViolations' => 'maybe'],
            self::RANGE + ['employmentStatusId' => '1'],
        ] as $query) {
            try {
                $api = new WfoComplianceReportAPI(new Request(new HttpRequest($query)));
                Validator::validate($query, $api->getValidationRuleForGetAll());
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
        $connection->insert('ohrm_wfo_role_rule', [
            'role' => WfoRoleRule::ROLE_VIEWER,
            'rule_type' => WfoRoleRule::RULE_TYPE_USER,
            'ref_id' => 5,
            'created_at' => '2026-12-01 00:00:00',
        ]);
    }

    private function authorize(int $userId, string $api, string $path): void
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

        $request = HttpRequest::create($path, 'GET');
        $request->attributes->set('_api', $api);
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

    private const APIS = [
        WfoComplianceReportAPI::class => '/api/v2/wfo/reports/compliance',
        WfoComplianceDaysAPI::class => '/api/v2/wfo/reports/compliance/2/days',
    ];

    public function testWfoHrAndViewerMayRead(): void
    {
        $this->populateUsers();
        try {
            foreach (self::APIS as $api => $path) {
                $this->authorize(1, $api, $path);
                $this->authorize(5, $api, $path);
                $this->addToAssertionCount(1);
            }
        } finally {
            $this->truncateUsers();
        }
    }

    public function testPlainEssMayNotRead(): void
    {
        $this->populateUsers();
        try {
            foreach (self::APIS as $api => $path) {
                try {
                    $this->authorize(7, $api, $path);
                    $this->fail('ForbiddenException expected for ' . $api);
                } catch (ForbiddenException $e) {
                    $this->addToAssertionCount(1);
                }
            }
        } finally {
            $this->truncateUsers();
        }
    }
}
