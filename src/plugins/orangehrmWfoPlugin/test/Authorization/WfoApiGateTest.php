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

namespace OrangeHRM\Tests\Wfo\Authorization;

use OrangeHRM\Admin\Service\UserService;
use OrangeHRM\Config\Config;
use OrangeHRM\Core\Api\V2\Exception\ForbiddenException;
use OrangeHRM\Core\Authorization\Manager\BasicUserRoleManager;
use OrangeHRM\Core\Controller\Common\DisabledModuleController;
use OrangeHRM\Core\Controller\Exception\RequestForwardableException;
use OrangeHRM\Core\Controller\Rest\V2\AbstractRestController;
use OrangeHRM\Core\Helper\ClassHelper;
use OrangeHRM\Core\Subscriber\ApiAuthorizationSubscriber;
use OrangeHRM\Core\Subscriber\ModuleNotAvailableSubscriber;
use OrangeHRM\Entity\Employee;
use OrangeHRM\Entity\EmployeeTerminationRecord;
use OrangeHRM\Entity\JobTitle;
use OrangeHRM\Entity\User;
use OrangeHRM\Framework\Http\Request;
use OrangeHRM\Framework\Services;
use OrangeHRM\Installer\Migration\Fork\Wfo\SchemaUpdate;
use OrangeHRM\Pim\Service\EmployeeService;
use OrangeHRM\Tests\Util\KernelTestCase;
use OrangeHRM\Tests\Util\TestDataService;
use OrangeHRM\Time\Service\ProjectService;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Yaml\Yaml;

/**
 * The two request-level gates (spec section 12), run through the real core subscribers:
 * - the module switch (ModuleNotAvailableSubscriber matches `/api/v2/{module}` against the `wfo` module row)
 * - API permission (ApiAuthorizationSubscriber, the check every real REST request goes through)
 * Users (WfoEmployeeSetup.yaml): 1 WFO HR, 5 Admin not in HR.
 *
 * @group Wfo
 * @group Authorization
 */
class WfoApiGateTest extends KernelTestCase
{
    private const ASSIGNMENT_RULE_REQUESTS = [
        ['GET', '/api/v2/wfo/assignment-rules'],
        ['POST', '/api/v2/wfo/assignment-rules'],
        ['DELETE', '/api/v2/wfo/assignment-rules'],
        ['PUT', '/api/v2/wfo/assignment-rules/{id}'],
        ['PUT', '/api/v2/wfo/assignment-rules/order'],
    ];

    protected function setUp(): void
    {
        $this->createKernel();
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
    }

    protected function tearDown(): void
    {
        $this->setWfoModuleStatus(0);
        TestDataService::truncateSpecificTables([
            User::class,
            Employee::class,
            EmployeeTerminationRecord::class,
            JobTitle::class,
        ]);
        parent::tearDown();
    }

    private function setWfoModuleStatus(int $status): void
    {
        $this->getEntityManager()->getConnection()
            ->executeStatement("UPDATE ohrm_module SET status = :status WHERE name = 'wfo'", ['status' => $status]);
    }

    private function requestEvent(string $path): RequestEvent
    {
        return new RequestEvent($this->createKernel(), Request::create($path), HttpKernelInterface::MAIN_REQUEST);
    }

    public function testModuleOffRefusesWfoApiWith403(): void
    {
        $this->setWfoModuleStatus(0);

        $this->expectException(ForbiddenException::class);
        (new ModuleNotAvailableSubscriber())->onRequestEvent($this->requestEvent('/api/v2/wfo/assignments'));
    }

    public function testModuleOffForwardsWfoPagesToDisabledModulePage(): void
    {
        $this->setWfoModuleStatus(0);

        try {
            (new ModuleNotAvailableSubscriber())->onRequestEvent($this->requestEvent('/wfo/viewSchedules'));
            $this->fail('Expected the request to be forwarded');
        } catch (RequestForwardableException $e) {
            $this->assertSame(DisabledModuleController::class . '::handle', $e->getController());
        }
    }

    public function testModuleOnLetsWfoApiThrough(): void
    {
        $this->setWfoModuleStatus(1);

        (new ModuleNotAvailableSubscriber())->onRequestEvent($this->requestEvent('/api/v2/wfo/assignments'));
        $this->addToAssertionCount(1);
    }

    public function testModuleOffDoesNotAffectOtherModules(): void
    {
        $this->setWfoModuleStatus(0);

        (new ModuleNotAvailableSubscriber())->onRequestEvent($this->requestEvent('/api/v2/pim/employees'));
        $this->addToAssertionCount(1);
    }

    private function dispatchApiRequest(int $userId, string $method, string $path): void
    {
        $routes = Yaml::parseFile(Config::get(Config::PLUGINS_DIR) . '/orangehrmWfoPlugin/config/routes.yaml');
        $api = null;
        foreach ($routes as $route) {
            if ($route['path'] === $path && in_array($method, $route['methods'], true)) {
                $api = $route['defaults']['_api'];
            }
        }
        $this->assertNotNull($api, "No $method route for $path");

        $kernel = $this->createKernelWithMockServices([
            Services::CLASS_HELPER => new ClassHelper(),
            Services::USER_SERVICE => new UserService(),
            Services::EMPLOYEE_SERVICE => new EmployeeService(),
            Services::PROJECT_SERVICE => new ProjectService(),
        ]);
        $manager = new BasicUserRoleManager();
        $manager->setUser($this->getEntityManager()->find(User::class, $userId));
        $this->getContainer()->set(Services::USER_ROLE_MANAGER, $manager);

        $request = Request::create($path, $method);
        $request->attributes->set('_api', $api);
        $controller = $this->getMockBuilder(AbstractRestController::class)
            ->disableOriginalConstructor()
            ->getMockForAbstractClass();
        $event = new ControllerEvent(
            $kernel,
            [$controller, 'handle'],
            $request,
            HttpKernelInterface::MAIN_REQUEST
        );
        (new ApiAuthorizationSubscriber())->onControllerEvent($event);
    }

    public function testAdminWithoutWfoHrIsRefusedOnAssignmentWrite(): void
    {
        $this->expectException(ForbiddenException::class);
        $this->dispatchApiRequest(5, 'POST', '/api/v2/wfo/assignments');
    }

    public function testAdminWithoutWfoHrIsRefusedOnAssignmentRead(): void
    {
        $this->expectException(ForbiddenException::class);
        $this->dispatchApiRequest(5, 'GET', '/api/v2/wfo/assignments');
    }

    public function testWfoHrPassesTheSameApiGate(): void
    {
        $this->dispatchApiRequest(1, 'POST', '/api/v2/wfo/assignments');
        $this->addToAssertionCount(1);
    }

    /**
     * Admin only reads it (WFO Policies marks the default); WFO HR and WFO Planner set it
     */
    public function testAdminReadsButCanNotSetTheDefaultPolicy(): void
    {
        $this->dispatchApiRequest(5, 'GET', '/api/v2/wfo/default-policy');
        $this->expectException(ForbiddenException::class);
        $this->dispatchApiRequest(5, 'PUT', '/api/v2/wfo/default-policy');
    }

    public function testPlannerSetsTheDefaultPolicyAndUploadsSchedules(): void
    {
        $this->makePlanner(7);
        $this->dispatchApiRequest(7, 'PUT', '/api/v2/wfo/default-policy');
        $this->dispatchApiRequest(7, 'GET', '/api/v2/wfo/bulk-assignments');
        $this->dispatchApiRequest(7, 'POST', '/api/v2/wfo/schedule-uploads');
        $this->dispatchApiRequest(7, 'PUT', '/api/v2/wfo/schedule-uploads');
        $this->addToAssertionCount(1);
    }

    private function makePlanner(int $userId): void
    {
        $this->getEntityManager()->getConnection()->insert('ohrm_wfo_role_rule', [
            'role' => 'PLANNER', 'rule_type' => 'USER', 'ref_id' => $userId, 'created_at' => '2026-12-28 00:00:00',
        ]);
    }

    public function testWfoHrReadsTheDefaultPolicy(): void
    {
        $this->dispatchApiRequest(1, 'GET', '/api/v2/wfo/default-policy');
        $this->addToAssertionCount(1);
    }

    /**
     * "Everyone else" is edited with the rules on Bulk Assignments, a WfoHr page
     */
    public function testWfoHrSetsTheDefaultPolicy(): void
    {
        $this->dispatchApiRequest(1, 'PUT', '/api/v2/wfo/default-policy');
        $this->addToAssertionCount(1);
    }

    public function testEssCanNotSetTheDefaultPolicy(): void
    {
        $this->expectException(ForbiddenException::class);
        $this->dispatchApiRequest(7, 'PUT', '/api/v2/wfo/default-policy');
    }

    public function testEssCanNotReadTheDefaultPolicy(): void
    {
        $this->expectException(ForbiddenException::class);
        $this->dispatchApiRequest(7, 'GET', '/api/v2/wfo/default-policy');
    }

    public function testBulkRunsAreForWfoHrOnly(): void
    {
        $this->dispatchApiRequest(1, 'GET', '/api/v2/wfo/bulk-assignments');
        $this->expectException(ForbiddenException::class);
        $this->dispatchApiRequest(5, 'GET', '/api/v2/wfo/bulk-assignments');
    }

    public function testOnlyWfoHrUploadsSchedules(): void
    {
        $this->dispatchApiRequest(1, 'POST', '/api/v2/wfo/schedule-uploads');
        $this->dispatchApiRequest(1, 'PUT', '/api/v2/wfo/schedule-uploads');
        $this->expectException(ForbiddenException::class);
        $this->dispatchApiRequest(5, 'POST', '/api/v2/wfo/schedule-uploads');
    }

    /**
     * Assignment rules are edited by WfoHr and WfoPlanner (Bulk Assignments); Admin no longer
     * @dataProvider dataProviderForRuleEditors
     */
    public function testWfoHrAndPlannerManageAssignmentRules(int $userId): void
    {
        $this->makePlanner(7);
        foreach (self::ASSIGNMENT_RULE_REQUESTS as [$method, $path]) {
            $this->dispatchApiRequest($userId, $method, $path);
        }
        $this->addToAssertionCount(1);
    }

    public function dataProviderForRuleEditors(): array
    {
        return ['WfoHr' => [1], 'WfoPlanner' => [7]];
    }

    /**
     * @dataProvider dataProviderForAssignmentRuleRequests
     */
    public function testAdminCanNotTouchAssignmentRules(string $method, string $path): void
    {
        $this->expectException(ForbiddenException::class);
        $this->dispatchApiRequest(5, $method, $path);
    }

    /**
     * @dataProvider dataProviderForAssignmentRuleRequests
     */
    public function testEssCanNotTouchAssignmentRules(string $method, string $path): void
    {
        $this->expectException(ForbiddenException::class);
        $this->dispatchApiRequest(7, $method, $path);
    }

    public function dataProviderForAssignmentRuleRequests(): array
    {
        $cases = [];
        foreach (self::ASSIGNMENT_RULE_REQUESTS as [$method, $path]) {
            $cases["$method $path"] = [$method, $path];
        }
        return $cases;
    }

    /**
     * Preview and apply are WfoHr only, as assignments are
     */
    public function testWfoHrAppliesAssignmentRules(): void
    {
        $this->dispatchApiRequest(1, 'GET', '/api/v2/wfo/assignment-rule-preview');
        $this->dispatchApiRequest(1, 'POST', '/api/v2/wfo/assignment-rule-runs');
        $this->addToAssertionCount(1);
    }

    /**
     * @dataProvider dataProviderForApplyRequests
     */
    public function testOthersCanNotApplyAssignmentRules(int $userId, string $method, string $path): void
    {
        $this->expectException(ForbiddenException::class);
        $this->dispatchApiRequest($userId, $method, $path);
    }

    public function dataProviderForApplyRequests(): array
    {
        $cases = [];
        foreach ([5 => 'Admin', 7 => 'ESS'] as $userId => $role) {
            $cases["$role previews"] = [$userId, 'GET', '/api/v2/wfo/assignment-rule-preview'];
            $cases["$role applies"] = [$userId, 'POST', '/api/v2/wfo/assignment-rule-runs'];
        }
        return $cases;
    }

    public function testJobTitleDefaultsRouteIsGone(): void
    {
        $routes = Yaml::parseFile(Config::get(Config::PLUGINS_DIR) . '/orangehrmWfoPlugin/config/routes.yaml');
        $this->assertNotContains('/api/v2/wfo/job-title-defaults', array_column($routes, 'path'));
    }
}
