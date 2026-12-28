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

use Doctrine\ORM\Events;
use OrangeHRM\Entity\Employee;
use OrangeHRM\Entity\WfoAssignment;
use OrangeHRM\Entity\WfoAssignmentRule;
use OrangeHRM\Entity\WfoHistory;
use OrangeHRM\Framework\Services;
use OrangeHRM\Pim\Service\EmployeeService;
use OrangeHRM\Tests\Util\TestDataService;
use OrangeHRM\Wfo\Service\AssignmentRuleService;
use OrangeHRM\Wfo\Service\AssignmentService;
use OrangeHRM\Wfo\Service\WfoNewEmployees;
use OrangeHRM\Wfo\Subscriber\WfoNewEmployeeSubscriber;

/**
 * Employees 3 (joined 2026-12-09) and 5 (no joined date) have no assignment; go-live is 2026-12-16
 *
 * @group Wfo
 * @group Service
 */
class NewEmployeeAssignmentTest extends AbstractWfoEmployeeSetupTestCase
{
    private ?WfoNewEmployeeSubscriber $subscriber = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setModuleEnabled(true);
        $this->setDefault('');
    }

    protected function tearDown(): void
    {
        if ($this->subscriber !== null) {
            $this->getEntityManager()->getEventManager()
                ->removeEventListener([Events::postPersist], $this->subscriber);
        }
        $this->setModuleEnabled(false);
        $this->setDefault('');
        TestDataService::truncateSpecificTables([WfoAssignmentRule::class]);
        parent::tearDown();
    }

    private function setModuleEnabled(bool $enabled): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            "UPDATE ohrm_module SET status = :status WHERE name = 'wfo'",
            ['status' => $enabled ? 1 : 0]
        );
        $this->getEntityManager()->clear();
    }

    private function setDefault(string $value): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            "REPLACE INTO hs_hr_config (name, value) VALUES ('wfo.default_policy', :value)",
            ['value' => $value]
        );
        // The config row read earlier stays in Doctrine's identity map
        $this->getEntityManager()->clear();
    }

    private function setConfig(string $name, string $value): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            'REPLACE INTO hs_hr_config (name, value) VALUES (:name, :value)',
            ['value' => $value, 'name' => $name]
        );
    }

    private function assignmentOf(int $empNumber): ?array
    {
        $this->getEntityManager()->clear();
        $assignments = $this->getEntityManager()->getRepository(WfoAssignment::class)
            ->findBy(['employee' => $empNumber]);
        if ($assignments === []) {
            return null;
        }
        $this->assertCount(1, $assignments);
        return [
            'policyId' => $assignments[0]->getPolicy() === null ? null : $assignments[0]->getPolicy()->getId(),
            'effectiveFrom' => $assignments[0]->getEffectiveFrom()->format('Y-m-d'),
        ];
    }

    public function testNothingWithoutADefault(): void
    {
        $this->assertNull((new AssignmentService())->assignNewEmployee(3));
        $this->assertNull($this->assignmentOf(3));
    }

    public function testNothingWhileTheModuleIsOff(): void
    {
        $this->setDefault('exempt');
        $this->setModuleEnabled(false);
        $this->assertNull((new AssignmentService())->assignNewEmployee(3));
        $this->assertNull($this->assignmentOf(3));
    }

    public function testNothingForAnEmployeeWithAnAssignment(): void
    {
        $this->setDefault('2');
        $this->assertNull((new AssignmentService())->assignNewEmployee(7));
        $this->assertEquals(['policyId' => 1, 'effectiveFrom' => '2026-12-07'], $this->assignmentOf(7));
    }

    public function testDefaultStartsOnTheGoLiveDateWhenLater(): void
    {
        $this->setDefault('exempt');
        (new AssignmentService())->assignNewEmployee(3);
        $this->assertEquals(['policyId' => null, 'effectiveFrom' => '2026-12-16'], $this->assignmentOf(3));

        $history = $this->getEntityManager()->getRepository(WfoHistory::class)->findOneBy([]);
        $this->assertEquals(
            ['policyId' => null, 'effectiveFrom' => '2026-12-16', 'source' => AssignmentService::SOURCE_DEFAULT],
            $history->getNewValue()
        );
        $this->assertEquals(3, $history->getEmployee()->getEmpNumber());
    }

    public function testDefaultStartsOnTheJoinedDateOrToday(): void
    {
        $this->setConfig('wfo.go_live_date', '');
        $this->setDefault('1');
        (new AssignmentService())->assignNewEmployee(3);
        (new AssignmentService())->assignNewEmployee(5);
        $this->setConfig('wfo.go_live_date', '2026-12-16');
        $this->assertEquals(['policyId' => 1, 'effectiveFrom' => '2026-12-09'], $this->assignmentOf(3));
        $this->assertEquals(['policyId' => 1, 'effectiveFrom' => '2026-12-12'], $this->assignmentOf(5));
    }

    public function testDefaultWaitsForThePolicysFirstVersion(): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            "UPDATE ohrm_wfo_policy_version SET effective_from = '2027-01-04' WHERE id = 2"
        );
        $this->setDefault('2');
        (new AssignmentService())->assignNewEmployee(3);
        $this->assertEquals(['policyId' => 2, 'effectiveFrom' => '2027-01-04'], $this->assignmentOf(3));
    }

    /**
     * Rule 1: Delivery Managers -> Managers; rule 2: Engineering and below -> Monthly flex
     * @return WfoAssignmentRule[]
     */
    private function createRules(): array
    {
        $values = [
            'subunitIds' => [],
            'includeChildren' => true,
            'jobTitleMode' => WfoAssignmentRule::JOB_TITLES_ANY,
            'jobTitleIds' => [],
            'locationIds' => [],
        ];
        $service = new AssignmentRuleService();
        return [
            $service->createRule(array_merge($values, [
                'policyId' => 2,
                'jobTitleMode' => WfoAssignmentRule::JOB_TITLES_ONLY,
                'jobTitleIds' => [1],
            ])),
            $service->createRule(array_merge($values, ['policyId' => 4, 'subunitIds' => [3]])),
        ];
    }

    public function testTheFirstMatchingRuleWinsOverTheDefault(): void
    {
        $this->setDefault('exempt');
        [, $engineering] = $this->createRules();
        // Employee 5 is in Engineering with a job title no rule names
        $this->getEntityManager()->getConnection()->executeStatement(
            "INSERT INTO ohrm_job_title (id, job_title, is_deleted) VALUES (9, 'Scrum Master', 0)"
        );
        $this->getEntityManager()->getConnection()->executeStatement(
            'UPDATE hs_hr_employee SET job_title_code = 9 WHERE emp_number = 5'
        );
        (new AssignmentService())->assignNewEmployee(5);
        $this->assertEquals(['policyId' => 4, 'effectiveFrom' => '2026-12-16'], $this->assignmentOf(5));

        $history = $this->getEntityManager()->getRepository(WfoHistory::class)
            ->findOneBy(['entity' => AssignmentService::HISTORY_ENTITY]);
        $this->assertEquals([
            'policyId' => 4,
            'effectiveFrom' => '2026-12-16',
            'source' => AssignmentService::SOURCE_RULE,
            'ruleId' => $engineering->getId(),
        ], $history->getNewValue());
    }

    public function testTheChoiceOnAddEmployeeWinsOverTheRules(): void
    {
        $this->createRules();
        (new AssignmentService())->assignNewEmployee(3, true, 1);
        $this->assertEquals(['policyId' => 1, 'effectiveFrom' => '2026-12-16'], $this->assignmentOf(3));
        $history = $this->getEntityManager()->getRepository(WfoHistory::class)
            ->findOneBy(['entity' => AssignmentService::HISTORY_ENTITY]);
        $this->assertEquals(AssignmentService::SOURCE_CHOSEN_ON_CREATE, $history->getNewValue()['source']);
    }

    public function testPolicyChosenOnAddEmployee(): void
    {
        $this->setDefault('1');
        (new AssignmentService())->assignNewEmployee(3, true, null);
        $this->assertEquals(['policyId' => null, 'effectiveFrom' => '2026-12-16'], $this->assignmentOf(3));
        $history = $this->getEntityManager()->getRepository(WfoHistory::class)->findOneBy([]);
        $this->assertEquals(AssignmentService::SOURCE_CHOSEN_ON_CREATE, $history->getNewValue()['source']);
    }

    private function wireSubscriber(): WfoNewEmployees
    {
        $newEmployees = new WfoNewEmployees();
        $this->getContainer()->set(Services::WFO_NEW_EMPLOYEES, $newEmployees);
        $this->subscriber = new WfoNewEmployeeSubscriber();
        $this->getEntityManager()->getEventManager()->addEventListener([Events::postPersist], $this->subscriber);
        $this->getContainer()->get(Services::EVENT_DISPATCHER)->addSubscriber($this->subscriber);
        return $newEmployees;
    }

    private function createEmployee(string $firstName): int
    {
        $employee = new Employee();
        $employee->setFirstName($firstName);
        $employee->setLastName('New');
        (new EmployeeService())->saveNewEmployee($employee);
        return $employee->getEmpNumber();
    }

    public function testACreatedEmployeeGetsTheDefault(): void
    {
        $this->wireSubscriber();
        $this->setDefault('exempt');
        $empNumber = $this->createEmployee('Nia');
        $this->assertEquals(['policyId' => null, 'effectiveFrom' => '2026-12-16'], $this->assignmentOf($empNumber));
    }

    public function testACreatedEmployeeGetsTheChosenPolicy(): void
    {
        $this->wireSubscriber()->choose(2);
        $this->setDefault('exempt');
        $empNumber = $this->createEmployee('Cho');
        $this->assertEquals(['policyId' => 2, 'effectiveFrom' => '2026-12-16'], $this->assignmentOf($empNumber));
    }

    public function testEditingAnExistingEmployeeAssignsNothing(): void
    {
        $this->wireSubscriber();
        $this->setDefault('exempt');
        $employee = $this->getEntityManager()->find(Employee::class, 5);
        $employee->setMiddleName('Edited');
        (new EmployeeService())->saveEmployee($employee);
        $this->assertNull($this->assignmentOf(5));
    }

    public function testOnlyWfoHrChoosesOnAddEmployeeWhileTheModuleIsOn(): void
    {
        $this->setDefault('2');
        $this->assertEquals(
            [
                'policies' => [
                    ['id' => 2, 'label' => 'Managers'],
                    ['id' => 4, 'label' => 'Monthly flex'],
                    ['id' => 1, 'label' => 'Standard'],
                ],
                'exemptDefault' => false,
                'defaultPolicyId' => 2,
            ],
            (new AssignmentService())->getAddEmployeeChoices()
        );
        $this->setDefault('exempt');
        $choices = (new AssignmentService())->getAddEmployeeChoices();
        $this->assertTrue($choices['exemptDefault']);
        $this->assertNull($choices['defaultPolicyId']);

        $this->actAs(5, 5);
        $this->assertNull((new AssignmentService())->getAddEmployeeChoices());
        // A Planner does not choose either
        $this->getEntityManager()->getConnection()->executeStatement(
            "INSERT INTO ohrm_wfo_role_rule (role, rule_type, ref_id, created_at) VALUES ('PLANNER', 'USER', 5, NOW())"
        );
        $this->assertNull((new AssignmentService())->getAddEmployeeChoices());
        $this->actAs(1, 1);
        $this->setModuleEnabled(false);
        $this->assertNull((new AssignmentService())->getAddEmployeeChoices());
    }

    public function testChoiceOnAddEmployee(): void
    {
        $newEmployees = $this->wireSubscriber();
        $this->assertInvalid(fn () => (new AssignmentService())->chooseForNewEmployee(3), 'wfoPolicyId');
        $this->assertEquals(['chosen' => false, 'policyId' => null], $newEmployees->takeChoice());

        (new AssignmentService())->chooseForNewEmployee(null);
        $this->assertEquals(['chosen' => true, 'policyId' => null], $newEmployees->takeChoice());

        // Not WfoHr: ignored, the default applies
        $this->actAs(5, 5);
        $newEmployees = new WfoNewEmployees();
        $this->getContainer()->set(Services::WFO_NEW_EMPLOYEES, $newEmployees);
        (new AssignmentService())->chooseForNewEmployee(2);
        $this->assertEquals(['chosen' => false, 'policyId' => null], $newEmployees->takeChoice());
    }
}
