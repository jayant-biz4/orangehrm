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

use OrangeHRM\Entity\Employee;
use OrangeHRM\Entity\OAuthClient;
use OrangeHRM\Entity\User;
use OrangeHRM\Entity\WfoRoleRule;
use OrangeHRM\Tests\Util\KernelTestCase;
use OrangeHRM\Tests\Util\TestDataService;
use OrangeHRM\Wfo\Service\HometownManagerResolver;

/**
 * Fork patch (WFO)
 * Managers for the home-town emails: supervisors plus the DM (first Report-to level holding a WFO Viewer).
 * Fixture WfoEvaluation.yaml employees 1 to 6 (Asha, Ben, Cid, Dev, Esha, Fay); Cid (3) is the employee.
 * @group Wfo
 * @group Service
 */
class HometownManagerResolverTest extends KernelTestCase
{
    protected function setUp(): void
    {
        EvaluationServiceTest::populate($this->getEntityManager()->getConnection());
        TestDataService::truncateSpecificTables([WfoRoleRule::class, OAuthClient::class, User::class]);
        $connection = $this->getEntityManager()->getConnection();
        $connection->executeStatement('DELETE FROM hs_hr_emp_reportto');
        $connection->executeStatement(
            "INSERT IGNORE INTO ohrm_emp_reporting_method (reporting_method_id, reporting_method_name) VALUES (1, 'Direct')"
        );
        $essRoleId = $connection->fetchOne("SELECT id FROM ohrm_user_role WHERE name = 'ESS'");
        if ($essRoleId === false) {
            $connection->insert('ohrm_user_role', ['name' => 'ESS', 'display_name' => 'ESS', 'is_assignable' => 1, 'is_predefined' => 1]);
            $essRoleId = $connection->lastInsertId();
        }
        foreach ([1, 2, 3, 4, 5, 6] as $emp) {
            $connection->insert('ohrm_user', [
                'id' => $emp,
                'user_role_id' => $essRoleId,
                'emp_number' => $emp,
                'user_name' => "user$emp",
                'user_password' => 'x',
                'status' => 1,
                'deleted' => 0,
            ]);
        }
    }

    protected function tearDown(): void
    {
        $connection = $this->getEntityManager()->getConnection();
        $connection->executeStatement('DELETE FROM hs_hr_emp_reportto');
        EvaluationServiceTest::cleanUp($connection);
        TestDataService::truncateSpecificTables([WfoRoleRule::class, User::class]);
        parent::tearDown();
    }

    /**
     * @param int[] $chain each reports to the next: [3, 2, 1] makes 2 the supervisor of 3 and 1 of 2
     */
    private function chain(array $chain): void
    {
        for ($i = 0; $i < count($chain) - 1; $i++) {
            $this->getEntityManager()->getConnection()->insert('hs_hr_emp_reportto', [
                'erep_sub_emp_number' => $chain[$i],
                'erep_sup_emp_number' => $chain[$i + 1],
                'erep_reporting_mode' => 1,
            ]);
        }
    }

    private function viewers(int ...$empNumbers): void
    {
        foreach ($empNumbers as $emp) {
            $this->getEntityManager()->getConnection()->insert('ohrm_wfo_role_rule', [
                'role' => 'VIEWER',
                'rule_type' => 'USER',
                'ref_id' => $emp,
                'created_at' => '2026-12-01 00:00:00',
            ]);
        }
    }

    /**
     * @return int[]
     */
    private function managers(): array
    {
        $employee = $this->getEntityManager()->find(Employee::class, 3);
        $numbers = array_map(
            fn (Employee $manager) => $manager->getEmpNumber(),
            (new HometownManagerResolver())->getManagers($employee)
        );
        sort($numbers);
        return $numbers;
    }

    public function testDirectSupervisorsReturned(): void
    {
        $this->chain([3, 2, 1]);
        $this->getEntityManager()->getConnection()->insert('hs_hr_emp_reportto', [
            'erep_sub_emp_number' => 3,
            'erep_sup_emp_number' => 4,
            'erep_reporting_mode' => 1,
        ]);

        $this->assertSame([2, 4], $this->managers());
    }

    public function testDmIsNearestViewerLevel(): void
    {
        $this->chain([3, 2, 1, 4]);
        $this->viewers(1, 4);

        $this->assertSame([1, 2], $this->managers());
    }

    public function testSupervisorWhoIsViewerIsDm(): void
    {
        $this->chain([3, 2, 1, 4]);
        $this->viewers(2, 4);

        // 2 is both supervisor and DM; the walk stops there so 4 is not a manager
        $this->assertSame([2], $this->managers());
    }

    public function testTwoSupervisorsAtOneLevelOnlyOneViewer(): void
    {
        // 3 reports to 2 and 4; 2 reports to 1; 4 reports to 5; only 4 and 5 and 1 are Viewers
        $this->chain([3, 2, 1]);
        $this->chain([3, 4, 5]);
        $this->viewers(4, 5);

        // both supervisors; 4 is the DM, so the walk stops and 5 (Viewer, level 2) is not a manager
        $this->assertSame([2, 4], $this->managers());
    }

    public function testDmWalkIsCycleSafe(): void
    {
        $this->chain([3, 2, 1, 3]);

        // no Viewer anywhere: only the direct supervisor, and the walk ends at the cycle
        $this->assertSame([2], $this->managers());
    }

    public function testViewerWithoutEmailStopsWalk(): void
    {
        $this->chain([3, 2, 1, 4]);
        $this->viewers(1, 4);
        $connection = $this->getEntityManager()->getConnection();
        $connection->update('hs_hr_employee', ['emp_work_email' => null], ['emp_number' => 1]);
        $this->getEntityManager()->clear();

        // 1 has no email but is still the DM, so 4 is not reached
        $this->assertSame([1, 2], $this->managers());
    }
}
