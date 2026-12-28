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
use Doctrine\DBAL\DriverManager;
use OrangeHRM\Admin\Service\UserService;
use OrangeHRM\Config\Config;
use OrangeHRM\Core\Api\V2\Exception\ForbiddenException;
use OrangeHRM\Core\Api\V2\Exception\InvalidParamException;
use OrangeHRM\Core\Api\V2\Exception\RecordNotFoundException;
use OrangeHRM\Core\Service\DateTimeHelperService;
use OrangeHRM\Entity\Employee;
use OrangeHRM\Entity\EmployeeTerminationRecord;
use OrangeHRM\Entity\JobTitle;
use OrangeHRM\Entity\OAuthClient;
use OrangeHRM\Entity\User;
use OrangeHRM\Entity\WfoHistory;
use OrangeHRM\Entity\WfoRoleRule;
use OrangeHRM\Framework\Services;
use OrangeHRM\Tests\Util\KernelTestCase;
use OrangeHRM\Tests\Util\Mock\MockAuthUser;
use OrangeHRM\Tests\Util\TestDataService;
use OrangeHRM\Wfo\Authorization\WfoRoleResolver;
use OrangeHRM\Wfo\Dao\WfoRoleRuleDao;
use OrangeHRM\Wfo\Service\WfoRoleRuleService;

/**
 * Users in WfoRoleRules.yaml: 1 HR (sub-unit rule), 2 viewer (job title rule), 5 Admin only,
 * 6 Admin and HR, 4 service account, 7 deleted, 8 terminated employee
 *
 * @group Wfo
 * @group Service
 */
class WfoRoleRuleServiceTest extends KernelTestCase
{
    private WfoRoleRuleService $service;

    protected function setUp(): void
    {
        TestDataService::populate(
            Config::get(Config::PLUGINS_DIR) . '/orangehrmWfoPlugin/test/fixtures/WfoRoleRules.yaml'
        );
        TestDataService::truncateSpecificTables([WfoHistory::class]);
        $this->service = new WfoRoleRuleService();
    }

    protected function tearDown(): void
    {
        TestDataService::truncateSpecificTables([
            WfoHistory::class,
            WfoRoleRule::class,
            OAuthClient::class,
            User::class,
            Employee::class,
            EmployeeTerminationRecord::class,
            JobTitle::class,
        ]);
    }

    private function actAs(int $userId): void
    {
        /** @var User $user */
        $user = $this->getEntityManager()->find(User::class, $userId);
        $authUser = $this->getMockBuilder(MockAuthUser::class)
            ->onlyMethods(['getUserId', 'getUserRoleName'])
            ->disableOriginalConstructor()
            ->getMock();
        $authUser->method('getUserId')->willReturn($userId);
        $authUser->method('getUserRoleName')->willReturn($user->getUserRole()->getName());
        $helper = $this->getMockBuilder(DateTimeHelperService::class)
            ->onlyMethods(['getNow'])
            ->getMock();
        $helper->method('getNow')->willReturn(new DateTime('2026-12-12 10:00:00', new DateTimeZone('UTC')));
        $this->createKernelWithMockServices([
            Services::AUTH_USER => $authUser,
            Services::USER_SERVICE => new UserService(),
            Services::DATETIME_HELPER_SERVICE => $helper,
        ]);
    }

    private function removeHrRules(): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            "DELETE FROM ohrm_wfo_role_rule WHERE role = 'HR'"
        );
    }

    private function addRuleBySql(string $role, string $ruleType, int $refId): int
    {
        $connection = $this->getEntityManager()->getConnection();
        $connection->executeStatement(
            'INSERT INTO ohrm_wfo_role_rule (role, rule_type, ref_id, created_at) VALUES (?, ?, ?, NOW())',
            [$role, $ruleType, $refId]
        );
        return (int)$connection->lastInsertId();
    }

    private function countRules(string $role): int
    {
        return count($this->getEntityManager()->getRepository(WfoRoleRule::class)->findBy(['role' => $role]));
    }

    public function testAdminBootstrapsFirstHrRule(): void
    {
        $this->removeHrRules();
        $this->actAs(5);
        $rule = $this->service->addRule(WfoRoleRule::ROLE_HR, WfoRoleRule::RULE_TYPE_SUBUNIT, 3);

        $this->assertNotNull($rule->getId());
        $this->assertEquals(WfoRoleRule::ROLE_HR, $rule->getRole());
        $this->assertEquals(WfoRoleRule::RULE_TYPE_SUBUNIT, $rule->getRuleType());
        $this->assertEquals(3, $rule->getRefId());
        $this->assertEquals(5, $rule->getCreatedBy()->getId());
        $this->assertEquals('2026-12-12 10:00:00', $rule->getCreatedAt()->format('Y-m-d H:i:s'));
    }

    public function testHrBootstrapFlag(): void
    {
        // an active user is HR: closed for everyone
        $this->actAs(5);
        $this->assertFalse($this->service->isHrBootstrapOpen());
        $this->actAs(1);
        $this->assertFalse($this->service->isHrBootstrapOpen());

        // nobody resolves to HR: open for an Admin only
        $this->removeHrRules();
        $this->addRuleBySql(WfoRoleRule::ROLE_HR, WfoRoleRule::RULE_TYPE_USER, 8);
        $this->actAs(5);
        $this->assertTrue($this->service->isHrBootstrapOpen());
        $this->actAs(2);
        $this->assertFalse($this->service->isHrBootstrapOpen());
    }

    public function testAdminCannotAddHrRuleOnceOneExists(): void
    {
        $this->actAs(5);
        $this->expectException(ForbiddenException::class);
        $this->service->addRule(WfoRoleRule::ROLE_HR, WfoRoleRule::RULE_TYPE_USER, 5);
    }

    /**
     * HR rules exist, but none resolves to an active user: the HR team is empty, so the Admin bootstrap is open
     * @dataProvider dataProviderForTestAdminBootstrapsWhenNoActiveUserIsHr
     */
    public function testAdminBootstrapsWhenNoActiveUserIsHr(string $ruleType, int $refId): void
    {
        $this->removeHrRules();
        $this->addRuleBySql(WfoRoleRule::ROLE_HR, $ruleType, $refId);
        $this->actAs(5);
        $this->service->addRule(WfoRoleRule::ROLE_HR, WfoRoleRule::RULE_TYPE_SUBUNIT, 3);
        $this->assertEquals(2, $this->countRules(WfoRoleRule::ROLE_HR));
    }

    public function dataProviderForTestAdminBootstrapsWhenNoActiveUserIsHr(): array
    {
        return [
            'only matching user is terminated' => [WfoRoleRule::RULE_TYPE_USER, 8],
            'only matching user is a service account' => [WfoRoleRule::RULE_TYPE_USER, 4],
            'only matching user is deleted' => [WfoRoleRule::RULE_TYPE_USER, 7],
            'job title with no employees' => [WfoRoleRule::RULE_TYPE_JOB_TITLE, 3],
        ];
    }

    /**
     * @dataProvider dataProviderForTestAdminRefusedWhileAnActiveUserIsHr
     */
    public function testAdminRefusedWhileAnActiveUserIsHr(string $ruleType, int $refId): void
    {
        $this->removeHrRules();
        $this->addRuleBySql(WfoRoleRule::ROLE_HR, $ruleType, $refId);
        $this->actAs(5);
        $this->expectException(ForbiddenException::class);
        $this->service->addRule(WfoRoleRule::ROLE_HR, WfoRoleRule::RULE_TYPE_SUBUNIT, 3);
    }

    public function dataProviderForTestAdminRefusedWhileAnActiveUserIsHr(): array
    {
        return [
            'user rule' => [WfoRoleRule::RULE_TYPE_USER, 1],
            'job title rule' => [WfoRoleRule::RULE_TYPE_JOB_TITLE, 1],
            // HR (2): user 1 sits in its child sub-unit, user 6 in it
            'sub-unit rule' => [WfoRoleRule::RULE_TYPE_SUBUNIT, 2],
        ];
    }

    public function testAdminWhoIsHrAddsHrRule(): void
    {
        $this->actAs(6);
        $this->service->addRule(WfoRoleRule::ROLE_HR, WfoRoleRule::RULE_TYPE_USER, 5);
        $this->assertEquals(2, $this->countRules(WfoRoleRule::ROLE_HR));
    }

    public function testHrAddsHrRule(): void
    {
        $this->actAs(1);
        $rule = $this->service->addRule(WfoRoleRule::ROLE_HR, WfoRoleRule::RULE_TYPE_JOB_TITLE, 2);
        $this->assertEquals(1, $rule->getCreatedBy()->getId());
        $this->assertEquals(2, $this->countRules(WfoRoleRule::ROLE_HR));
    }

    public function testOtherUserCannotAddHrRule(): void
    {
        // user 2 is a viewer, not HR or Admin
        $this->actAs(2);
        $this->expectException(ForbiddenException::class);
        $this->service->addRule(WfoRoleRule::ROLE_HR, WfoRoleRule::RULE_TYPE_USER, 2);
    }

    public function testOtherUserCannotBootstrapHrRule(): void
    {
        $this->removeHrRules();
        $this->actAs(2);
        $this->expectException(ForbiddenException::class);
        $this->service->addRule(WfoRoleRule::ROLE_HR, WfoRoleRule::RULE_TYPE_USER, 2);
    }

    public function testHrCannotAddViewerRule(): void
    {
        $this->actAs(1);
        $this->expectException(ForbiddenException::class);
        $this->service->addRule(WfoRoleRule::ROLE_VIEWER, WfoRoleRule::RULE_TYPE_USER, 3);
    }

    public function testAdminAddsViewerRule(): void
    {
        $this->actAs(5);
        $this->service->addRule(WfoRoleRule::ROLE_VIEWER, WfoRoleRule::RULE_TYPE_USER, 3);
        $this->assertEquals(2, $this->countRules(WfoRoleRule::ROLE_VIEWER));
    }

    public function testServiceAccountUserRuleRefused(): void
    {
        $this->actAs(1);
        $this->expectException(InvalidParamException::class);
        $this->service->addRule(WfoRoleRule::ROLE_HR, WfoRoleRule::RULE_TYPE_USER, 4);
    }

    /**
     * @dataProvider dataProviderForTestInvalidRefRefused
     */
    public function testInvalidRefRefused(string $ruleType, int $refId): void
    {
        $this->actAs(1);
        try {
            $this->service->addRule(WfoRoleRule::ROLE_HR, $ruleType, $refId);
            $this->fail('Expected InvalidParamException');
        } catch (InvalidParamException $e) {
            $this->assertEquals(['refId'], array_keys($e->getErrorBag()));
        }
        $this->assertEquals(1, $this->countRules(WfoRoleRule::ROLE_HR));
    }

    public function dataProviderForTestInvalidRefRefused(): array
    {
        return [
            'unknown sub-unit' => [WfoRoleRule::RULE_TYPE_SUBUNIT, 99],
            'unknown job title' => [WfoRoleRule::RULE_TYPE_JOB_TITLE, 99],
            'deleted job title' => [WfoRoleRule::RULE_TYPE_JOB_TITLE, 3],
            'unknown user' => [WfoRoleRule::RULE_TYPE_USER, 99],
            'deleted user' => [WfoRoleRule::RULE_TYPE_USER, 7],
            'duplicate' => [WfoRoleRule::RULE_TYPE_SUBUNIT, 2],
        ];
    }

    public function testCannotDeleteLastHrRule(): void
    {
        $this->actAs(1);
        $this->expectException(InvalidParamException::class);
        $this->service->deleteRule(1);
    }

    public function testAdminCannotDeleteLastHrRule(): void
    {
        $this->actAs(5);
        try {
            $this->service->deleteRule(1);
            $this->fail('Expected InvalidParamException');
        } catch (InvalidParamException $e) {
        }
        // Admin and HR in one user: same answer
        $this->actAs(6);
        try {
            $this->service->deleteRule(1);
            $this->fail('Expected InvalidParamException');
        } catch (InvalidParamException $e) {
        }
        $this->assertEquals(1, $this->countRules(WfoRoleRule::ROLE_HR));
    }

    public function testCannotDeleteEveryHrRuleAtOnce(): void
    {
        $id = $this->addRuleBySql(WfoRoleRule::ROLE_HR, WfoRoleRule::RULE_TYPE_USER, 5);
        $this->actAs(1);
        $this->expectException(InvalidParamException::class);
        $this->service->deleteRules([1, $id]);
    }

    public function testHrDeletesHrRuleWhenAnotherRemains(): void
    {
        $id = $this->addRuleBySql(WfoRoleRule::ROLE_HR, WfoRoleRule::RULE_TYPE_USER, 5);
        $this->actAs(1);
        $this->service->deleteRule($id);
        $this->assertEquals(1, $this->countRules(WfoRoleRule::ROLE_HR));
    }

    public function testAdminCannotDeleteHrRuleWhenAnotherRemains(): void
    {
        $id = $this->addRuleBySql(WfoRoleRule::ROLE_HR, WfoRoleRule::RULE_TYPE_USER, 3);
        $this->actAs(5);
        $this->expectException(ForbiddenException::class);
        $this->service->deleteRule($id);
    }

    public function testAdminDeletesDeadHrRuleWhileNoActiveUserIsHr(): void
    {
        $this->removeHrRules();
        $deadId = $this->addRuleBySql(WfoRoleRule::ROLE_HR, WfoRoleRule::RULE_TYPE_USER, 8);
        $this->addRuleBySql(WfoRoleRule::ROLE_HR, WfoRoleRule::RULE_TYPE_JOB_TITLE, 3);
        $this->actAs(5);
        $this->service->deleteRule($deadId);
        $this->assertEquals(1, $this->countRules(WfoRoleRule::ROLE_HR));
    }

    public function testHrCannotDeleteViewerRule(): void
    {
        $this->actAs(1);
        $this->expectException(ForbiddenException::class);
        $this->service->deleteRule(2);
    }

    public function testAdminDeletesViewerRule(): void
    {
        $this->actAs(5);
        $this->service->deleteRule(2);
        $this->assertEquals(0, $this->countRules(WfoRoleRule::ROLE_VIEWER));
    }

    public function testAdminAddsPlannerRule(): void
    {
        $this->actAs(5);
        $this->service->addRule(WfoRoleRule::ROLE_PLANNER, WfoRoleRule::RULE_TYPE_USER, 3);
        $this->assertEquals(1, $this->countRules(WfoRoleRule::ROLE_PLANNER));
    }

    public function testHrCannotAddPlannerRule(): void
    {
        $this->actAs(1);
        $this->expectException(ForbiddenException::class);
        $this->service->addRule(WfoRoleRule::ROLE_PLANNER, WfoRoleRule::RULE_TYPE_USER, 3);
    }

    public function testHrCannotDeletePlannerRule(): void
    {
        $id = $this->addRuleBySql(WfoRoleRule::ROLE_PLANNER, WfoRoleRule::RULE_TYPE_USER, 3);
        $this->actAs(1);
        $this->expectException(ForbiddenException::class);
        $this->service->deleteRule($id);
    }

    public function testAdminDeletesPlannerRule(): void
    {
        $id = $this->addRuleBySql(WfoRoleRule::ROLE_PLANNER, WfoRoleRule::RULE_TYPE_USER, 3);
        $this->actAs(5);
        $this->service->deleteRule($id);
        $this->assertEquals(0, $this->countRules(WfoRoleRule::ROLE_PLANNER));
    }

    public function testDeleteUnknownRule(): void
    {
        $this->actAs(5);
        $this->expectException(RecordNotFoundException::class);
        $this->service->deleteRule(99);
    }

    public function testHistoryRecorded(): void
    {
        $this->actAs(1);
        $rule = $this->service->addRule(WfoRoleRule::ROLE_HR, WfoRoleRule::RULE_TYPE_USER, 5);
        $id = $rule->getId();
        $this->service->deleteRule($id);

        /** @var WfoHistory[] $histories */
        $histories = $this->getEntityManager()->getRepository(WfoHistory::class)->findBy([], ['id' => 'ASC']);
        $this->assertCount(2, $histories);
        $snapshot = ['role' => 'HR', 'ruleType' => 'USER', 'refId' => 5];
        $this->assertEquals('role_rule', $histories[0]->getEntity());
        $this->assertEquals($id, $histories[0]->getEntityId());
        $this->assertEquals(WfoHistory::ACTION_CREATE, $histories[0]->getAction());
        $this->assertNull($histories[0]->getOldValue());
        $this->assertEquals($snapshot, $histories[0]->getNewValue());
        $this->assertEquals(1, $histories[0]->getUser()->getId());
        $this->assertEquals('role_rule', $histories[1]->getEntity());
        $this->assertEquals($id, $histories[1]->getEntityId());
        $this->assertEquals(WfoHistory::ACTION_DELETE, $histories[1]->getAction());
        $this->assertEquals($snapshot, $histories[1]->getOldValue());
        $this->assertNull($histories[1]->getNewValue());
    }

    public function testRoleChecksAfterChangeAreFresh(): void
    {
        $this->actAs(1);
        $this->getContainer()->register(Services::WFO_ROLE_RESOLVER, WfoRoleResolver::class);
        $resolver = $this->getContainer()->get(Services::WFO_ROLE_RESOLVER);
        $this->assertFalse($resolver->isHr(5));
        $this->service->addRule(WfoRoleRule::ROLE_HR, WfoRoleRule::RULE_TYPE_USER, 5);
        $this->assertTrue($resolver->isHr(5));
    }

    public function testLockReleasedAfterRefusal(): void
    {
        $this->actAs(1);
        try {
            $this->service->deleteRule(1);
        } catch (InvalidParamException $e) {
        }
        $other = DriverManager::getConnection($this->getEntityManager()->getConnection()->getParams());
        try {
            $this->assertEquals(
                1,
                (int)$other->fetchOne('SELECT GET_LOCK(?, 0)', [WfoRoleRuleDao::LOCK_NAME])
            );
            $other->fetchOne('SELECT RELEASE_LOCK(?)', [WfoRoleRuleDao::LOCK_NAME]);
        } finally {
            $other->close();
        }
    }

    public function testRefusedWhileAnotherRequestHoldsTheLock(): void
    {
        $other = DriverManager::getConnection($this->getEntityManager()->getConnection()->getParams());
        try {
            $other->fetchOne('SELECT GET_LOCK(?, 0)', [WfoRoleRuleDao::LOCK_NAME]);
            $dao = $this->getMockBuilder(WfoRoleRuleDao::class)
                ->onlyMethods(['getLockTimeout'])
                ->getMock();
            $dao->method('getLockTimeout')->willReturn(0);
            $service = $this->getMockBuilder(WfoRoleRuleService::class)
                ->onlyMethods(['getWfoRoleRuleDao'])
                ->getMock();
            $service->method('getWfoRoleRuleDao')->willReturn($dao);
            $this->actAs(5);
            try {
                $service->deleteRule(2);
                $this->fail('Expected lock failure');
            } catch (\RuntimeException $e) {
                $this->assertEquals(WfoRoleRuleService::LOCK_FAILED_MESSAGE, $e->getMessage());
            }
            $this->assertEquals(1, $this->countRules(WfoRoleRule::ROLE_VIEWER));
        } finally {
            $other->close();
        }
    }
}
