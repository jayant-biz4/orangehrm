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

use OrangeHRM\Authentication\Exception\ForbiddenException as PageForbiddenException;
use OrangeHRM\Core\Api\V2\Exception\ForbiddenException;
use OrangeHRM\Core\Controller\PublicControllerInterface;
use OrangeHRM\Framework\Http\Request;
use OrangeHRM\Tests\Wfo\Service\AbstractWfoEmployeeSetupTestCase;
use OrangeHRM\Wfo\Subscriber\WfoVisibilitySubscriber;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * The one gate for WFO pages and APIs. WfoEmployeeSetup.yaml: user 5 is Admin, 7 is ESS with a policy,
 * user 9 (added here) is ESS with no assignment.
 *
 * @group Wfo
 * @group Authorization
 */
class WfoVisibilitySubscriberTest extends AbstractWfoEmployeeSetupTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->getEntityManager()->getConnection()->executeStatement(
            "INSERT INTO ohrm_user (id, user_role_id, emp_number, user_name, user_password, status, deleted)
             VALUES (9, 2, 3, 'nobody', 'x', 1, 0)"
        );
    }

    private function dispatch(string $path, ?object $controller = null): void
    {
        $controller ??= new class () {
            public function handle(): void
            {
            }
        };
        $event = new ControllerEvent(
            $this->createMock(HttpKernelInterface::class),
            [$controller, 'handle'],
            Request::create($path),
            HttpKernelInterface::MAIN_REQUEST
        );
        (new WfoVisibilitySubscriber())->onControllerEvent($event);
    }

    private function assertRefused(string $path): void
    {
        // An API call gets a 403; a page or file gets the standard Forbidden page (the exception core's screen
        // authorization throws, which ScreenAuthorizationSubscriber turns into ForbiddenController)
        $expected = str_starts_with($path, '/api/') ? ForbiddenException::class : PageForbiddenException::class;
        try {
            $this->dispatch($path);
            $this->fail("Expected $path to be refused");
        } catch (ForbiddenException|PageForbiddenException $e) {
            $this->assertInstanceOf($expected, $e, $path);
        }
    }

    public function wfoPathProvider(): array
    {
        return [
            'page' => ['/wfo/viewMyWfo'],
            'schedule page' => ['/wfo/viewSchedules'],
            'export' => ['/wfo/export/daily.csv'],
            'api' => ['/api/v2/wfo/my/summary'],
            'api list' => ['/api/v2/wfo/assignments'],
        ];
    }

    /**
     * @dataProvider wfoPathProvider
     */
    public function testUserWithoutPolicyIsRefused(string $path): void
    {
        $this->actAs(9, 3);
        $this->assertRefused($path);
    }

    /**
     * @dataProvider wfoPathProvider
     */
    public function testPolicyHolderPasses(string $path): void
    {
        $this->actAs(7, 7);
        $this->dispatch($path);
        $this->addToAssertionCount(1);
    }

    /**
     * @dataProvider wfoPathProvider
     */
    public function testHrPasses(string $path): void
    {
        $this->actAs(2, 2);
        $this->dispatch($path);
        $this->addToAssertionCount(1);
    }

    public function testPlannerSeesWfo(): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            "INSERT INTO ohrm_wfo_role_rule (role, rule_type, ref_id, created_at) VALUES ('PLANNER', 'USER', 9, NOW())"
        );
        $this->actAs(9, 3);
        foreach (['/wfo/viewBulkAssignments', '/api/v2/wfo/assignment-rules'] as $path) {
            $this->dispatch($path);
        }
        $this->addToAssertionCount(1);
    }

    public function testAdminKeepsTheConfigurationPages(): void
    {
        $this->actAs(5, 5);
        foreach (['/wfo/viewWfoPolicies', '/wfo/viewWfoSettings', '/api/v2/wfo/policies', '/api/v2/wfo/settings'] as $path) {
            $this->dispatch($path);
        }
        $this->addToAssertionCount(1);
    }

    public function testOtherModulesAreNotGated(): void
    {
        $this->actAs(9, 3);
        foreach (['/api/v2/pim/employees', '/pim/viewEmployeeList', '/wfoo', '/api/v2/wfoo/x', '/'] as $path) {
            $this->dispatch($path);
        }
        $this->addToAssertionCount(1);
    }

    public function testPublicControllersAreNotGated(): void
    {
        $this->actAs(9, 3);
        $this->dispatch('/wfo/viewMyWfo', new class () implements PublicControllerInterface {
            public function handle(): void
            {
            }
        });
        $this->addToAssertionCount(1);
    }

    public function testRequestWithoutALoggedInUserIsLeftToTheAuthenticationGate(): void
    {
        $this->actAs(9, 3);
        $authUser = $this->getMockBuilder(\OrangeHRM\Tests\Util\Mock\MockAuthUser::class)
            ->onlyMethods(['getUserId'])
            ->disableOriginalConstructor()
            ->getMock();
        $authUser->method('getUserId')->willReturn(null);
        $this->getContainer()->set(\OrangeHRM\Framework\Services::AUTH_USER, $authUser);
        $this->dispatch('/wfo/viewMyWfo');
        $this->addToAssertionCount(1);
    }
}
