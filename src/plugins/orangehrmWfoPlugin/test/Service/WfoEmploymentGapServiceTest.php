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

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use OrangeHRM\Entity\WfoEmploymentGap;
use OrangeHRM\Tests\Util\KernelTestCase;
use OrangeHRM\Tests\Util\TestDataService;
use OrangeHRM\Wfo\Command\WfoEvaluateCommand;
use OrangeHRM\Wfo\Service\EvaluationService;
use OrangeHRM\Wfo\Service\WfoEmployeeLock;
use OrangeHRM\Wfo\Service\WfoEmploymentGapService;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Fixture WfoEvaluation.yaml; now is Tue 2027-01-12 23:30 in India. Employee 1 has Tue/Thu days; every employee's
 * termination is set straight in the tables, as PIM leaves it.
 * @group Wfo
 * @group Service
 */
class WfoEmploymentGapServiceTest extends KernelTestCase
{
    protected function setUp(): void
    {
        EvaluationServiceTest::populate($this->connection());
        TestDataService::truncateSpecificTables([WfoEmploymentGap::class]);
        EvaluationServiceTest::mockNow($this, EvaluationServiceTest::NOW_UTC);
    }

    protected function tearDown(): void
    {
        $this->connection()->executeStatement('UPDATE hs_hr_employee SET termination_id = NULL');
        TestDataService::truncateSpecificTables([WfoEmploymentGap::class]);
        EvaluationServiceTest::cleanUp($this->connection());
        parent::tearDown();
    }

    private function connection(): Connection
    {
        return $this->getEntityManager()->getConnection();
    }

    private function terminate(int $empNumber, string $date): void
    {
        $this->connection()->insert('ohrm_emp_termination', ['emp_number' => $empNumber, 'termination_date' => $date]);
        $this->connection()->update(
            'hs_hr_employee',
            ['termination_id' => $this->connection()->lastInsertId()],
            ['emp_number' => $empNumber]
        );
        $this->getEntityManager()->clear();
    }

    private function reactivate(int $empNumber): void
    {
        $this->connection()->update('hs_hr_employee', ['termination_id' => null], ['emp_number' => $empNumber]);
        $this->connection()->delete('ohrm_emp_termination', ['emp_number' => $empNumber]);
        $this->getEntityManager()->clear();
    }

    /**
     * @return list<array{0: string, 1: ?string}> terminated_on, reactivated_on
     */
    private function gaps(int $empNumber): array
    {
        return $this->connection()->fetchAllNumeric(
            'SELECT terminated_on, reactivated_on FROM ohrm_wfo_employment_gap WHERE emp_number = ? ORDER BY id',
            [$empNumber]
        );
    }

    private function dayRows(int $empNumber, string $after): int
    {
        return (int)$this->connection()->fetchOne(
            'SELECT COUNT(*) FROM ohrm_wfo_day_result WHERE emp_number = ? AND date > ?',
            [$empNumber, $after]
        );
    }

    public function testTerminationOpensAGapAndDaysAfterItHaveNoRows(): void
    {
        $service = new WfoEmploymentGapService();
        (new EvaluationService())->evaluate([1]);
        $this->assertGreaterThan(0, $this->dayRows(1, '2027-01-07'));

        $this->terminate(1, '2027-01-07');
        $service->onEmployeeSaved(1);

        $this->assertSame([['2027-01-07', null]], $this->gaps(1));
        $this->assertSame(0, $this->dayRows(1, '2027-01-07'));
        // the termination day itself is still employed
        $this->assertNotFalse($this->connection()->fetchOne(
            "SELECT status FROM ohrm_wfo_day_result WHERE emp_number = 1 AND date = '2027-01-07'"
        ));
    }

    public function testReactivationClosesTheGapWithToday(): void
    {
        $service = new WfoEmploymentGapService();
        $this->terminate(1, '2027-01-07');
        $service->onEmployeeSaved(1);

        $this->reactivate(1);
        $service->onEmployeeSaved(1);

        $this->assertSame([['2027-01-07', '2027-01-12']], $this->gaps(1));
        // the history survives: the days between stay without rows, later days are back
        $this->assertSame(0, (int)$this->connection()->fetchOne(
            "SELECT COUNT(*) FROM ohrm_wfo_day_result WHERE emp_number = 1 AND date > '2027-01-07' AND date < '2027-01-12'"
        ));
        $this->assertGreaterThan(0, $this->dayRows(1, '2027-01-11'));
    }

    public function testASecondSaveWhileTerminatedAddsNoGap(): void
    {
        $service = new WfoEmploymentGapService();
        $this->terminate(1, '2027-01-07');
        $service->onEmployeeSaved(1);
        $service->onEmployeeSaved(1);

        $this->assertSame([['2027-01-07', null]], $this->gaps(1));
    }

    public function testASaveOfAnActiveEmployeeWritesNothing(): void
    {
        (new WfoEmploymentGapService())->onEmployeeSaved(2);

        $this->assertSame([], $this->gaps(2));
        $this->assertSame(0, $this->dayRows(2, '1970-01-01'));
    }

    public function testASecondTerminationOpensASecondGap(): void
    {
        $service = new WfoEmploymentGapService();
        $this->terminate(1, '2027-01-07');
        $service->onEmployeeSaved(1);
        $this->reactivate(1);
        $service->onEmployeeSaved(1);
        $this->terminate(1, '2027-01-12');
        $service->onEmployeeSaved(1);

        $this->assertSame([['2027-01-07', '2027-01-12'], ['2027-01-12', null]], $this->gaps(1));
    }

    public function testSyncRepairsMissingAndStaleGapsAndEvaluatesOnlyThose(): void
    {
        $service = new WfoEmploymentGapService();
        // 1: terminated, no gap row. 2: gap open but the employee was re-activated. 3: nothing to do
        $this->terminate(1, '2027-01-07');
        $this->terminate(2, '2027-01-05');
        $service->onEmployeeSaved(2);
        $this->reactivate(2);

        $this->assertSame([1, 2], $service->sync());

        $this->assertSame([['2027-01-07', null]], $this->gaps(1));
        $this->assertSame([['2027-01-05', '2027-01-12']], $this->gaps(2));
        $this->assertSame([], $this->gaps(3));
        $this->assertSame(0, $this->dayRows(1, '2027-01-07'));
        $this->assertGreaterThan(0, $this->dayRows(2, '2027-01-12'));
        $this->assertSame(0, $this->dayRows(3, '1970-01-01'));
        $this->assertSame([], $service->sync());
    }

    public function testSyncFollowsAnEditedTerminationDate(): void
    {
        $service = new WfoEmploymentGapService();
        $this->terminate(1, '2027-01-07');
        $service->onEmployeeSaved(1);
        $this->connection()->update('ohrm_emp_termination', ['termination_date' => '2027-01-08'], ['emp_number' => 1]);
        $this->getEntityManager()->clear();

        $this->assertSame([1], $service->sync());
        $this->assertSame([['2027-01-08', null]], $this->gaps(1));
    }

    public function testTheNightlyCommandSyncsGapsBeforeEvaluating(): void
    {
        $this->connection()->executeStatement("UPDATE ohrm_module SET status = 1 WHERE name = 'wfo'");
        try {
            $this->terminate(1, '2027-01-07');
            (new CommandTester(new WfoEvaluateCommand()))->execute([]);
        } finally {
            $this->connection()->executeStatement("UPDATE ohrm_module SET status = 0 WHERE name = 'wfo'");
        }

        $this->assertSame([['2027-01-07', null]], $this->gaps(1));
        $this->assertSame(0, $this->dayRows(1, '2027-01-07'));
    }

    private function gapServiceWithoutWaiting(): WfoEmploymentGapService
    {
        $lock = $this->getMockBuilder(WfoEmployeeLock::class)->onlyMethods(['getTimeoutSeconds'])->getMock();
        $lock->method('getTimeoutSeconds')->willReturn(0);
        $service = new WfoEmploymentGapService();
        $service->setWfoEmployeeLock($lock);
        return $service;
    }

    public function testSyncGoesOnPastALockedEmployee(): void
    {
        $this->terminate(1, '2027-01-07');
        $this->terminate(2, '2027-01-05');
        $other = DriverManager::getConnection($this->connection()->getParams());
        try {
            $this->assertSame(1, (int)$other->fetchOne("SELECT GET_LOCK('wfo_emp_1', 0)"));
            $this->assertSame([2], $this->gapServiceWithoutWaiting()->sync());
        } finally {
            $other->fetchOne("SELECT RELEASE_LOCK('wfo_emp_1')");
            $other->close();
        }
        $this->assertSame([], $this->gaps(1));
        $this->assertSame([['2027-01-05', null]], $this->gaps(2));
    }

    public function testTheNightlyCommandStillEvaluatesWhenTheSyncHitALockedEmployee(): void
    {
        $this->connection()->executeStatement("UPDATE ohrm_module SET status = 1 WHERE name = 'wfo'");
        // employee 6 has no assignment: only the gap sync touches them
        $this->terminate(6, '2027-01-07');
        $command = new WfoEvaluateCommand();
        $command->setWfoEmploymentGapService($this->gapServiceWithoutWaiting());
        $other = DriverManager::getConnection($this->connection()->getParams());
        try {
            $this->assertSame(1, (int)$other->fetchOne("SELECT GET_LOCK('wfo_emp_6', 0)"));
            $tester = new CommandTester($command);
            $this->assertSame(0, $tester->execute([]));
        } finally {
            $other->fetchOne("SELECT RELEASE_LOCK('wfo_emp_6')");
            $other->close();
            $this->connection()->executeStatement("UPDATE ohrm_module SET status = 0 WHERE name = 'wfo'");
        }
        $this->assertStringContainsString('Evaluated 5 employee(s)', $tester->getDisplay());
        $this->assertSame([], $this->gaps(6));
    }
}
