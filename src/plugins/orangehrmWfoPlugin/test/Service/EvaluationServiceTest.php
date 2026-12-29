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
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use OrangeHRM\Config\Config;
use OrangeHRM\Core\Service\DateTimeHelperService;
use OrangeHRM\Entity\Employee;
use OrangeHRM\Entity\EmployeeTerminationRecord;
use OrangeHRM\Entity\Holiday;
use OrangeHRM\Entity\Leave;
use OrangeHRM\Entity\LeaveRequest;
use OrangeHRM\Entity\WfoClientPosting;
use OrangeHRM\Entity\WfoCorrection;
use OrangeHRM\Entity\WfoEmploymentGap;
use OrangeHRM\Framework\Services;
use OrangeHRM\ORM\Doctrine;
use OrangeHRM\Tests\Util\KernelTestCase;
use OrangeHRM\Tests\Util\TestDataService;
use OrangeHRM\Tests\Wfo\Dao\WfoInputDaoTest;
use OrangeHRM\Wfo\Dao\WfoResultDao;
use OrangeHRM\Wfo\Evaluation\WfoInputLoader;
use OrangeHRM\Wfo\Service\EvaluationService;
use OrangeHRM\Wfo\Service\WfoEmployeeLock;
use RuntimeException;

/**
 * Fixture WfoEvaluation.yaml. Now is Tue 2027-01-12 23:30 in India: asOf = today = 2027-01-12.
 * @group Wfo
 * @group Evaluation
 */
class EvaluationServiceTest extends KernelTestCase
{
    public const NOW_UTC = '2027-01-12 18:00:00';

    protected function setUp(): void
    {
        self::populate($this->getEntityManager()->getConnection());
        self::mockNow($this, self::NOW_UTC);
    }

    protected function tearDown(): void
    {
        self::cleanUp($this->getEntityManager()->getConnection());
        parent::tearDown();
    }

    /**
     * Fixture, eSSL as the active presence source for every record, no stored results. Nothing left from
     * earlier tests: no managed entities (same ids, other rows), no rows of inputs this fixture has none of.
     */
    public static function populate(Connection $connection): void
    {
        Doctrine::getEntityManager()->clear();
        TestDataService::truncateSpecificTables([
            WfoClientPosting::class,
            WfoCorrection::class,
            WfoEmploymentGap::class,
            Leave::class,
            LeaveRequest::class,
            Holiday::class,
            EmployeeTerminationRecord::class,
        ]);
        $connection->executeStatement('DELETE FROM ohrm_wfo_day_result');
        $connection->executeStatement('DELETE FROM ohrm_wfo_period_result');
        TestDataService::populate(
            Config::get(Config::PLUGINS_DIR) . '/orangehrmWfoPlugin/test/fixtures/WfoEvaluation.yaml'
        );
        WfoInputDaoTest::insertRecordSources($connection, array_fill_keys([1, 2, 3, 4, 5], ['essl', null]));
        if ($connection->fetchOne("SELECT id FROM ohrm_module WHERE name = 'essl_device'") === false) {
            $connection->insert('ohrm_module', ['name' => 'essl_device', 'status' => 1, 'display_name' => 'eSSL Device']);
        }
        $connection->update('ohrm_module', ['status' => 1], ['name' => 'essl_device']);
    }

    public static function cleanUp(Connection $connection): void
    {
        $connection->executeStatement('DELETE FROM ohrm_attendance_record_source');
        $connection->executeStatement('DELETE FROM ohrm_wfo_day_result');
        $connection->executeStatement('DELETE FROM ohrm_wfo_period_result');
    }

    public static function mockNow(KernelTestCase $test, string $utc): void
    {
        $helper = $test->getMockBuilder(DateTimeHelperService::class)->onlyMethods(['getNow'])->getMock();
        $helper->method('getNow')->willReturn(new DateTime($utc, new DateTimeZone('UTC')));
        $test->createKernelWithMockServices([Services::DATETIME_HELPER_SERVICE => $helper]);
    }

    private function connection(): Connection
    {
        return $this->getEntityManager()->getConnection();
    }

    private function day(int $empNumber, string $date): array|false
    {
        return $this->connection()->fetchAssociative(
            'SELECT * FROM ohrm_wfo_day_result WHERE emp_number = ? AND date = ?',
            [$empNumber, $date]
        );
    }

    private function period(int $empNumber, string $start): array|false
    {
        return $this->connection()->fetchAssociative(
            'SELECT * FROM ohrm_wfo_period_result WHERE emp_number = ? AND period_start = ?',
            [$empNumber, $start]
        );
    }

    private function countRows(int $empNumber): array
    {
        return [
            (int)$this->connection()->fetchOne('SELECT COUNT(*) FROM ohrm_wfo_day_result WHERE emp_number = ?', [$empNumber]),
            (int)$this->connection()->fetchOne('SELECT COUNT(*) FROM ohrm_wfo_period_result WHERE emp_number = ?', [$empNumber]),
        ];
    }

    /**
     * Every stored row but its id
     */
    private function allRows(): array
    {
        $strip = fn (array $rows) => array_map(function (array $row) {
            unset($row['id']);
            return $row;
        }, $rows);
        return [
            $strip($this->connection()->fetchAllAssociative('SELECT * FROM ohrm_wfo_day_result ORDER BY emp_number, date')),
            $strip($this->connection()->fetchAllAssociative('SELECT * FROM ohrm_wfo_period_result ORDER BY emp_number, period_start')),
        ];
    }

    public function testAsOf(): void
    {
        $this->assertSame('2027-01-12', (new EvaluationService())->getAsOf());
        self::mockNow($this, '2027-01-12 17:59:59');
        $this->assertSame('2027-01-11', (new EvaluationService())->getAsOf());
    }

    public function testS2EndToEnd(): void
    {
        $this->assertSame(1, (new EvaluationService())->evaluate([1]));

        $tue5 = $this->day(1, '2027-01-05');
        $this->assertSame('MADE_UP', $tue5['status']);
        $this->assertSame('2027-01-11', $tue5['makeup_day']);
        $this->assertSame(1, (int)$tue5['flag_no_approval']);
        $this->assertSame(1, (int)$tue5['is_final']);
        $this->assertSame([1, 2, 1], [(int)$tue5['location_id'], (int)$tue5['subunit_id'], (int)$tue5['job_title_id']]);
        $this->assertSame(self::NOW_UTC, $tue5['evaluated_at']);

        $mon11 = $this->day(1, '2027-01-11');
        $this->assertSame('EXTRA', $mon11['status']);
        $this->assertSame('2027-01-05', $mon11['makeup_for']);
        $this->assertSame('09:00:00', $mon11['device_in']);
        $this->assertSame('NOT_YET', $this->day(1, '2027-01-14')['status']);

        $week = $this->period(1, '2027-01-04');
        $this->assertSame('COMPLIANT', $week['status']);
        $this->assertSame('2027-01-10', $week['period_end']);
        $this->assertSame([1, 1, 10], [(int)$week['made_up'], (int)$week['no_approval_flags'], (int)$week['policy_version_id']]);
        $this->assertSame(1, (int)$week['location_id']);

        // Tue/Thu 5 Jan to 9 Feb (today + 28) plus Mon 11; the weeks begun by today
        $this->assertSame([12, 2], $this->countRows(1));
        $this->assertSame([0, 0], $this->countRows(2));
    }

    /**
     * Ruling E: a NOT_EVALUATED / NO_PRESENCE_SOURCE day (18 characters) is stored in strict SQL mode
     */
    public function testNoPresenceSourceDayIsStoredInStrictMode(): void
    {
        $connection = $this->connection();
        // no active presence source, none ever switched off: past days without presence are not evaluated
        $connection->update('ohrm_module', ['status' => 0], ['name' => 'essl_device']);
        $mode = $connection->fetchOne('SELECT @@SESSION.sql_mode');
        $connection->executeStatement("SET SESSION sql_mode = 'STRICT_TRANS_TABLES'");
        try {
            $this->assertSame(1, (new EvaluationService())->evaluate([3]));
        } finally {
            $connection->executeStatement('SET SESSION sql_mode = ?', [$mode]);
            $connection->update('ohrm_module', ['status' => 1], ['name' => 'essl_device']);
        }
        $tue5 = $this->day(3, '2027-01-05');
        $this->assertSame(['NOT_EVALUATED', 'NO_PRESENCE_SOURCE'], [$tue5['status'], $tue5['reason']]);
    }

    public function testReRunReplacesRows(): void
    {
        $service = new EvaluationService();
        $service->evaluate([1]);
        $first = $this->allRows();
        $service->evaluate([1]);

        $this->assertSame([12, 2], $this->countRows(1));
        $this->assertEquals($first, $this->allRows());
    }

    public function testFinalDayKeepsItsSnapshot(): void
    {
        (new EvaluationService())->evaluate([1]);
        $this->connection()->update('hs_hr_emp_locations', ['location_id' => 2], ['emp_number' => 1]);
        $this->connection()->update('hs_hr_employee', ['work_station' => 1, 'job_title_code' => 2], ['emp_number' => 1]);
        $this->getEntityManager()->clear();

        (new EvaluationService())->evaluate([1]);

        $final = $this->day(1, '2027-01-05');
        $this->assertSame([1, 2, 1], [(int)$final['location_id'], (int)$final['subunit_id'], (int)$final['job_title_id']]);
        $notFinal = $this->day(1, '2027-01-14');
        $this->assertSame(0, (int)$notFinal['is_final']);
        $this->assertSame([2, 1, 2], [(int)$notFinal['location_id'], (int)$notFinal['subunit_id'], (int)$notFinal['job_title_id']]);
        $this->assertSame(1, (int)$this->period(1, '2027-01-04')['location_id']);
        $this->assertSame(2, (int)$this->period(1, '2027-01-11')['location_id']);
    }

    public function testDeletedAssignmentDeletesOldRows(): void
    {
        (new EvaluationService())->evaluate([1, 2]);
        $this->assertNotSame([0, 0], $this->countRows(2));
        $this->connection()->executeStatement('DELETE FROM ohrm_wfo_assignment WHERE emp_number = 2');

        // employees 1, 3, 4, 5 with an assignment, 2 with stored rows
        $this->assertSame(5, (new EvaluationService())->evaluateAll());

        $this->assertSame([0, 0], $this->countRows(2));
        $this->assertSame([12, 2], $this->countRows(1));
        $this->assertNotSame([0, 0], $this->countRows(5));
        $this->assertSame([0, 0], $this->countRows(6));
    }

    public function testBatchesGiveTheSameRows(): void
    {
        $this->assertSame(6, (new EvaluationService())->evaluate([1, 2, 3, 4, 5, 6]));
        $oneBatch = $this->allRows();
        self::cleanUp($this->connection());
        WfoInputDaoTest::insertRecordSources($this->connection(), array_fill_keys([1, 2, 3, 4, 5], ['essl', null]));
        $this->getEntityManager()->clear();

        $service = new EvaluationService();
        $service->setBatchSize(2);
        $this->assertSame(6, $service->evaluate([1, 2, 3, 4, 5, 6]));

        $this->assertEquals($oneBatch, $this->allRows());
        // the entity manager was cleared between batches: nothing of the first batches is still managed
        $managed = $this->getEntityManager()->getUnitOfWork()->getIdentityMap()[Employee::class] ?? [];
        $this->assertLessThanOrEqual(2, count($managed));
    }

    public function testLockedEmployeeIsSkipped(): void
    {
        $lock = $this->getMockBuilder(WfoEmployeeLock::class)->onlyMethods(['getTimeoutSeconds'])->getMock();
        $lock->method('getTimeoutSeconds')->willReturn(0);
        $service = new EvaluationService();
        $service->setWfoEmployeeLock($lock);

        $other = DriverManager::getConnection($this->connection()->getParams());
        try {
            $this->assertSame(1, (int)$other->fetchOne("SELECT GET_LOCK('wfo_emp_1', 0)"));
            $this->assertSame(1, $service->evaluate([1, 2]));
        } finally {
            $other->fetchOne("SELECT RELEASE_LOCK('wfo_emp_1')");
            $other->close();
        }
        $this->assertSame([0, 0], $this->countRows(1));
        $this->assertNotSame([0, 0], $this->countRows(2));
    }

    public function testEmployeeReEvaluatedSinceTheLoadIsSkipped(): void
    {
        // A write re-evaluates employee 1 after this run loaded its batch (ruling R): one second later
        $connection = $this->connection();
        $loader = new class () extends WfoInputLoader {
            public $afterLoad;

            public function load(array $empNumbers, string $today, ?string $from = null, ?string $to = null): array
            {
                $inputs = parent::load($empNumbers, $today, $from, $to);
                ($this->afterLoad)();
                return $inputs;
            }
        };
        $loader->afterLoad = fn () => $connection->insert('ohrm_wfo_day_result', [
            'emp_number' => 1,
            'date' => '2027-01-05',
            'expected' => 'SCHEDULED',
            'makeup_named' => 0,
            'status' => 'ATTENDED',
            'web_punch_only' => 0,
            'flag_no_approval' => 0,
            'is_final' => 1,
            'evaluated_at' => '2027-01-12 18:00:01',
        ]);
        $service = $this->getMockBuilder(EvaluationService::class)->onlyMethods(['getWfoInputLoader'])->getMock();
        $service->method('getWfoInputLoader')->willReturn($loader);

        $this->assertSame(1, $service->evaluate([1, 2]));

        $this->assertSame([1, 0], $this->countRows(1));
        $this->assertSame('ATTENDED', $this->day(1, '2027-01-05')['status']);
        $this->assertNotSame([0, 0], $this->countRows(2));
    }

    public function testFailedBatchLoadDoesNotStopTheRun(): void
    {
        $loader = new class () extends WfoInputLoader {
            public function load(array $empNumbers, string $today, ?string $from = null, ?string $to = null): array
            {
                if (in_array(2, $empNumbers, true)) {
                    throw new RuntimeException('load failed');
                }
                return parent::load($empNumbers, $today, $from, $to);
            }
        };
        $service = $this->getMockBuilder(EvaluationService::class)->onlyMethods(['getWfoInputLoader'])->getMock();
        $service->method('getWfoInputLoader')->willReturn($loader);
        $service->setBatchSize(1);

        $this->assertSame(2, $service->evaluate([1, 2, 3]));

        $this->assertNotSame([0, 0], $this->countRows(1));
        $this->assertSame([0, 0], $this->countRows(2));
        $this->assertNotSame([0, 0], $this->countRows(3));
    }

    public function testRowsOfTheSameSecondAreReplaced(): void
    {
        // a second write in the same second as the first must not be skipped
        $service = new EvaluationService();
        $service->evaluate([1]);
        $this->connection()->executeStatement("UPDATE ohrm_wfo_day_result SET status = 'X' WHERE emp_number = 1");

        $this->assertSame(1, $service->evaluate([1]));
        $this->assertSame('MADE_UP', $this->day(1, '2027-01-05')['status']);
    }

    public function testOneFailureDoesNotStopTheRun(): void
    {
        (new EvaluationService())->evaluate([1, 2, 3]);
        $this->connection()->executeStatement(
            "UPDATE ohrm_wfo_day_result SET evaluated_at = '2027-01-01 00:00:00' WHERE emp_number = 2"
        );
        $before = $this->connection()->fetchAllAssociative(
            'SELECT * FROM ohrm_wfo_day_result WHERE emp_number = 2 ORDER BY date'
        );
        $this->connection()->executeStatement('DELETE FROM ohrm_wfo_day_result WHERE emp_number IN (1, 3)');
        $this->connection()->executeStatement('DELETE FROM ohrm_wfo_period_result WHERE emp_number IN (1, 3)');

        // employee 2's rows are replaced, then the store fails: the transaction rolls back
        $dao = new class () extends WfoResultDao {
            public function replaceResults(int $empNumber, array $dayRows, array $periodRows): void
            {
                parent::replaceResults($empNumber, $dayRows, $periodRows);
                if ($empNumber === 2) {
                    throw new RuntimeException('store failed');
                }
            }
        };
        $service = $this->getMockBuilder(EvaluationService::class)->onlyMethods(['getWfoResultDao'])->getMock();
        $service->method('getWfoResultDao')->willReturn($dao);

        $this->assertSame(2, $service->evaluate([1, 2, 3]));

        $this->assertSame([12, 2], $this->countRows(1));
        $this->assertNotSame([0, 0], $this->countRows(3));
        $this->assertEquals($before, $this->connection()->fetchAllAssociative(
            'SELECT * FROM ohrm_wfo_day_result WHERE emp_number = 2 ORDER BY date'
        ));
    }
}
