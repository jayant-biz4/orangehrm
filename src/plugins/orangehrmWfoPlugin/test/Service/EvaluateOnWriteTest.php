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
use OrangeHRM\Entity\WfoBulkAssignment;
use OrangeHRM\Entity\WfoBulkAssignmentSkip;
use OrangeHRM\Entity\WfoHistory;
use OrangeHRM\Framework\Services;
use OrangeHRM\Tests\Util\KernelTestCase;
use OrangeHRM\Tests\Util\TestDataService;
use OrangeHRM\Wfo\Service\AssignmentService;
use OrangeHRM\Wfo\Service\ClientPostingService;
use OrangeHRM\Wfo\Service\EvaluationService;
use OrangeHRM\Wfo\Service\ScheduleFileStore;
use OrangeHRM\Wfo\Service\ScheduleService;
use OrangeHRM\Wfo\Service\ScheduleUploadService;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/**
 * Every write to an employee's WFO setup evaluates them after it commits (technical spec §5.3 "On write").
 * Fixture WfoEvaluation.yaml; now is Tue 2027-01-12 23:30 in India; the auth user is employee 99 (none).
 * @group Wfo
 * @group Service
 */
class EvaluateOnWriteTest extends KernelTestCase
{
    private ?int $wfoModuleStatus = null;

    protected function setUp(): void
    {
        EvaluationServiceTest::populate($this->getEntityManager()->getConnection());
        CorrectionServiceTest::actAs($this, 99, EvaluationServiceTest::NOW_UTC);
    }

    protected function tearDown(): void
    {
        $connection = $this->getEntityManager()->getConnection();
        if ($this->wfoModuleStatus !== null) {
            $connection->update('ohrm_module', ['status' => $this->wfoModuleStatus], ['name' => 'wfo']);
        }
        EvaluationServiceTest::cleanUp($connection);
        TestDataService::truncateSpecificTables([
            WfoBulkAssignmentSkip::class,
            WfoBulkAssignment::class,
            WfoHistory::class,
        ]);
        parent::tearDown();
    }

    /**
     * Replaces the evaluation with one that records each call: the employees, and whether a transaction was
     * still open
     */
    private function recordEvaluations(): object
    {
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
        return $recorder;
    }

    public function testSavingAScheduleEvaluatesAtOnce(): void
    {
        $connection = $this->getEntityManager()->getConnection();
        $this->assertSame(0, (int)$connection->fetchOne('SELECT COUNT(*) FROM ohrm_wfo_day_result WHERE emp_number = 3'));

        (new ScheduleService())->save(3, ['Mon', 'Wed'], new DateTime('2027-01-11'));

        $this->assertNotFalse($connection->fetchOne(
            "SELECT status FROM ohrm_wfo_day_result WHERE emp_number = 3 AND date = '2027-01-11'"
        ));
        $this->assertNotFalse($connection->fetchOne(
            "SELECT status FROM ohrm_wfo_period_result WHERE emp_number = 3 AND period_start = '2027-01-11'"
        ));
    }

    public function testAssigningEvaluatesTheEmployeeAfterCommit(): void
    {
        $recorder = $this->recordEvaluations();
        (new AssignmentService())->assign(6, 1, new DateTime('2027-01-11'));
        $this->assertSame([[[6], false]], $recorder->calls);
    }

    public function testBulkAssignmentEvaluatesOnceAtTheEnd(): void
    {
        $recorder = $this->recordEvaluations();
        $choices = array_fill_keys([1, 2, 3, 4, 5, 6], ['policyId' => 1, 'ruleId' => null]);
        $result = (new AssignmentService())->assignByRules($choices, new DateTime('2027-01-11'), []);
        $this->assertCount(6, $result['assigned']);
        $this->assertSame([[[1, 2, 3, 4, 5, 6], false]], $recorder->calls);
    }

    public function testANewEmployeeIsEvaluated(): void
    {
        $connection = $this->getEntityManager()->getConnection();
        $this->wfoModuleStatus = (int)$connection->fetchOne("SELECT status FROM ohrm_module WHERE name = 'wfo'");
        $connection->update('ohrm_module', ['status' => 1], ['name' => 'wfo']);
        $recorder = $this->recordEvaluations();

        $this->assertNotNull((new AssignmentService())->assignNewEmployee(6, true, 1));
        $this->assertSame([[[6], false]], $recorder->calls);
    }

    public function testDeletingPostingsEvaluatesOnceAtTheEnd(): void
    {
        $recorder = $this->recordEvaluations();
        $service = new ClientPostingService();
        $first = $service->create(2, new DateTime('2027-01-18'), null, 'Acme', null);
        $second = $service->create(3, new DateTime('2027-01-18'), null, 'Acme', null);
        $recorder->calls = [];

        $service->deletePostings([$first->getId(), $second->getId()]);
        $this->assertSame([[[2, 3], false]], $recorder->calls);
    }

    public function testPostingCreateAndEndEvaluate(): void
    {
        $recorder = $this->recordEvaluations();
        $service = new ClientPostingService();
        $posting = $service->create(2, new DateTime('2027-01-18'), null, 'Acme', null);
        $service->end($posting->getId(), new DateTime('2027-01-31'));
        $this->assertSame([[[2], false], [[2], false]], $recorder->calls);
    }

    /**
     * Ruling E: the check (a dry run) evaluates nobody; the save evaluates the saved employees once, at the end
     */
    public function testAnUploadEvaluatesOnlyAfterTheRealSave(): void
    {
        $this->getContainer()->set(Services::CACHE, new ArrayAdapter());
        $recorder = $this->recordEvaluations();
        $connection = $this->getEntityManager()->getConnection();
        $connection->executeStatement('UPDATE hs_hr_employee SET work_station = 2 WHERE emp_number IN (3, 4, 6)');
        $connection->executeStatement('INSERT INTO hs_hr_emp_locations (emp_number, location_id) VALUES (3, 1), (4, 1), (6, 1)');
        $file = "Employee Id,Weekdays\n"
            . "E003,\"Mon,Wed\"\n"
            . "E004,\"Tue,Thu\"\n"
            . "E006,\"Tue,Thu\"\n";
        $service = new ScheduleUploadService();
        $service->setFileStore(new ScheduleFileStore($dir = sys_get_temp_dir() . '/wfo-evaluate-test-' . bin2hex(random_bytes(4))));

        try {
            $uploadId = $service->upload('plan.csv', $file, 1, 1, new DateTime('2027-01-18'))['uploadId'];
            $this->assertSame([], $recorder->calls);

            $rows = $service->save($uploadId, true)['rows'];
            $this->assertSame([true, true, false], array_column($rows, 'saved'));
            $this->assertSame([[[3, 4], false]], $recorder->calls);
        } finally {
            $connection->executeStatement('UPDATE ohrm_wfo_schedule SET upload_id = NULL');
            $connection->executeStatement('DELETE FROM ohrm_wfo_schedule_upload');
            $connection->executeStatement('DELETE FROM hs_hr_emp_locations WHERE emp_number IN (3, 4, 6)');
            foreach (glob($dir . '/{,.}*', GLOB_BRACE) ?: [] as $stored) {
                is_file($stored) && unlink($stored);
            }
            is_dir($dir) && rmdir($dir);
        }
    }
}
