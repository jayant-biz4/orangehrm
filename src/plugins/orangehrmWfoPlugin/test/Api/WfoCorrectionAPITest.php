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
use OrangeHRM\Framework\Http\Request as HttpRequest;
use OrangeHRM\Framework\Services;
use OrangeHRM\Installer\Migration\Fork\Wfo\SchemaUpdate;
use OrangeHRM\Pim\Service\EmployeeService;
use OrangeHRM\Tests\Util\KernelTestCase;
use OrangeHRM\Tests\Util\TestDataService;
use OrangeHRM\Tests\Wfo\Service\CorrectionServiceTest;
use OrangeHRM\Tests\Wfo\Service\EvaluationServiceTest;
use OrangeHRM\Time\Service\ProjectService;
use OrangeHRM\Wfo\Api\WfoCorrectionAPI;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * /api/v2/wfo/corrections (fixture WfoEvaluation.yaml, auth user employee 6, today 2027-01-29) and its gate
 * (WfoEmployeeSetup.yaml: user 1 WFO HR, 7 ESS)
 * @group Wfo
 * @group APIv2
 */
class WfoCorrectionAPITest extends KernelTestCase
{
    private int $authEmpNumber = 6;

    protected function setUp(): void
    {
        EvaluationServiceTest::populate($this->getEntityManager()->getConnection());
        TestDataService::truncateSpecificTables([WfoHistory::class]);
    }

    protected function tearDown(): void
    {
        EvaluationServiceTest::cleanUp($this->getEntityManager()->getConnection());
        TestDataService::truncateSpecificTables([WfoCorrection::class, WfoHistory::class]);
        parent::tearDown();
    }

    private function api(array $query = [], array $body = []): WfoCorrectionAPI
    {
        CorrectionServiceTest::actAs($this, $this->authEmpNumber, CorrectionServiceTest::NOW_UTC);
        return new WfoCorrectionAPI(new Request(new HttpRequest($query, $body)));
    }

    private function create(array $body): array
    {
        $api = $this->api([], $body);
        $this->assertTrue(Validator::validate($body, $api->getValidationRuleForCreate()));
        return $api->create()->normalize();
    }

    private function body(array $changes = []): array
    {
        return array_merge(['empNumber' => 2, 'date' => '2027-01-05', 'present' => true, 'reason' => 'Device down'], $changes);
    }

    public function testCreateListAndDelete(): void
    {
        $created = $this->create($this->body());
        $this->assertSame(
            ['empNumber' => 2, 'date' => '2027-01-05', 'present' => true, 'reason' => 'Device down'],
            array_diff_key($created, ['id' => 0])
        );
        $this->assertSame('ATTENDED_MANUAL', $this->getEntityManager()->getConnection()->fetchOne(
            "SELECT status FROM ohrm_wfo_day_result WHERE emp_number = 2 AND date = '2027-01-05'"
        ));
        // upsert on (employee, date)
        $again = $this->create($this->body(['present' => false, 'reason' => 'Wrong tap']));
        $this->assertSame($created['id'], $again['id']);
        $this->assertFalse($again['present']);

        $query = ['empNumber' => 2, 'fromDate' => '2027-01-01', 'toDate' => '2027-01-31'];
        $api = $this->api($query);
        $this->assertTrue(Validator::validate($query, $api->getValidationRuleForGetAll()));
        $result = $api->getAll();
        $this->assertSame([$created['id']], array_column($result->normalize(), 'id'));
        $this->assertSame(1, $result->getMeta()->get('total'));

        $body = ['ids' => [$created['id']]];
        $api = $this->api([], $body);
        $this->assertTrue(Validator::validate($body, $api->getValidationRuleForDelete()));
        $this->assertSame([$created['id']], $api->delete()->normalize());
        $this->assertSame([], $this->api(['empNumber' => 2])->getAll()->normalize());
    }

    public function testReasonIsRequiredUpTo255Characters(): void
    {
        $rules = $this->api()->getValidationRuleForCreate();
        foreach ([['reason' => ''], ['reason' => str_repeat('x', 256)], ['reason' => null]] as $changes) {
            try {
                Validator::validate($this->body($changes), $rules);
                $this->fail('InvalidParamException expected');
            } catch (InvalidParamException $e) {
                $this->assertArrayHasKey('reason', $e->getErrorBag());
            }
        }
        $body = $this->body();
        unset($body['reason']);
        $this->expectException(InvalidParamException::class);
        Validator::validate($body, $rules);
    }

    public function testFutureDateIs422(): void
    {
        try {
            $this->create($this->body(['date' => '2027-01-30']));
            $this->fail('InvalidParamException expected');
        } catch (InvalidParamException $e) {
            $this->assertArrayHasKey('date', $e->getErrorBag());
        }
    }

    public function testOwnRecordIs403(): void
    {
        $this->authEmpNumber = 2;
        $this->expectException(ForbiddenException::class);
        $this->create($this->body());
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

    private function authorize(int $userId, string $method): void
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

        $request = HttpRequest::create('/api/v2/wfo/corrections', $method);
        $request->attributes->set('_api', WfoCorrectionAPI::class);
        $controller = $this->getMockBuilder(AbstractRestController::class)
            ->disableOriginalConstructor()
            ->getMockForAbstractClass();
        (new ApiAuthorizationSubscriber())->onControllerEvent(
            new ControllerEvent($kernel, [$controller, 'handle'], $request, HttpKernelInterface::MAIN_REQUEST)
        );
    }

    private function truncateUsers(): void
    {
        TestDataService::truncateSpecificTables([User::class, Employee::class, EmployeeTerminationRecord::class, JobTitle::class]);
    }

    public function testWfoHrMayCorrect(): void
    {
        $this->populateUsers();
        try {
            foreach (['GET', 'POST', 'DELETE'] as $method) {
                $this->authorize(1, $method);
            }
            $this->addToAssertionCount(1);
        } finally {
            $this->truncateUsers();
        }
    }

    public function testEssMayNotCorrect(): void
    {
        $this->populateUsers();
        try {
            $this->expectException(ForbiddenException::class);
            $this->authorize(7, 'POST');
        } finally {
            $this->truncateUsers();
        }
    }
}
