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
use OrangeHRM\Core\Api\V2\Request;
use OrangeHRM\Core\Api\V2\Validator\Validator;
use OrangeHRM\Core\Authorization\Manager\BasicUserRoleManager;
use OrangeHRM\Core\Controller\Rest\V2\AbstractRestController;
use OrangeHRM\Core\Helper\ClassHelper;
use OrangeHRM\Core\Subscriber\ApiAuthorizationSubscriber;
use OrangeHRM\Core\Subscriber\ModuleNotAvailableSubscriber;
use OrangeHRM\Entity\Employee;
use OrangeHRM\Entity\EmployeeTerminationRecord;
use OrangeHRM\Entity\JobTitle;
use OrangeHRM\Entity\User;
use OrangeHRM\Framework\Http\Request as HttpRequest;
use OrangeHRM\Framework\Services;
use OrangeHRM\Installer\Migration\Fork\Wfo\SchemaUpdate;
use OrangeHRM\Pim\Service\EmployeeService;
use OrangeHRM\Tests\Util\KernelTestCase;
use OrangeHRM\Tests\Util\TestDataService;
use OrangeHRM\Tests\Wfo\Service\EvaluationServiceTest;
use OrangeHRM\Time\Service\ProjectService;
use OrangeHRM\Wfo\Api\WfoEvaluationAPI;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * POST /api/v2/wfo/evaluations: the re-run (fixture WfoEvaluation.yaml) and its gates (WfoEmployeeSetup.yaml:
 * user 1 WFO HR, 7 ESS)
 * @group Wfo
 * @group APIv2
 */
class WfoEvaluationAPITest extends KernelTestCase
{
    protected function tearDown(): void
    {
        $connection = $this->getEntityManager()->getConnection();
        $connection->executeStatement("UPDATE ohrm_module SET status = 0 WHERE name = 'wfo'");
        EvaluationServiceTest::cleanUp($connection);
        parent::tearDown();
    }

    private function create(array $body): array
    {
        EvaluationServiceTest::populate($this->getEntityManager()->getConnection());
        EvaluationServiceTest::mockNow($this, EvaluationServiceTest::NOW_UTC);
        $api = new WfoEvaluationAPI(new Request(new HttpRequest([], $body)));
        $this->assertTrue(Validator::validate($body, $api->getValidationRuleForCreate()));
        return $api->create()->normalize();
    }

    public function testReRunOneEmployee(): void
    {
        $this->assertSame(['evaluated' => 1], $this->create(['empNumber' => 1]));
        $this->assertSame(
            ['1'],
            array_map('strval', $this->getEntityManager()->getConnection()->fetchFirstColumn(
                'SELECT DISTINCT emp_number FROM ohrm_wfo_day_result'
            ))
        );
    }

    public function testReRunEveryone(): void
    {
        $this->assertSame(['evaluated' => 5], $this->create([]));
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

        $request = HttpRequest::create('/api/v2/wfo/evaluations', 'POST');
        $request->attributes->set('_api', WfoEvaluationAPI::class);
        $controller = $this->getMockBuilder(AbstractRestController::class)
            ->disableOriginalConstructor()
            ->getMockForAbstractClass();
        (new ApiAuthorizationSubscriber())->onControllerEvent(
            new ControllerEvent($kernel, [$controller, 'handle'], $request, HttpKernelInterface::MAIN_REQUEST)
        );
    }

    public function testWfoHrMayReRun(): void
    {
        $this->populateUsers();
        $this->authorize(1);
        $this->addToAssertionCount(1);
        TestDataService::truncateSpecificTables([User::class, Employee::class, EmployeeTerminationRecord::class, JobTitle::class]);
    }

    public function testEssMayNotReRun(): void
    {
        $this->populateUsers();
        try {
            $this->expectException(ForbiddenException::class);
            $this->authorize(7);
        } finally {
            TestDataService::truncateSpecificTables([User::class, Employee::class, EmployeeTerminationRecord::class, JobTitle::class]);
        }
    }

    public function testModuleOffRefusesTheReRun(): void
    {
        $this->getEntityManager()->getConnection()->executeStatement("UPDATE ohrm_module SET status = 0 WHERE name = 'wfo'");

        $this->expectException(ForbiddenException::class);
        (new ModuleNotAvailableSubscriber())->onRequestEvent(new RequestEvent(
            $this->createKernel(),
            HttpRequest::create('/api/v2/wfo/evaluations', 'POST'),
            HttpKernelInterface::MAIN_REQUEST
        ));
    }
}
