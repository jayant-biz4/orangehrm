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
use OrangeHRM\Entity\WfoAssignment;
use OrangeHRM\Entity\WfoAssignmentRule;
use OrangeHRM\Entity\WfoBulkAssignment;
use OrangeHRM\Entity\WfoHistory;
use OrangeHRM\Framework\Services;
use OrangeHRM\Tests\Util\TestDataService;
use OrangeHRM\Wfo\Service\AssignmentRuleService;
use OrangeHRM\Wfo\Service\AssignmentService;
use OrangeHRM\Wfo\Service\EvaluationService;

/**
 * Fork patch (WFO)
 * WfoEmployeeSetup.yaml, as WfoHr user 1 (employee 1). Current employees and their assignments:
 * 1 Hema Ops (HR, Standard), 2 Ravi Rao (HR Operations, Monthly flex), 3 New Joiner (Engineering, none),
 * 4 Dev Manager (Engineering, Delivery Manager, Managers), 5 Ada Admin (Engineering, none),
 * 7 Plain Engineer (Platform, Engineer, Standard).
 * Rule 1: Delivery Managers -> Managers; rule 2: Engineering and below -> Standard. 2026-12-21 is a Monday.
 *
 * @group Wfo
 * @group Service
 */
class AssignmentRuleServiceApplyTest extends AbstractWfoEmployeeSetupTestCase
{
    private WfoAssignmentRule $engineeringRule;

    protected function setUp(): void
    {
        parent::setUp();
        TestDataService::truncateSpecificTables([WfoAssignmentRule::class]);
        $this->setDefault('');
        $values = [
            'subunitIds' => [],
            'includeChildren' => true,
            'jobTitleMode' => WfoAssignmentRule::JOB_TITLES_ANY,
            'jobTitleIds' => [],
            'locationIds' => [],
        ];
        $service = new AssignmentRuleService();
        $service->createRule(array_merge($values, [
            'policyId' => 2,
            'jobTitleMode' => WfoAssignmentRule::JOB_TITLES_ONLY,
            'jobTitleIds' => [1],
        ]));
        $this->engineeringRule = $service->createRule(array_merge($values, ['policyId' => 1, 'subunitIds' => [3]]));
    }

    protected function tearDown(): void
    {
        $this->setDefault('');
        TestDataService::truncateSpecificTables([WfoAssignmentRule::class]);
        parent::tearDown();
    }

    private function setDefault(string $value): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            "REPLACE INTO hs_hr_config (name, value) VALUES ('wfo.default_policy', :value)",
            ['value' => $value]
        );
        $this->getEntityManager()->clear();
    }

    private function row(
        int $empNumber,
        string $employeeId,
        string $name,
        ?array $current,
        array $new,
        ?array $rule,
        string $effectiveFrom = '2026-12-21'
    ): array {
        return [
            'empNumber' => $empNumber,
            'employeeId' => $employeeId,
            'name' => $name,
            'subunit' => $empNumber === 2 ? 'HR Operations' : 'Engineering',
            'jobTitle' => null,
            'currentPolicy' => $current,
            'newPolicy' => $new,
            'rule' => $rule,
            'effectiveFrom' => $effectiveFrom,
            'replaces' => [],
        ];
    }

    public function testPreviewListsOnlyTheEmployeesWhoWouldChange(): void
    {
        $preview = (new AssignmentRuleService())->preview(new DateTime('2026-12-21'));

        // 1 and 2: no rule matches and no default is set; 4 and 7 already have the policy their rule gives
        $engineering = ['id' => $this->engineeringRule->getId(), 'sortOrder' => 2];
        $standard = ['id' => 1, 'name' => 'Standard'];
        $this->assertEquals([
            $this->row(5, 'E005', 'Ada Admin', null, $standard, $engineering),
            $this->row(3, 'E003', 'New Joiner', null, $standard, $engineering),
        ], $preview['employees']);
        $this->assertEquals(['total' => 6, 'changing' => 2, 'unchanged' => 4, 'skipped' => 0], $preview['counts']);
        $this->assertEquals([], $preview['skipped']);

        // Unchanged rows have the employee shape; newPolicy is null where the rules decide nothing
        $this->assertEquals([7, 4, 1, 2], array_column($preview['unchanged'], 'empNumber'));
        $this->assertEquals(
            [null, null],
            array_map(fn (array $row) => $row['newPolicy'], array_slice($preview['unchanged'], 2, 2))
        );
        $this->assertEquals(array_keys($preview['employees'][0]), array_keys($preview['unchanged'][0]));
        $this->assertNotNull($preview['unchanged'][0]['rule']);
        $this->assertEquals($preview['unchanged'][0]['currentPolicy'], $preview['unchanged'][0]['newPolicy']);
    }

    public function testPreviewUsesANamedRuleAboveTheOthers(): void
    {
        $service = new AssignmentRuleService();
        $named = $service->createRule([
            'policyId' => 2,
            'subunitIds' => [],
            'includeChildren' => true,
            'jobTitleMode' => WfoAssignmentRule::JOB_TITLES_ANY,
            'jobTitleIds' => [],
            'locationIds' => [],
            'empNumbers' => [3],
        ]);
        $service->reorder(array_merge(
            [$named->getId()],
            array_values(array_filter(
                array_map(fn (WfoAssignmentRule $rule) => $rule->getId(), $service->getRules()),
                fn (int $id) => $id !== $named->getId()
            ))
        ));
        $this->getEntityManager()->clear();

        $preview = (new AssignmentRuleService())->preview(new DateTime('2026-12-21'));
        $byEmp = array_column($preview['employees'], null, 'empNumber');
        $this->assertEquals(['id' => 2, 'name' => 'Managers'], $byEmp[3]['newPolicy']);
        $this->assertEquals(['id' => $named->getId(), 'sortOrder' => 1], $byEmp[3]['rule']);
        $this->assertEquals(['id' => 1, 'name' => 'Standard'], $byEmp[5]['newPolicy']);
    }

    /**
     * A date before the policy's first version: each employee starts when the policy does, not skipped
     */
    private function givePolicyFiveToEngineering(): void
    {
        $connection = $this->getEntityManager()->getConnection();
        $connection->insert('ohrm_wfo_policy', ['id' => 5, 'name' => 'Later', 'is_active' => 1, 'created_at' => '2026-12-01 00:00:00']);
        $connection->insert('ohrm_wfo_policy_version', [
            'policy_id' => 5,
            'effective_from' => '2027-01-04',
            'period' => 'W',
            'schedule_type' => 'FIXED',
            'required_days' => 2,
            'created_at' => '2026-12-01 00:00:00',
        ]);
        $service = new AssignmentRuleService();
        $service->updateRule($this->engineeringRule->getId(), [
            'policyId' => 5,
            'subunitIds' => [3],
            'includeChildren' => true,
            'jobTitleMode' => WfoAssignmentRule::JOB_TITLES_ANY,
            'jobTitleIds' => [],
            'locationIds' => [],
        ]);
        $this->getEntityManager()->clear();
    }

    public function testStartMovesToThePolicysFirstVersion(): void
    {
        $this->givePolicyFiveToEngineering();

        // 2027-01-01 is a Friday before the policy exists
        $preview = (new AssignmentRuleService())->preview(new DateTime('2027-01-01'));
        $this->assertEquals([], $preview['skipped']);
        // 7 is on Standard in Engineering: moves to Later too, from its start
        $this->assertEquals([5, 7, 3], array_column($preview['employees'], 'empNumber'));
        $this->assertEquals(
            ['2027-01-04', '2027-01-04', '2027-01-04'],
            array_column($preview['employees'], 'effectiveFrom')
        );
        $this->assertEquals(['id' => 1, 'name' => 'Standard'], $preview['employees'][1]['currentPolicy']);

        $result = (new AssignmentRuleService())->apply(new DateTime('2027-01-01'));
        $this->assertEquals([], $result['skipped']);
        $this->assertEquals(
            ['2027-01-04', '2027-01-04', '2027-01-04'],
            array_map(fn (WfoAssignment $a) => $a->getEffectiveFrom()->format('Y-m-d'), $result['assigned'])
        );
    }

    /**
     * Review: a later start never overwrites what is planned after the chosen date. Employee 5 planned onto
     * Managers from the policy's start, employee 3 from a date in between: both skipped. Planned onto the very
     * policy the rules give, from its start: unchanged.
     */
    public function testShiftedStartKeepsPlannedAssignments(): void
    {
        $this->givePolicyFiveToEngineering();
        $connection = $this->getEntityManager()->getConnection();
        $connection->insert('ohrm_wfo_assignment', ['emp_number' => 5, 'policy_id' => 2, 'effective_from' => '2027-01-04', 'created_at' => '2026-12-01 00:00:00']);
        $connection->insert('ohrm_wfo_assignment', ['emp_number' => 3, 'policy_id' => 2, 'effective_from' => '2027-01-02', 'created_at' => '2026-12-01 00:00:00']);
        $this->getEntityManager()->clear();

        $preview = (new AssignmentRuleService())->preview(new DateTime('2027-01-01'));
        // 7 has nothing planned: changes
        $this->assertEquals([7], array_column($preview['employees'], 'empNumber'));
        $this->assertEquals([5, 3], array_column($preview['skipped'], 'empNumber'));
        $this->assertEquals(
            [sprintf(AssignmentRuleService::LATER_ASSIGNMENT_MESSAGE, '2027-01-04'), sprintf(AssignmentRuleService::LATER_ASSIGNMENT_MESSAGE, '2027-01-02')],
            array_column($preview['skipped'], 'reason')
        );

        $connection->update('ohrm_wfo_assignment', ['policy_id' => 5], ['emp_number' => 5, 'effective_from' => '2027-01-04']);
        $this->getEntityManager()->clear();
        $preview = (new AssignmentRuleService())->preview(new DateTime('2027-01-01'));
        $unchanged = array_column($preview['unchanged'], null, 'empNumber');
        $this->assertArrayHasKey(5, $unchanged);
        // "Now" is the chosen date: no policy yet
        $this->assertNull($unchanged[5]['currentPolicy']);
        $this->assertEquals([3], array_column($preview['skipped'], 'empNumber'));
    }

    public function testPreviewUsesTheDefaultAndSkipsTheOwnRecord(): void
    {
        $this->setDefault('2');
        $preview = (new AssignmentRuleService())->preview(new DateTime('2026-12-21'));

        $this->assertEquals([5, 3, 2], array_column($preview['employees'], 'empNumber'));
        $this->assertEquals(
            $this->row(2, 'E002', 'Ravi Rao', ['id' => 4, 'name' => 'Monthly flex'], ['id' => 2, 'name' => 'Managers'], null),
            $preview['employees'][2]
        );
        $this->assertEquals(
            [['empNumber' => 1, 'name' => 'Hema Ops', 'reason' => AssignmentService::SELF_CHANGE_MESSAGE]],
            $preview['skipped']
        );
        $this->assertEquals(['total' => 6, 'changing' => 3, 'unchanged' => 2, 'skipped' => 1], $preview['counts']);
    }

    public function testPreviewShowsExemptAsAPolicyWithoutId(): void
    {
        $this->setDefault('exempt');
        // 2027-02-01 starts a week and a month: Ravi may leave Monthly flex for Exempt
        $preview = (new AssignmentRuleService())->preview(new DateTime('2027-02-01'));
        $this->assertEquals([5, 3, 2], array_column($preview['employees'], 'empNumber'));
        $this->assertEquals(['id' => null, 'name' => null], $preview['employees'][2]['newPolicy']);
    }

    /**
     * Exempt must not split the period of the policy it replaces (M-1)
     */
    public function testExemptThatSplitsAPeriodIsSkipped(): void
    {
        $this->setDefault('exempt');
        $preview = (new AssignmentRuleService())->preview(new DateTime('2026-12-21'));
        $this->assertEquals([5, 3], array_column($preview['employees'], 'empNumber'));
        $this->assertEquals([
            ['empNumber' => 1, 'name' => 'Hema Ops', 'reason' => AssignmentService::SELF_CHANGE_MESSAGE],
            ['empNumber' => 2, 'name' => 'Ravi Rao', 'reason' => AssignmentService::EXEMPT_SPLIT_MESSAGE],
        ], $preview['skipped']);
        $this->assertEquals(['total' => 6, 'changing' => 2, 'unchanged' => 2, 'skipped' => 2], $preview['counts']);
    }

    public function testApplyAssignsInOneRunAndEvaluatesOnce(): void
    {
        $this->setDefault('2');
        $recorder = new class () extends EvaluationService {
            public array $calls = [];

            public function evaluate(array $empNumbers): int
            {
                sort($empNumbers);
                $this->calls[] = [$empNumbers, $this->getEntityManager()->getConnection()->isTransactionActive()];
                return count($empNumbers);
            }
        };
        $this->getContainer()->set(Services::WFO_EVALUATION_SERVICE, $recorder);

        $result = (new AssignmentRuleService())->apply(new DateTime('2026-12-21'));

        $assigned = array_map(fn (WfoAssignment $a) => $a->getEmployee()->getEmpNumber(), $result['assigned']);
        sort($assigned);
        $this->assertEquals([2, 3, 5], $assigned);
        $this->assertEquals(
            [['empNumber' => 1, 'name' => 'Hema Ops', 'reason' => AssignmentService::SELF_CHANGE_MESSAGE]],
            $result['skipped']
        );
        $this->assertSame([[[2, 3, 5], false]], $recorder->calls);

        $runId = $result['bulkAssignment']->getId();
        $this->getEntityManager()->clear();
        $run = $this->getEntityManager()->find(WfoBulkAssignment::class, $runId);
        $this->assertEquals(['assignmentRules' => true], $run->getFilters());
        $this->assertEquals('2026-12-21', $run->getEffectiveFrom()->format('Y-m-d'));
        $this->assertEquals(3, $run->getAssignedCount());
        $this->assertEquals(1, $run->getSkippedCount());
        $this->assertEquals([1], array_map(fn ($skip) => $skip->getEmployee()->getEmpNumber(), $run->getSkips()->toArray()));

        $history = [];
        foreach ($this->getEntityManager()->getRepository(WfoHistory::class)->findBy(['bulkAssignmentId' => $runId]) as $entry) {
            $history[$entry->getEmployee()->getEmpNumber()] = $entry->getNewValue();
        }
        ksort($history);
        $this->assertEquals([
            2 => ['policyId' => 2, 'effectiveFrom' => '2026-12-21', 'source' => AssignmentService::SOURCE_DEFAULT],
            3 => [
                'policyId' => 1,
                'effectiveFrom' => '2026-12-21',
                'source' => AssignmentService::SOURCE_RULE,
                'ruleId' => $this->engineeringRule->getId(),
            ],
            5 => [
                'policyId' => 1,
                'effectiveFrom' => '2026-12-21',
                'source' => AssignmentService::SOURCE_RULE,
                'ruleId' => $this->engineeringRule->getId(),
            ],
        ], $history);

        // Applying again changes nobody
        $this->assertEquals(0, (new AssignmentRuleService())->preview(new DateTime('2026-12-21'))['counts']['changing']);
    }

    /**
     * An assignment with a history entry whose source is given (rule, default) or none (set by hand)
     */
    private function addAssignment(int $empNumber, int $policyId, string $date, ?string $source): int
    {
        $connection = $this->getEntityManager()->getConnection();
        $connection->insert('ohrm_wfo_assignment', [
            'emp_number' => $empNumber,
            'policy_id' => $policyId,
            'effective_from' => $date,
            'created_at' => '2026-12-01 00:00:00',
        ]);
        $id = (int)$connection->lastInsertId();
        $new = ['policyId' => $policyId, 'effectiveFrom' => $date] + ($source === null ? [] : ['source' => $source]);
        $connection->insert('ohrm_wfo_history', [
            'entity' => 'assignment',
            'entity_id' => $id,
            'emp_number' => $empNumber,
            'action' => 'CREATE',
            'new_value' => json_encode($new),
            'created_at' => '2026-12-01 00:00:00',
        ]);
        return $id;
    }

    private function assignmentsOf(int $empNumber): array
    {
        $this->getEntityManager()->clear();
        return array_map(
            fn (WfoAssignment $a) => $a->getEffectiveFrom()->format('Y-m-d') . ' ' . $a->getPolicy()->getId(),
            $this->getEntityManager()->getRepository(WfoAssignment::class)->findBy(['employee' => $empNumber], ['effectiveFrom' => 'ASC'])
        );
    }

    /**
     * A later assignment the rules made is replaced: deleted (audited in the run), then the new one is made
     */
    public function testLaterAssignmentMadeByTheRulesIsReplaced(): void
    {
        $this->addAssignment(3, 2, '2027-01-04', 'rule');
        $preview = (new AssignmentRuleService())->preview(new DateTime('2026-12-21'));
        $byEmp = array_column($preview['employees'], null, 'empNumber');
        $this->assertArrayHasKey(3, $byEmp);
        $this->assertEquals([['date' => '2027-01-04', 'policy' => ['id' => 2, 'name' => 'Managers']]], $byEmp[3]['replaces']);
        $this->assertEquals([], $preview['skipped']);

        $result = (new AssignmentRuleService())->apply(new DateTime('2026-12-21'));
        $this->assertEquals([], $result['skipped']);
        $this->assertEquals(['2026-12-21 1'], $this->assignmentsOf(3));
        $deleted = $this->getEntityManager()->getRepository(WfoHistory::class)
            ->findBy(['entity' => 'assignment', 'action' => WfoHistory::ACTION_DELETE]);
        $this->assertCount(1, $deleted);
        $this->assertEquals($result['bulkAssignment']->getId(), $deleted[0]->getBulkAssignmentId());
    }

    public function testLaterAssignmentByTheDefaultIsReplacedButOneSetByHandIsNot(): void
    {
        $this->addAssignment(3, 2, '2027-01-04', 'default');
        $this->addAssignment(5, 2, '2027-01-04', null);
        $preview = (new AssignmentRuleService())->preview(new DateTime('2026-12-21'));
        $this->assertEquals([3], array_column($preview['employees'], 'empNumber'));
        $this->assertEquals([5], array_column($preview['skipped'], 'empNumber'));
    }

    /**
     * Review Focus 4: a hand-set plan after a rule-made one protects both
     */
    public function testHandSetPlanAfterARuleMadeOneProtectsBoth(): void
    {
        $this->addAssignment(3, 2, '2027-01-04', 'rule');
        $this->addAssignment(3, 4, '2027-02-01', null);
        $preview = (new AssignmentRuleService())->preview(new DateTime('2026-12-21'));
        $this->assertEquals([3], array_column($preview['skipped'], 'empNumber'));
        (new AssignmentRuleService())->apply(new DateTime('2026-12-21'));
        $this->assertEquals(['2027-01-04 2', '2027-02-01 4'], $this->assignmentsOf(3));
    }

    /**
     * Already on the rules' policy, but the rules had planned another one later: that one is removed only
     */
    public function testRuleMadeLaterChangeIsRemovedWhenTheCurrentPolicyIsRight(): void
    {
        // 7 is on Standard (1) and in Engineering, which gives Standard
        $this->addAssignment(7, 2, '2027-01-04', 'rule');
        $preview = (new AssignmentRuleService())->preview(new DateTime('2026-12-21'));
        $byEmp = array_column($preview['employees'], null, 'empNumber');
        $this->assertArrayHasKey(7, $byEmp);
        $this->assertEquals(['id' => 1, 'name' => 'Standard'], $byEmp[7]['currentPolicy']);
        $this->assertCount(1, $byEmp[7]['replaces']);

        (new AssignmentRuleService())->apply(new DateTime('2026-12-21'));
        $this->assertEquals(['2026-12-07 1'], $this->assignmentsOf(7));
    }

    /**
     * Review: a removal is not an assignment: the run lists and counts only what it assigned
     */
    public function testRunHistoryAndCountLeaveRemovalsOut(): void
    {
        $this->addAssignment(3, 2, '2027-01-04', 'rule');
        $this->addAssignment(7, 2, '2027-01-04', 'rule');
        $result = (new AssignmentRuleService())->apply(new DateTime('2026-12-21'));
        // 3 and 5 assigned; 7 only had its later rule-made assignment removed
        $this->assertEqualsCanonicalizing(
            [3, 5],
            array_map(fn (WfoAssignment $a) => $a->getEmployee()->getEmpNumber(), $result['assigned'])
        );
        $this->assertEquals(2, $result['bulkAssignment']->getAssignedCount());
        $history = (new \OrangeHRM\Wfo\Dao\WfoBulkAssignmentDao())->getHistoryOfRun($result['bulkAssignment']->getId());
        $this->assertEqualsCanonicalizing(
            [3, 5],
            array_map(fn (WfoHistory $h) => $h->getEmployee()->getEmpNumber(), $history)
        );
    }

    /**
     * Review: a later assignment edited by hand after the preview is not deleted: the employee is skipped
     */
    public function testHandEditAfterThePreviewIsNotDeleted(): void
    {
        $id = $this->addAssignment(3, 2, '2027-01-04', 'rule');
        $choices = [3 => [
            'policyId' => 1,
            'ruleId' => $this->engineeringRule->getId(),
            'effectiveFrom' => new DateTime('2026-12-21'),
            'replaceIds' => [$id],
            'assign' => true,
        ]];
        // Edited by hand between the preview and the run
        $this->getEntityManager()->getConnection()->insert('ohrm_wfo_history', [
            'entity' => 'assignment',
            'entity_id' => $id,
            'emp_number' => 3,
            'action' => 'UPDATE',
            'new_value' => json_encode(['policyId' => 4, 'effectiveFrom' => '2027-01-04']),
            'created_at' => '2026-12-02 00:00:00',
        ]);
        $result = (new AssignmentService())->assignByRules($choices, new DateTime('2026-12-21'), []);
        $this->assertEquals([3], array_column($result['skipped'], 'empNumber'));
        $this->assertEquals(['2027-01-04 2'], $this->assignmentsOf(3));
    }

    /**
     * Review Focus 5: the start moves to the policy's first version; a rule-made assignment on it is replaced
     */
    public function testShiftedStartReplacesARuleMadeAssignmentOnIt(): void
    {
        $this->givePolicyFiveToEngineering();
        $this->addAssignment(3, 2, '2027-01-04', 'rule');
        $preview = (new AssignmentRuleService())->preview(new DateTime('2027-01-01'));
        $byEmp = array_column($preview['employees'], null, 'empNumber');
        $this->assertEquals('2027-01-04', $byEmp[3]['effectiveFrom']);
        $this->assertCount(1, $byEmp[3]['replaces']);
        (new AssignmentRuleService())->apply(new DateTime('2027-01-01'));
        $this->assertEquals(['2027-01-04 5'], $this->assignmentsOf(3));
    }

    /**
     * Review: a future joiner whose automatic policy is already the rules' is left alone
     */
    public function testFutureJoinerOnTheRulesPolicyIsUnchanged(): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            "UPDATE hs_hr_employee SET joined_date = '2027-01-11' WHERE emp_number = 3"
        );
        $this->addAssignment(3, 1, '2027-01-11', 'rule');
        $preview = (new AssignmentRuleService())->preview(new DateTime('2026-12-21'));
        $this->assertContains(3, array_column($preview['unchanged'], 'empNumber'));
        $this->assertNotContains(3, array_column($preview['employees'], 'empNumber'));
    }

    /**
     * Review Focus 3: an assignment dated after effectiveFrom set by hand is not overwritten
     */
    public function testAnEmployeeWithALaterAssignmentIsSkipped(): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            "INSERT INTO ohrm_wfo_assignment (emp_number, policy_id, effective_from, created_at)
             VALUES (3, 2, '2027-01-04', '2026-12-01 00:00:00')"
        );
        $reason = [
            'empNumber' => 3,
            'name' => 'New Joiner',
            'reason' => sprintf(AssignmentRuleService::LATER_ASSIGNMENT_MESSAGE, '2027-01-04'),
        ];

        $preview = (new AssignmentRuleService())->preview(new DateTime('2026-12-21'));
        $this->assertEquals([5], array_column($preview['employees'], 'empNumber'));
        $this->assertEquals([$reason], $preview['skipped']);
        $this->assertEquals(['total' => 6, 'changing' => 1, 'unchanged' => 4, 'skipped' => 1], $preview['counts']);

        $result = (new AssignmentRuleService())->apply(new DateTime('2026-12-21'));
        $this->assertEquals([$reason], $result['skipped']);
        $this->getEntityManager()->clear();
        $dates = array_map(
            fn (WfoAssignment $a) => $a->getEffectiveFrom()->format('Y-m-d') . ' ' . $a->getPolicy()->getId(),
            $this->getEntityManager()->getRepository(WfoAssignment::class)->findBy(['employee' => 3])
        );
        $this->assertEquals(['2027-01-04 2'], $dates);
    }

    /**
     * I-1: each employee's date is checked by the rules of a single assignment. Engineers get Monthly flex, so on
     * a Monday that isn't the 1st Plain Engineer (who has a policy) is skipped, while the weekly ones are assigned.
     */
    public function testWeeklyAndMonthlyPoliciesAreCheckedPerEmployee(): void
    {
        $service = new AssignmentRuleService();
        $engineers = $service->createRule([
            'policyId' => 4,
            'subunitIds' => [],
            'includeChildren' => true,
            'jobTitleMode' => WfoAssignmentRule::JOB_TITLES_ONLY,
            'jobTitleIds' => [2],
            'locationIds' => [],
        ]);
        $ids = array_map(fn (WfoAssignmentRule $rule) => $rule->getId(), $service->getRules());
        $service->reorder(array_merge([$engineers->getId()], array_diff($ids, [$engineers->getId()])));
        $skipped = [['empNumber' => 7, 'name' => 'Plain Engineer', 'reason' => AssignmentService::PERIOD_START_MESSAGE]];

        $preview = (new AssignmentRuleService())->preview(new DateTime('2026-12-21'));
        $this->assertEquals([5, 3], array_column($preview['employees'], 'empNumber'));
        $this->assertEquals($skipped, $preview['skipped']);

        $result = (new AssignmentRuleService())->apply(new DateTime('2026-12-21'));
        $assigned = array_map(fn (WfoAssignment $a) => $a->getEmployee()->getEmpNumber(), $result['assigned']);
        sort($assigned);
        $this->assertEquals([3, 5], $assigned);
        $this->assertEquals($skipped, $result['skipped']);
    }

    /**
     * Not a period start: employees with a policy are skipped; a first assignment may start on the go-live date
     */
    public function testEffectiveFromThatIsNotAPeriodStart(): void
    {
        // a Tuesday: neither first-timer joined on it
        $preview = (new AssignmentRuleService())->preview(new DateTime('2026-12-15'));
        $this->assertEquals([], $preview['employees']);
        $this->assertEquals(
            [AssignmentService::PERIOD_START_MESSAGE, AssignmentService::PERIOD_START_MESSAGE],
            array_column($preview['skipped'], 'reason')
        );
        $this->assertEquals([5, 3], array_column($preview['skipped'], 'empNumber'));

        // the go-live date, a Wednesday
        $preview = (new AssignmentRuleService())->preview(new DateTime('2026-12-16'));
        $this->assertEquals([5, 3], array_column($preview['employees'], 'empNumber'));
        $result = (new AssignmentRuleService())->apply(new DateTime('2026-12-16'));
        $this->assertCount(2, $result['assigned']);
        $this->assertEquals([], $result['skipped']);
    }
}
