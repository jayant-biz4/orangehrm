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

use OrangeHRM\Wfo\Service\WfoVisibilityService;

/**
 * WfoEmployeeSetup.yaml: today is 2026-12-12. User 5 is Admin, 1 and 2 are WFO HR by the subunit rule, 7 is ESS
 * with policy 1 from 2026-12-07. Users 8 (viewer rule) and 9 (no rule) belong to employee 3, who has no assignment.
 *
 * @group Wfo
 * @group Service
 */
class WfoVisibilityServiceTest extends AbstractWfoEmployeeSetupTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $connection = $this->getEntityManager()->getConnection();
        $connection->executeStatement(
            "INSERT INTO ohrm_user (id, user_role_id, emp_number, user_name, user_password, status, deleted)
             VALUES (8, 2, 5, 'viewer', 'x', 1, 0), (9, 2, 3, 'nobody', 'x', 1, 0)"
        );
        $connection->executeStatement(
            "INSERT INTO ohrm_wfo_role_rule (role, rule_type, ref_id, created_at)
             VALUES ('VIEWER', 'USER', 8, '2026-12-01 00:00:00')"
        );
    }

    protected function tearDown(): void
    {
        $this->getEntityManager()->getConnection()->executeStatement('DELETE FROM hs_hr_emp_reportto');
        parent::tearDown();
    }

    private function reportsTo(int $subordinate, int $supervisor): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            "INSERT IGNORE INTO ohrm_emp_reporting_method (reporting_method_id, reporting_method_name) VALUES (1, 'Direct')"
        );
        $this->getEntityManager()->getConnection()->insert('hs_hr_emp_reportto', [
            'erep_sup_emp_number' => $supervisor,
            'erep_sub_emp_number' => $subordinate,
            'erep_reporting_mode' => 1,
        ]);
    }

    private function canSee(int $userId): bool
    {
        // A fresh kernel and service, as each request has
        $this->actAs(1, 1);
        return (new WfoVisibilityService())->canSeeWfo($userId);
    }

    private function setAssignments(int $empNumber, array $rows): void
    {
        $connection = $this->getEntityManager()->getConnection();
        $connection->executeStatement('DELETE FROM ohrm_wfo_assignment WHERE emp_number = ?', [$empNumber]);
        foreach ($rows as [$policyId, $from]) {
            $connection->insert('ohrm_wfo_assignment', [
                'emp_number' => $empNumber,
                'policy_id' => $policyId,
                'effective_from' => $from,
                'created_at' => '2026-12-01 00:00:00',
            ]);
        }
        $this->getEntityManager()->clear();
    }

    public function testAdminSeesWfo(): void
    {
        $this->assertTrue($this->canSee(5));
    }

    public function testWfoHrByRulesSeesWfo(): void
    {
        $this->assertTrue($this->canSee(2));
    }

    public function testWfoViewerSeesWfo(): void
    {
        $this->assertTrue($this->canSee(8));
    }

    public function testEmployeeWithPolicyInForceTodaySeesWfo(): void
    {
        $this->assertTrue($this->canSee(7));
    }

    /**
     * An employee sees WFO once their policy has started, not before (today is 2026-12-12)
     */
    public function testEmployeeWithPolicyStartingNextWeekDoesNotYet(): void
    {
        $this->setAssignments(3, [[1, '2026-12-14']]);
        $this->assertFalse($this->canSee(9));
    }

    public function testEmployeeAssignedAPolicyWhoseFirstVersionStartsLaterDoesNotYet(): void
    {
        // assigned since 2026-12-07, but the policy's rules start on 2026-12-21
        $this->getEntityManager()->getConnection()->executeStatement(
            "UPDATE ohrm_wfo_policy_version SET effective_from = '2026-12-21' WHERE id = 1"
        );
        $this->setAssignments(3, [[1, '2026-12-07']]);
        $this->assertFalse($this->canSee(9));
    }

    public function testEmployeeWithOnlyExemptAssignmentDoesNot(): void
    {
        $this->setAssignments(3, [[null, '2026-12-07']]);
        $this->assertFalse($this->canSee(9));
    }

    public function testEmployeeWithoutAssignmentDoesNot(): void
    {
        $this->assertFalse($this->canSee(9));
    }

    public function testEmployeeWhosePolicyEndedDoesNot(): void
    {
        $this->setAssignments(3, [[1, '2026-11-02'], [null, '2026-12-07']]);
        $this->assertFalse($this->canSee(9));
    }

    public function testEmployeeExemptNowButPolicyUpcomingDoesNotYet(): void
    {
        $this->setAssignments(3, [[null, '2026-12-07'], [1, '2026-12-21']]);
        $this->assertFalse($this->canSee(9));
    }

    /**
     * Employee 3 (user 9) has no assignment; supervisors reach WFO > Requests for their reportees' home-town requests
     */
    public function testSupervisorWithActiveDirectReporteeSeesWfo(): void
    {
        $this->reportsTo(7, 3);
        $this->assertTrue($this->canSee(9));
    }

    public function testExemptSupervisorWithActiveDirectReporteeSeesWfo(): void
    {
        $this->setAssignments(3, [[null, '2026-12-07']]);
        $this->reportsTo(7, 3);
        $this->assertTrue($this->canSee(9));
    }

    public function testSupervisorWhoseOnlyReporteeIsTerminatedDoesNot(): void
    {
        $this->reportsTo(6, 3);
        $this->assertFalse($this->canSee(9));
    }

    public function testReporteeOfAnotherSupervisorDoesNotGainAccess(): void
    {
        // employee 3 reports to 7: being someone's reportee is not enough
        $this->reportsTo(3, 7);
        $this->assertFalse($this->canSee(9));
    }

    public function testUnknownUserDoesNot(): void
    {
        $this->assertFalse($this->canSee(999));
    }

    public function testAnswerIsMemoisedPerRequest(): void
    {
        $this->actAs(1, 1);
        $service = new WfoVisibilityService();
        $this->assertTrue($service->canSeeWfo(7));
        $this->setAssignments(7, []);
        $this->assertTrue($service->canSeeWfo(7));
        $this->assertFalse((new WfoVisibilityService())->canSeeWfo(7));
    }
}
