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
use OrangeHRM\Config\Config;
use OrangeHRM\Core\Api\V2\Exception\InvalidParamException;
use OrangeHRM\Core\Api\V2\Exception\RecordNotFoundException;
use OrangeHRM\Core\Service\DateTimeHelperService;
use OrangeHRM\Entity\Employee;
use OrangeHRM\Entity\EmployeeTerminationRecord;
use OrangeHRM\Entity\JobTitle;
use OrangeHRM\Entity\User;
use OrangeHRM\Entity\WfoAssignmentRule;
use OrangeHRM\Entity\WfoHistory;
use OrangeHRM\Entity\WfoPolicy;
use OrangeHRM\Entity\WfoPolicyVersion;
use OrangeHRM\Framework\Services;
use OrangeHRM\Tests\Util\KernelTestCase;
use OrangeHRM\Tests\Util\Mock\MockAuthUser;
use OrangeHRM\Tests\Util\TestDataService;
use OrangeHRM\Wfo\Service\AssignmentRuleService;

/**
 * Fork patch (WFO)
 * WfoAssignmentRules.yaml: current employees 1 (HR, no title), 2 (HR Operations, Delivery Manager),
 * 3 (Engineering, Engineer), 4 (Platform, Engineer, Intern), 5 (Platform, Delivery Manager); 6 is terminated.
 * Policies 1 Standard and 2 Managers are active, 3 Retired is not.
 *
 * @group Wfo
 * @group Service
 */
class AssignmentRuleServiceTest extends KernelTestCase
{
    private AssignmentRuleService $service;

    protected function setUp(): void
    {
        TestDataService::populate(
            Config::get(Config::PLUGINS_DIR) . '/orangehrmWfoPlugin/test/fixtures/WfoAssignmentRules.yaml'
        );
        TestDataService::truncateSpecificTables([WfoAssignmentRule::class, WfoHistory::class]);
        $authUser = $this->getMockBuilder(MockAuthUser::class)
            ->onlyMethods(['getUserId', 'getEmpNumber'])
            ->disableOriginalConstructor()
            ->getMock();
        $authUser->method('getUserId')->willReturn(1);
        $authUser->method('getEmpNumber')->willReturn(1);
        $helper = $this->getMockBuilder(DateTimeHelperService::class)
            ->onlyMethods(['getNow'])
            ->getMock();
        $helper->method('getNow')->willReturn(new DateTime('2026-12-12 10:00:00', new DateTimeZone('UTC')));
        $this->createKernelWithMockServices([
            Services::AUTH_USER => $authUser,
            Services::DATETIME_HELPER_SERVICE => $helper,
        ]);
        $this->service = new AssignmentRuleService();
    }

    protected function tearDown(): void
    {
        $this->setDefaultPolicyConfig('');
        TestDataService::truncateSpecificTables([
            WfoAssignmentRule::class,
            WfoHistory::class,
            WfoPolicyVersion::class,
            WfoPolicy::class,
            User::class,
            Employee::class,
            EmployeeTerminationRecord::class,
            JobTitle::class,
        ]);
    }

    private function setDefaultPolicyConfig(string $value): void
    {
        $this->getEntityManager()->getConnection()
            ->update('hs_hr_config', ['value' => $value], ['name' => 'wfo.default_policy']);
    }

    private function values(array $values = []): array
    {
        return array_merge([
            'policyId' => 1,
            'subunitIds' => [],
            'includeChildren' => true,
            'jobTitleMode' => WfoAssignmentRule::JOB_TITLES_ANY,
            'jobTitleIds' => [],
            'locationIds' => [],
            'empNumbers' => null,
        ], $values);
    }

    /**
     * Engineering and below -> Standard
     */
    private function engineeringRule(): WfoAssignmentRule
    {
        return $this->service->createRule($this->values(['policyId' => 1, 'subunitIds' => [3]]));
    }

    /**
     * Engineers -> Managers
     */
    private function engineerRule(): WfoAssignmentRule
    {
        return $this->service->createRule($this->values([
            'policyId' => 2,
            'jobTitleMode' => WfoAssignmentRule::JOB_TITLES_ONLY,
            'jobTitleIds' => [2],
        ]));
    }

    private function assertInvalid(string $key, callable $fn): void
    {
        try {
            $fn();
            $this->fail('InvalidParamException expected');
        } catch (InvalidParamException $e) {
            $this->assertEquals([$key], array_keys($e->getErrorBag()));
        }
    }

    /**
     * The employment-status column is kept for rollback only: rules no longer have the criterion
     */
    private function storedEmpStatusIds(int $ruleId): array
    {
        return json_decode((string)$this->getEntityManager()->getConnection()->fetchOne(
            'SELECT emp_status_ids FROM ohrm_wfo_assignment_rule WHERE id = ?',
            [$ruleId]
        ), true);
    }

    private function historyCount(string $action): int
    {
        return count($this->getEntityManager()->getRepository(WfoHistory::class)
            ->findBy(['entity' => 'assignment_rule', 'action' => $action]));
    }

    public function testCreateCastsIdsToIntAndAppends(): void
    {
        $first = $this->engineeringRule();
        $second = $this->service->createRule($this->values([
            'policyId' => null,
            'subunitIds' => ['2', 2],
            'includeChildren' => false,
            'jobTitleMode' => WfoAssignmentRule::JOB_TITLES_EXCEPT,
            'jobTitleIds' => ['1'],
            'locationIds' => ['2'],
        ]));

        $this->getEntityManager()->clear();
        $saved = $this->getEntityManager()->find(WfoAssignmentRule::class, $second->getId());
        $this->assertSame(1, $first->getSortOrder());
        $this->assertSame(2, $saved->getSortOrder());
        $this->assertNull($saved->getPolicy());
        $this->assertSame([2], $saved->getSubunitIds());
        $this->assertFalse($saved->isIncludeChildren());
        $this->assertSame(WfoAssignmentRule::JOB_TITLES_EXCEPT, $saved->getJobTitleMode());
        $this->assertSame([1], $saved->getJobTitleIds());
        $this->assertSame([2], $saved->getLocationIds());
        $this->assertSame([], $this->storedEmpStatusIds($saved->getId()));
        $this->assertEquals(1, $saved->getCreatedBy()->getId());
        $this->assertEquals(2, $this->historyCount(WfoHistory::ACTION_CREATE));
    }

    public function testAnyModeKeepsNoJobTitles(): void
    {
        $rule = $this->service->createRule($this->values(['jobTitleIds' => [1]]));
        $this->assertSame([], $rule->getJobTitleIds());
    }

    public function testValidation(): void
    {
        // the policy must be active
        $this->assertInvalid('policyId', fn () => $this->service->createRule($this->values(['policyId' => 3])));
        $this->assertInvalid('policyId', fn () => $this->service->createRule($this->values(['policyId' => 99])));
        // every id must exist
        $this->assertInvalid('subunitIds', fn () => $this->service->createRule($this->values(['subunitIds' => [99]])));
        $this->assertInvalid('locationIds', fn () => $this->service->createRule($this->values(['locationIds' => [9]])));
        $this->assertInvalid('jobTitleIds', fn () => $this->service->createRule($this->values([
            'jobTitleMode' => WfoAssignmentRule::JOB_TITLES_ONLY,
            'jobTitleIds' => [99],
        ])));
        // job titles are needed unless the mode is ANY
        $this->assertInvalid('jobTitleIds', fn () => $this->service->createRule($this->values([
            'jobTitleMode' => WfoAssignmentRule::JOB_TITLES_EXCEPT,
            'jobTitleIds' => [],
        ])));
        $this->assertInvalid(
            'jobTitleMode',
            fn () => $this->service->createRule($this->values(['jobTitleMode' => 'SOME']))
        );
        $this->assertCount(0, $this->service->getRules());

        // a soft-deleted job title is allowed: employees can still have it
        $rule = $this->service->createRule($this->values([
            'jobTitleMode' => WfoAssignmentRule::JOB_TITLES_ONLY,
            'jobTitleIds' => [3],
        ]));
        $this->assertSame([3], $rule->getJobTitleIds());
    }

    public function testUpdateKeepsAnUnchangedInactivePolicyButRefusesChangingToOne(): void
    {
        $rule = $this->engineeringRule();
        $this->getEntityManager()->getConnection()->update('ohrm_wfo_policy', ['is_active' => 0], ['id' => 1]);
        $this->getEntityManager()->clear();

        $updated = $this->service->updateRule($rule->getId(), $this->values(['policyId' => 1, 'subunitIds' => [4]]));
        $this->assertSame([4], $updated->getSubunitIds());
        $this->assertEquals(1, $this->historyCount(WfoHistory::ACTION_UPDATE));

        $this->assertInvalid(
            'policyId',
            fn () => $this->service->updateRule($rule->getId(), $this->values(['policyId' => 3]))
        );
        $updated = $this->service->updateRule($rule->getId(), $this->values(['policyId' => 2]));
        $this->assertEquals(2, $updated->getPolicy()->getId());
        $this->assertEquals(1, $updated->getSortOrder());

        $this->expectException(RecordNotFoundException::class);
        $this->service->updateRule(99, $this->values());
    }

    /**
     * Review Focus 2: employee 4 (Platform, Engineer) is matched by both rules; the order decides
     */
    public function testReorderChangesTheOutcome(): void
    {
        $engineering = $this->engineeringRule();
        $engineer = $this->engineerRule();

        $result = $this->service->getPolicyFor(4);
        $this->assertTrue($result['decided']);
        $this->assertEquals(1, $result['policy']->getId());
        $this->assertEquals($engineering->getId(), $result['rule']->getId());

        $this->service->reorder([$engineer->getId(), $engineering->getId()]);

        $this->getEntityManager()->clear();
        $result = $this->service->getPolicyFor(4);
        $this->assertEquals(2, $result['policy']->getId());
        $this->assertEquals($engineer->getId(), $result['rule']->getId());
        $this->assertSame(
            [$engineer->getId(), $engineering->getId()],
            array_map(fn (WfoAssignmentRule $rule) => $rule->getId(), $this->service->getRules())
        );
        $this->assertSame([1, 2], array_map(fn (WfoAssignmentRule $rule) => $rule->getSortOrder(), $this->service->getRules()));
        $this->assertEquals(2, $this->historyCount(WfoHistory::ACTION_UPDATE));
    }

    public function testReorderNeedsEveryRuleOnce(): void
    {
        $engineering = $this->engineeringRule();
        $engineer = $this->engineerRule();
        $this->assertInvalid('ids', fn () => $this->service->reorder([$engineer->getId()]));
        $this->assertInvalid('ids', fn () => $this->service->reorder([$engineer->getId(), $engineer->getId()]));
        $this->assertInvalid('ids', fn () => $this->service->reorder([$engineer->getId(), $engineering->getId(), 99]));
    }

    public function testPolicyForFallsBackToTheDefaultSetting(): void
    {
        $this->engineeringRule();

        // employee 1 (HR) matches no rule and no default is set
        $this->assertEquals(['decided' => false, 'policy' => null, 'rule' => null], $this->service->getPolicyFor(1));

        $this->service->getPolicyService()->setDefaultPolicy(null, true);
        $this->assertEquals(['decided' => true, 'policy' => null, 'rule' => null], $this->service->getPolicyFor(1));

        $this->service->getPolicyService()->setDefaultPolicy(2, false);
        $result = $this->service->getPolicyFor(1);
        $this->assertTrue($result['decided']);
        $this->assertEquals(2, $result['policy']->getId());
        $this->assertNull($result['rule']);
    }

    public function testExemptRuleDecides(): void
    {
        $this->service->getPolicyService()->setDefaultPolicy(2, false);
        $rule = $this->service->createRule($this->values(['policyId' => null, 'locationIds' => [2]]));
        $result = $this->service->getPolicyFor(5);
        $this->assertTrue($result['decided']);
        $this->assertNull($result['policy']);
        $this->assertEquals($rule->getId(), $result['rule']->getId());
    }

    /**
     * Ruling D: employee 5 works in Pune (1) and Mumbai (2); a rule for Mumbai, not the lowest id, matches
     */
    public function testRuleMatchesASecondLocation(): void
    {
        $this->getEntityManager()->getConnection()->insert('hs_hr_emp_locations', ['emp_number' => 5, 'location_id' => 1]);
        $rule = $this->service->createRule($this->values(['policyId' => 2, 'locationIds' => [2]]));
        $this->assertEquals($rule->getId(), $this->service->getPolicyFor(5)['rule']->getId());
        // employees 2 and 5 are in Mumbai
        $this->assertSame([$rule->getId() => 2], $this->service->getMatchCounts());
    }

    /**
     * Each current employee is counted once, for the first rule that matches; employee 6 is terminated
     */
    public function testMatchCounts(): void
    {
        $engineering = $this->engineeringRule();
        $engineer = $this->engineerRule();
        $noDeliveryManager = $this->service->createRule($this->values([
            'policyId' => null,
            'jobTitleMode' => WfoAssignmentRule::JOB_TITLES_EXCEPT,
            'jobTitleIds' => [1],
        ]));

        // 3, 4, 5 by Engineering; no engineer is left; 1 has no job title
        $this->assertSame(
            [$engineering->getId() => 3, $engineer->getId() => 0, $noDeliveryManager->getId() => 1],
            $this->service->getMatchCounts()
        );

        $this->service->reorder([$engineer->getId(), $engineering->getId(), $noDeliveryManager->getId()]);
        $this->getEntityManager()->clear();
        $this->assertSame(
            [$engineer->getId() => 2, $engineering->getId() => 1, $noDeliveryManager->getId() => 1],
            $this->service->getMatchCounts()
        );
    }

    private function lastHistoryNewValue(): array
    {
        $rows = $this->getEntityManager()->getRepository(WfoHistory::class)
            ->findBy(['entity' => 'assignment_rule'], ['id' => 'DESC'], 1);
        return $rows[0]->getNewValue();
    }

    public function testNamedRuleCreated(): void
    {
        $rule = $this->service->createRule($this->values(['policyId' => 2, 'empNumbers' => [3, '4', 3]]));
        $this->assertSame([3, 4], $rule->getEmpNumbers());
        $this->assertTrue($rule->isNamed());
        $this->assertTrue($rule->isIncludeChildren());
        $this->assertSame([3, 4], $this->lastHistoryNewValue()['empNumbers']);

        $organisation = $this->engineeringRule();
        $this->assertNull($organisation->getEmpNumbers());
        $this->assertNull($this->lastHistoryNewValue()['empNumbers']);
    }

    public function testNamedRuleValidation(): void
    {
        $this->assertInvalid('empNumbers', fn () => $this->service->createRule($this->values(['empNumbers' => []])));
        $this->assertInvalid('subunitIds', fn () => $this->service->createRule($this->values([
            'empNumbers' => [3],
            'subunitIds' => [3],
        ])));
        $this->assertInvalid('locationIds', fn () => $this->service->createRule($this->values([
            'empNumbers' => [3],
            'locationIds' => [1],
        ])));
        $this->assertInvalid('jobTitleMode', fn () => $this->service->createRule($this->values([
            'empNumbers' => [3],
            'jobTitleMode' => WfoAssignmentRule::JOB_TITLES_ONLY,
            'jobTitleIds' => [2],
        ])));
        // unknown, terminated (new to the rule) and the caller's own number
        $this->assertInvalid('empNumbers', fn () => $this->service->createRule($this->values(['empNumbers' => [3, 99]])));
        $this->assertInvalid('empNumbers', fn () => $this->service->createRule($this->values(['empNumbers' => [6]])));
        $this->assertInvalid('empNumbers', fn () => $this->service->createRule($this->values(['empNumbers' => [1, 3]])));
        $this->assertInvalid('empNumbers', fn () => $this->service->createRule($this->values([
            'empNumbers' => range(1, 501),
        ])));
        $this->assertCount(0, $this->service->getRules());
    }

    /**
     * Review Focus 1: an employee terminated after being named stays on the rule when it is saved unchanged,
     * and no longer matches
     */
    public function testTerminatedEmployeeAlreadyListedMayStay(): void
    {
        $rule = $this->service->createRule($this->values(['policyId' => 2, 'empNumbers' => [3, 5]]));
        $this->getEntityManager()->getConnection()->update('hs_hr_employee', ['termination_id' => 1], ['emp_number' => 5]);
        $this->getEntityManager()->clear();

        $updated = $this->service->updateRule($rule->getId(), $this->values(['policyId' => 1, 'empNumbers' => [3, 5]]));
        $this->assertSame([3, 5], $updated->getEmpNumbers());
        $this->assertSame([$rule->getId() => 1], $this->service->getMatchCounts());
    }

    /**
     * Review Focus 2: switching kinds clears the other kind's criteria
     */
    public function testNamedRuleSwitchesBackToOrganisation(): void
    {
        $rule = $this->engineeringRule();
        $named = $this->service->updateRule($rule->getId(), $this->values(['empNumbers' => [4]]));
        $this->assertSame([], $named->getSubunitIds());
        $this->assertSame([4], $named->getEmpNumbers());

        $back = $this->service->updateRule($rule->getId(), $this->values(['subunitIds' => [2]]));
        $this->assertNull($back->getEmpNumbers());
        $this->assertSame([2], $back->getSubunitIds());
    }

    /**
     * Review Focus 4: a named rule above an organisation rule decides for its people only
     */
    public function testPolicyForNamedEmployee(): void
    {
        $named = $this->service->createRule($this->values(['policyId' => 2, 'empNumbers' => [4]]));
        $engineering = $this->engineeringRule();
        $this->assertEquals($named->getId(), $this->service->getPolicyFor(4)['rule']->getId());
        $this->assertEquals(2, $this->service->getPolicyFor(4)['policy']->getId());
        $this->assertEquals($engineering->getId(), $this->service->getPolicyFor(3)['rule']->getId());
        $this->assertSame([$named->getId() => 1, $engineering->getId() => 2], $this->service->getMatchCounts());
    }

    public function testEmployeeSummaries(): void
    {
        $this->assertSame(
            [
                3 => ['name' => 'Eng Lead', 'isPastEmployee' => false],
                6 => ['name' => 'Gone Away', 'isPastEmployee' => true],
            ],
            $this->service->getEmployeeSummaries([6, 3, 99])
        );
        $this->assertSame([], $this->service->getEmployeeSummaries([]));
    }

    /**
     * Everyone else: the current employees no rule matches, while a default is set
     */
    public function testDefaultMatchCount(): void
    {
        $this->engineeringRule();
        $this->assertNull($this->service->getDefaultMatchCount());
        $this->service->getPolicyService()->setDefaultPolicy(null, true);
        // 3, 4, 5 are in Engineering; 1 and 2 are left; 6 is terminated
        $this->assertSame(2, $this->service->getDefaultMatchCount());
    }

    public function testDeleteAllOrNone(): void
    {
        $engineering = $this->engineeringRule();
        $engineer = $this->engineerRule();

        try {
            $this->service->deleteRules([$engineering->getId(), 99]);
            $this->fail('RecordNotFoundException expected');
        } catch (RecordNotFoundException $e) {
            $this->assertCount(2, $this->service->getRules());
        }

        $this->service->deleteRules([$engineering->getId(), $engineer->getId()]);
        $this->getEntityManager()->clear();
        $this->assertCount(0, $this->service->getRules());
        $this->assertEquals(2, $this->historyCount(WfoHistory::ACTION_DELETE));
    }
}
