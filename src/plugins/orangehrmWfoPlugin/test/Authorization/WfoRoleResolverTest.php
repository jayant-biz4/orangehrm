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

use Doctrine\DBAL\Exception\TableNotFoundException;
use OrangeHRM\Admin\Service\UserService;
use OrangeHRM\Config\Config;
use OrangeHRM\Core\Authorization\Manager\BasicUserRoleManager;
use OrangeHRM\Core\Helper\ClassHelper;
use OrangeHRM\Entity\Employee;
use OrangeHRM\Entity\EmployeeTerminationRecord;
use OrangeHRM\Entity\JobTitle;
use OrangeHRM\Entity\InterviewInterviewer;
use OrangeHRM\Entity\OAuthClient;
use OrangeHRM\Entity\PerformanceTrackerReviewer;
use OrangeHRM\Entity\ProjectAdmin;
use OrangeHRM\Entity\ReportTo;
use OrangeHRM\Entity\User;
use OrangeHRM\Entity\UserRole;
use OrangeHRM\Entity\Vacancy;
use OrangeHRM\Entity\WfoRoleRule;
use OrangeHRM\Framework\Services;
use OrangeHRM\Pim\Service\EmployeeService;
use OrangeHRM\Tests\Util\KernelTestCase;
use OrangeHRM\Tests\Util\TestDataService;
use OrangeHRM\Time\Service\ProjectService;
use OrangeHRM\Wfo\Authorization\WfoRoleResolver;
use OrangeHRM\Wfo\Dao\WfoRoleRuleDao;

/**
 * @group Wfo
 * @group Authorization
 */
class WfoRoleResolverTest extends KernelTestCase
{
    private WfoRoleResolver $resolver;

    protected function setUp(): void
    {
        // rows left by other suites would add Supervisor etc. to computed roles
        TestDataService::truncateSpecificTables([
            ReportTo::class,
            ProjectAdmin::class,
            Vacancy::class,
            InterviewInterviewer::class,
            PerformanceTrackerReviewer::class,
        ]);
        TestDataService::populate(
            Config::get(Config::PLUGINS_DIR) . '/orangehrmWfoPlugin/test/fixtures/WfoRoles.yaml'
        );
        $this->resolver = new WfoRoleResolver();
    }

    protected function tearDown(): void
    {
        TestDataService::truncateSpecificTables([
            WfoRoleRule::class,
            OAuthClient::class,
            User::class,
            Employee::class,
            EmployeeTerminationRecord::class,
            JobTitle::class,
        ]);
    }

    private function getUser(int $id): User
    {
        return $this->getEntityManager()->find(User::class, $id);
    }

    public function testHrBySubunitDescendant(): void
    {
        // rule on HR (2); employee 1 sits in its child sub-unit 5
        $this->assertEquals([WfoRoleResolver::ROLE_HR], $this->resolver->getRoleNames($this->getUser(1)));
        $this->assertTrue($this->resolver->isHr(1));
        // rule sub-unit itself matches
        $this->assertEquals([WfoRoleResolver::ROLE_HR], $this->resolver->getRoleNames($this->getUser(5)));
        // ancestor (Organization) and sibling branch (Engineering) do not
        $this->assertEquals([], $this->resolver->getRoleNames($this->getUser(8)));
        $this->assertEquals([], $this->resolver->getRoleNames($this->getUser(6)));
        $this->assertFalse($this->resolver->isHr(6));
    }

    public function testViewerByJobTitle(): void
    {
        $this->assertEquals([WfoRoleResolver::ROLE_VIEWER], $this->resolver->getRoleNames($this->getUser(2)));
        $this->assertFalse($this->resolver->isHr(2));
    }

    public function testNamedUser(): void
    {
        $this->assertEquals([WfoRoleResolver::ROLE_VIEWER], $this->resolver->getRoleNames($this->getUser(3)));
    }

    public function testServiceAccountExcluded(): void
    {
        // user 4 is in HR and has a USER rule, but is a client-credentials user
        $this->assertEquals([], $this->resolver->getRoleNames($this->getUser(4)));
        $this->assertFalse($this->resolver->isHr(4));
    }

    public function testTerminatedEmployeeExcluded(): void
    {
        $this->assertEquals([], $this->resolver->getRoleNames($this->getUser(7)));
    }

    public function testUserWithoutEmployee(): void
    {
        $this->createKernelWithMockServices([Services::USER_SERVICE => new UserService()]);
        $this->assertEquals([], $this->resolver->getRoleNames($this->getUser(9)));
        $this->assertFalse($this->resolver->isHr(9));
        $this->assertFalse($this->resolver->isHr(999));
    }

    public function testBothRoles(): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            "INSERT INTO ohrm_wfo_role_rule (role, rule_type, ref_id, created_at) VALUES ('VIEWER', 'USER', 1, NOW())"
        );
        $this->assertEquals(
            [WfoRoleResolver::ROLE_HR, WfoRoleResolver::ROLE_VIEWER],
            $this->resolver->getRoleNames($this->getUser(1))
        );
    }

    public function testPlannerRuleByUser(): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            "INSERT INTO ohrm_wfo_role_rule (role, rule_type, ref_id, created_at) VALUES ('PLANNER', 'USER', 6, NOW())"
        );
        $this->assertEquals([WfoRoleResolver::ROLE_PLANNER], $this->resolver->getRoleNames($this->getUser(6)));
        $this->assertTrue($this->resolver->isPlanner(6));
        $this->assertFalse($this->resolver->isHr(6));
        $this->assertFalse($this->resolver->isPlanner(2));
    }

    public function testViewerAndPlannerRoles(): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            "INSERT INTO ohrm_wfo_role_rule (role, rule_type, ref_id, created_at) VALUES ('PLANNER', 'USER', 2, NOW())"
        );
        $this->assertEquals(
            [WfoRoleResolver::ROLE_VIEWER, WfoRoleResolver::ROLE_PLANNER],
            $this->resolver->getRoleNames($this->getUser(2))
        );
    }

    public function testEmptyRuleTable(): void
    {
        TestDataService::truncateSpecificTables([WfoRoleRule::class]);
        $this->assertEquals([], $this->resolver->getRoleNames($this->getUser(1)));
    }

    public function testMissingRuleTableGrantsNothingAndRecovers(): void
    {
        $connection = $this->getEntityManager()->getConnection();
        $connection->executeStatement('RENAME TABLE ohrm_wfo_role_rule TO ohrm_wfo_role_rule_t5');
        try {
            $this->assertEquals([], $this->resolver->getRoleNames($this->getUser(1)));
            $this->assertFalse($this->resolver->isHr(1));
            $this->assertEquals(['Admin', 'ESS'], $this->computeRoleNames(5));
        } finally {
            $connection->executeStatement('RENAME TABLE ohrm_wfo_role_rule_t5 TO ohrm_wfo_role_rule');
        }
        // not cached: same instance resolves once the table exists
        $this->assertEquals([WfoRoleResolver::ROLE_HR], $this->resolver->getRoleNames($this->getUser(1)));
    }

    public function testComputeUserRolesWhenRuleTableMissing(): void
    {
        $dao = $this->getMockBuilder(WfoRoleRuleDao::class)
            ->onlyMethods(['getMatchingRoles'])
            ->getMock();
        $dao->method('getMatchingRoles')
            ->willThrowException($this->createMock(TableNotFoundException::class));
        $resolver = $this->getMockBuilder(WfoRoleResolver::class)
            ->onlyMethods(['getWfoRoleRuleDao'])
            ->getMock();
        $resolver->method('getWfoRoleRuleDao')->willReturn($dao);

        $this->assertEquals([], $resolver->getRoleNames($this->getUser(6)));
        $this->assertEquals(['ESS'], $this->computeRoleNames(6, $resolver));
    }

    public function testCachedPerUser(): void
    {
        $user = $this->getUser(1);
        $this->assertEquals([WfoRoleResolver::ROLE_HR], $this->resolver->getRoleNames($user));
        TestDataService::truncateSpecificTables([WfoRoleRule::class]);
        $this->assertEquals([WfoRoleResolver::ROLE_HR], $this->resolver->getRoleNames($user));
        $this->assertEquals([], (new WfoRoleResolver())->getRoleNames($user));
    }

    public function testComputeUserRolesAddsWfoRolesAndKeepsOthers(): void
    {
        $this->assertEquals(['Admin', 'ESS', 'WfoHr'], $this->computeRoleNames(5));
    }

    public function testPlainEssUnchanged(): void
    {
        $this->assertEquals(['ESS'], $this->computeRoleNames(6));
    }

    public function testComputeUserRolesServiceAccountUnchanged(): void
    {
        $this->assertEquals(['ESS'], $this->computeRoleNames(4));
    }

    /**
     * @return string[]
     */
    private function computeRoleNames(int $userId, ?WfoRoleResolver $resolver = null): array
    {
        $services = [
            Services::CLASS_HELPER => new ClassHelper(),
            Services::USER_SERVICE => new UserService(),
            Services::EMPLOYEE_SERVICE => new EmployeeService(),
            Services::PROJECT_SERVICE => new ProjectService(),
        ];
        if ($resolver !== null) {
            $services[Services::WFO_ROLE_RESOLVER] = $resolver;
        }
        $this->createKernelWithMockServices($services);
        $manager = new BasicUserRoleManager();
        $manager->setUser($this->getUser($userId));
        return array_map(fn (UserRole $role) => $role->getName(), $manager->getUserRolesForAuthUser());
    }
}
