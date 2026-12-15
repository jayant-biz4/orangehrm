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
use OrangeHRM\Core\Api\V2\Exception\InvalidParamException;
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
            'empStatusIds' => [],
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

    private function row(int $empNumber, string $employeeId, string $name, ?array $current, array $new, ?array $rule): array
    {
        return [
            'empNumber' => $empNumber,
            'employeeId' => $employeeId,
            'name' => $name,
            'subunit' => $empNumber === 2 ? 'HR Operations' : 'Engineering',
            'jobTitle' => null,
            'currentPolicy' => $current,
            'newPolicy' => $new,
            'rule' => $rule,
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
        $preview = (new AssignmentRuleService())->preview(new DateTime('2026-12-21'));
        $this->assertEquals(['id' => null, 'name' => null], $preview['employees'][2]['newPolicy']);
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
     * Review Focus 3: an assignment dated after effectiveFrom is not overwritten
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

    public function testEffectiveFromMustStartAPeriodOfThePoliciesGiven(): void
    {
        // a Tuesday; Standard is weekly
        foreach (['preview', 'apply'] as $operation) {
            try {
                (new AssignmentRuleService())->$operation(new DateTime('2026-12-15'));
                $this->fail('InvalidParamException expected');
            } catch (InvalidParamException $e) {
                $this->assertEquals(['effectiveFrom'], array_keys($e->getErrorBag()));
            }
        }
        $this->assertEquals([], $this->getEntityManager()->getRepository(WfoBulkAssignment::class)->findAll());
    }
}
