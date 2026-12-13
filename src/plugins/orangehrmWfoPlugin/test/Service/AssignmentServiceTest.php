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
use Doctrine\DBAL\DriverManager;
use OrangeHRM\Entity\WfoBulkAssignment;
use OrangeHRM\Entity\WfoHistory;
use OrangeHRM\Wfo\Service\AssignmentService;
use OrangeHRM\Wfo\Service\WfoEmployeeLock;

/**
 * Policies: 1 Standard (W), 2 Managers (W), 3 Retired (inactive), 4 Monthly flex (M).
 * Employee 3 joined 2026-12-09 and has no assignment; employee 5 has none either. Go-live 2026-12-16.
 *
 * @group Wfo
 * @group Service
 */
class AssignmentServiceTest extends AbstractWfoEmployeeSetupTestCase
{
    private function assign(int $empNumber, ?int $policyId, string $from)
    {
        return (new AssignmentService())->assign($empNumber, $policyId, new DateTime($from));
    }

    public function testAssignOnPeriodStart(): void
    {
        $assignment = $this->assign(7, 2, '2026-12-14');
        $this->assertNotNull($assignment->getId());
        $this->assertEquals(2, $assignment->getPolicy()->getId());
        $this->assertEquals(7, $assignment->getEmployee()->getEmpNumber());
        $this->assertEquals(1, $assignment->getCreatedBy()->getId());
        $history = $this->getEntityManager()->getRepository(WfoHistory::class)
            ->findOneBy(['entity' => AssignmentService::HISTORY_ENTITY, 'action' => WfoHistory::ACTION_CREATE]);
        $this->assertEquals(7, $history->getEmployee()->getEmpNumber());
        $this->assertEquals(['policyId' => 2, 'effectiveFrom' => '2026-12-14'], $history->getNewValue());
    }

    public function testAssignRequiresPeriodStart(): void
    {
        $this->assertInvalid(fn () => $this->assign(7, 1, '2027-01-05'), 'effectiveFrom');
        // monthly policy: the 1st only
        $this->assertInvalid(fn () => $this->assign(7, 4, '2026-12-14'), 'effectiveFrom');
        $this->assertEquals(4, $this->assign(7, 4, '2027-01-01')->getPolicy()->getId());
    }

    public function testFirstAssignmentMayStartOnJoinedDate(): void
    {
        $this->assertEquals('2026-12-09', $this->assign(3, 1, '2026-12-09')->getEffectiveFrom()->format('Y-m-d'));
        // no longer the first: a later change needs a period start
        $this->assertInvalid(fn () => $this->assign(3, 2, '2026-12-10'), 'effectiveFrom');
    }

    public function testFirstAssignmentMayStartOnGoLiveDate(): void
    {
        $this->assertEquals('2026-12-16', $this->assign(5, 1, '2026-12-16')->getEffectiveFrom()->format('Y-m-d'));
        // employee 7 already has an assignment, so go-live is no exception for them
        $this->assertInvalid(fn () => $this->assign(7, 2, '2026-12-16'), 'effectiveFrom');
        // any other date is not an exception for a first assignment
        $this->assertInvalid(fn () => $this->assign(3, 1, '2026-12-10'), 'effectiveFrom');
    }

    public function testAssignInactivePolicyRefused(): void
    {
        $this->assertInvalid(fn () => $this->assign(7, 3, '2026-12-14'), 'policyId');
        $this->assertInvalid(fn () => $this->assign(7, 99, '2026-12-14'), 'policyId');
    }

    public function testPolicyWithoutVersionOnDateRefused(): void
    {
        // Monthly flex starts 2026-12-01
        $this->assertInvalid(fn () => $this->assign(3, 4, '2026-11-01'), 'effectiveFrom');
    }

    public function testUnknownEmployeeRefused(): void
    {
        $this->assertInvalid(fn () => $this->assign(99, 1, '2026-12-14'), 'empNumber');
    }

    public function testExemptAssignment(): void
    {
        $assignment = $this->assign(7, null, '2026-12-14');
        $this->assertNull($assignment->getPolicy());
        // leaving a weekly policy mid-week splits its period
        $this->assertInvalid(fn () => $this->assign(4, null, '2026-12-15'), 'effectiveFrom');
        // a first assignment may be Exempt from any date
        $this->assertNull($this->assign(5, null, '2026-12-10')->getPolicy());
    }

    public function testChangeToExemptIsAudited(): void
    {
        $this->assign(7, 2, '2026-12-07');
        $this->assign(7, null, '2026-12-07');
        $history = $this->getEntityManager()->getRepository(WfoHistory::class)
            ->findOneBy(['entity' => AssignmentService::HISTORY_ENTITY], ['id' => 'DESC']);
        $this->assertEquals(WfoHistory::ACTION_UPDATE, $history->getAction());
        $this->assertEquals(7, $history->getEmployee()->getEmpNumber());
        $this->assertEquals(1, $history->getUser()->getId());
        $this->assertEquals(['policyId' => 2, 'effectiveFrom' => '2026-12-07'], $history->getOldValue());
        $this->assertEquals(['policyId' => null, 'effectiveFrom' => '2026-12-07'], $history->getNewValue());
        $this->assertNotNull($history->getCreatedAt());
    }

    public function testSameDateReplacesAssignment(): void
    {
        $assignment = $this->assign(7, 2, '2026-12-07');
        $this->assertEquals(3, $assignment->getId());
        $this->assertEquals(2, $assignment->getPolicy()->getId());
        $this->assertEquals(1, $assignment->getUpdatedBy()->getId());
        $this->assertEquals(1, $this->historyCount(AssignmentService::HISTORY_ENTITY, WfoHistory::ACTION_UPDATE));
    }

    public function testBulkAssignSkipsOwnRecordAndPastEmployees(): void
    {
        $result = (new AssignmentService())->assignBulk(['subunitIds' => [2]], 1, new DateTime('2026-12-14'));
        $this->assertEquals([2], array_map(fn ($a) => $a->getEmployee()->getEmpNumber(), $result['assigned']));
        $this->assertEquals(1, $result['skipped'][0]['empNumber']);
        $this->assertEquals('Hema Ops', $result['skipped'][0]['name']);
        $this->assertCount(1, $result['skipped']);

        // Engineering and its child Platform; employee 6 is terminated
        $result = (new AssignmentService())->assignBulk(['subunitIds' => [3]], 2, new DateTime('2026-12-21'));
        $assigned = array_map(fn ($a) => $a->getEmployee()->getEmpNumber(), $result['assigned']);
        sort($assigned);
        $this->assertEquals([3, 4, 5, 7], $assigned);
        $this->assertEquals([], $result['skipped']);
    }

    public function testBulkRunIsRecordedWithItsFiltersAndSkips(): void
    {
        $result = (new AssignmentService())->assignBulk(['subunitIds' => [2]], 1, new DateTime('2026-12-14'));
        $run = $result['bulkAssignment'];
        $this->getEntityManager()->clear();
        $run = $this->getEntityManager()->find(WfoBulkAssignment::class, $run->getId());

        $this->assertEquals(['subunitIds' => [['id' => 2, 'name' => 'HR']]], $run->getFilters());
        $this->assertEquals(1, $run->getPolicy()->getId());
        $this->assertEquals('2026-12-14', $run->getEffectiveFrom()->format('Y-m-d'));
        $this->assertEquals(1, $run->getAssignedCount());
        $this->assertEquals(1, $run->getSkippedCount());
        $this->assertEquals(1, $run->getCreatedBy()->getId());

        $skips = $run->getSkips()->toArray();
        $this->assertCount(1, $skips);
        $this->assertEquals(1, $skips[0]->getEmployee()->getEmpNumber());
        $this->assertEquals(AssignmentService::SELF_CHANGE_MESSAGE, $skips[0]->getReason());

        $history = $this->getEntityManager()->getRepository(WfoHistory::class)
            ->findBy(['bulkAssignmentId' => $run->getId()]);
        $this->assertEquals([2], array_map(fn (WfoHistory $entry) => $entry->getEmployee()->getEmpNumber(), $history));
    }

    public function testSingleAssignmentIsNotPartOfARun(): void
    {
        $this->assign(7, 2, '2026-12-14');
        $history = $this->getEntityManager()->getRepository(WfoHistory::class)->findOneBy([]);
        $this->assertNull($history->getBulkAssignmentId());
    }

    public function testBulkAssignTakesSeveralIdsPerFilter(): void
    {
        // HR Operations or Platform: one employee each
        $result = (new AssignmentService())->assignBulk(['subunitIds' => [5, 4]], 2, new DateTime('2026-12-21'));
        $assigned = array_map(fn ($a) => $a->getEmployee()->getEmpNumber(), $result['assigned']);
        sort($assigned);
        $this->assertEquals([2, 7], $assigned);
    }

    public function testBulkAssignReportsInvalidEmployees(): void
    {
        // a Tuesday: employees with an assignment are skipped, the others take it as their first
        $result = (new AssignmentService())->assignBulk(['jobTitleIds' => [1]], 1, new DateTime('2026-12-15'));
        $this->assertEquals([], $result['assigned']);
        $this->assertEquals(4, $result['skipped'][0]['empNumber']);
        $this->assertNotEmpty($result['skipped'][0]['reason']);
    }

    public function testBulkAssignSkipsLockedEmployee(): void
    {
        $lock = $this->getMockBuilder(WfoEmployeeLock::class)
            ->onlyMethods(['getTimeoutSeconds'])
            ->getMock();
        $lock->method('getTimeoutSeconds')->willReturn(0);
        $service = $this->getMockBuilder(AssignmentService::class)
            ->onlyMethods(['getWfoEmployeeLock'])
            ->getMock();
        $service->method('getWfoEmployeeLock')->willReturn($lock);

        $other = DriverManager::getConnection($this->getEntityManager()->getConnection()->getParams());
        try {
            $this->assertEquals(1, (int)$other->fetchOne("SELECT GET_LOCK('wfo_emp_7', 0)"));
            $result = $service->assignBulk(['subunitIds' => [3]], 2, new DateTime('2026-12-21'));
        } finally {
            $other->fetchOne("SELECT RELEASE_LOCK('wfo_emp_7')");
            $other->close();
        }
        $assigned = array_map(fn ($a) => $a->getEmployee()->getEmpNumber(), $result['assigned']);
        sort($assigned);
        $this->assertEquals([3, 4, 5], $assigned);
        $this->assertEquals(
            [['empNumber' => 7, 'name' => 'Plain Engineer', 'reason' => WfoEmployeeLock::LOCK_FAILED_MESSAGE]],
            $result['skipped']
        );
    }

    public function testBulkAssignInactivePolicyRefused(): void
    {
        $this->assertInvalid(
            fn () => (new AssignmentService())->assignBulk(['subunitIds' => [3]], 3, new DateTime('2026-12-14')),
            'policyId'
        );
    }

    public function testHrCannotChangeOwnRecords(): void
    {
        $this->assertForbidden(fn () => $this->assign(1, 2, '2026-12-14'));
        $this->assertForbidden(fn () => $this->assign(1, null, '2026-12-14'));
        $this->assertEquals(0, $this->historyCount(AssignmentService::HISTORY_ENTITY, WfoHistory::ACTION_CREATE));

        // another HR user may
        $this->actAs(2, 2);
        $this->assertEquals(2, $this->assign(1, 2, '2026-12-14')->getPolicy()->getId());
    }
}
