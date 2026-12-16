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

use OrangeHRM\Entity\Mail;
use OrangeHRM\Entity\WfoReminder;
use OrangeHRM\Tests\Util\KernelTestCase;
use OrangeHRM\Tests\Util\TestDataService;
use OrangeHRM\Tests\Wfo\Command\WfoEvaluateCommandTest;
use OrangeHRM\Tests\Wfo\Mail\WfoExceptionMailTest;
use OrangeHRM\Wfo\Mail\WfoMailer;
use OrangeHRM\Wfo\Service\WfoReminderService;
use RuntimeException;

/**
 * Make-up reminders (FR-10.3, plan ruling 5). Fixture WfoEvaluation.yaml for the employees; the day rows are
 * written here. Today is Tue 2027-01-12 in India.
 * @group Wfo
 * @group Service
 */
class WfoReminderServiceTest extends KernelTestCase
{
    protected function setUp(): void
    {
        $connection = $this->getEntityManager()->getConnection();
        EvaluationServiceTest::populate($connection);
        TestDataService::truncateSpecificTables([WfoReminder::class, Mail::class]);
        foreach ([1 => 'asha@example.com', 2 => 'ben@example.com', 3 => 'cid@example.com', 4 => 'dev@example.com', 5 => 'esha@example.com'] as $emp => $email) {
            $connection->update('hs_hr_employee', ['emp_work_email' => $email], ['emp_number' => $emp]);
        }
        // [emp, date, status, final, window end]
        $rows = [
            [1, '2027-01-05', 'MISSED_OPEN', 1, '2027-01-15'], // 3 days left: reminded
            [2, '2027-01-05', 'MISSED_OPEN', 1, '2027-01-16'], // 4 days left
            [3, '2027-01-07', 'MISSED_OPEN', 0, '2027-01-13'], // not final yet
            [4, '2027-01-05', 'MADE_UP', 1, '2027-01-13'],     // made up
            [5, '2027-01-07', 'MISSED_OPEN', 1, '2027-01-12'], // last day today: reminded
            [5, '2026-12-29', 'MISSED_OPEN', 1, '2027-01-11'], // window over
        ];
        foreach ($rows as [$emp, $date, $status, $final, $windowEnd]) {
            $connection->insert('ohrm_wfo_day_result', [
                'emp_number' => $emp,
                'date' => $date,
                'expected' => 'SCHEDULED',
                'status' => $status,
                'is_final' => $final,
                'window_end' => $windowEnd,
                'evaluated_at' => '2027-01-12 18:00:00',
            ]);
        }
        WfoExceptionMailTest::configureMail($connection);
        EvaluationServiceTest::mockNow($this, ExceptionServiceTest::NOW_UTC);
        WfoExceptionMailTest::addMailServices();
    }

    protected function tearDown(): void
    {
        WfoEvaluateCommandTest::reopenEntityManager();
        $connection = $this->getEntityManager()->getConnection();
        EvaluationServiceTest::cleanUp($connection);
        WfoExceptionMailTest::unterminate($connection);
        WfoExceptionMailTest::unconfigureMail($connection);
        TestDataService::truncateSpecificTables([WfoReminder::class, Mail::class]);
        parent::tearDown();
    }

    private function reminders(): array
    {
        return $this->getEntityManager()->getConnection()->fetchAllNumeric(
            'SELECT emp_number, miss_date FROM ohrm_wfo_reminder ORDER BY emp_number, miss_date'
        );
    }

    public function testFinalOpenMissWithThreeOrFewerDaysLeftIsRemindedOnce(): void
    {
        $this->assertSame(2, (new WfoReminderService())->sendReminders());
        $this->assertSame(0, (new WfoReminderService())->sendReminders());

        $this->assertEquals([[1, '2027-01-05'], [5, '2027-01-07']], $this->reminders());
        $mails = WfoExceptionMailTest::queued($this);
        $this->assertSame([['asha@example.com'], ['esha@example.com']], array_column($mails, 'to'));
        $this->assertStringContainsString('5 Jan 2027', $mails[0]['body']);
        $this->assertStringContainsString('15 Jan 2027', $mails[0]['body']);
        $this->assertStringContainsString('(3 day(s) left)', $mails[0]['body']);
        $this->assertStringContainsString('(0 day(s) left)', $mails[1]['body']);
    }

    public function testFailedQueueIsRetriedOnTheNextRun(): void
    {
        $connection = $this->getEntityManager()->getConnection();
        $setProcessor = fn (string $class) => $connection->executeStatement(
            "UPDATE ohrm_email_processor SET class_name = ?
             WHERE email_id IN (SELECT id FROM ohrm_email WHERE name LIKE 'wfo.%')",
            [$class]
        );
        $setProcessor('OrangeHRM\\Wfo\\Mail\\Missing');
        try {
            $this->assertSame(0, (new WfoReminderService())->sendReminders());
            $this->assertSame([], $this->reminders());
            $this->assertSame([], WfoExceptionMailTest::queued($this));
        } finally {
            $setProcessor('OrangeHRM\\Wfo\\Mail\\WfoMailProcessor');
        }

        $this->assertSame(2, (new WfoReminderService())->sendReminders());
        $this->assertEquals([[1, '2027-01-05'], [5, '2027-01-07']], $this->reminders());
        $this->assertCount(2, WfoExceptionMailTest::queued($this));
    }

    public function testNoWorkEmailIsNeitherCountedNorRecorded(): void
    {
        $this->getEntityManager()->getConnection()
            ->update('hs_hr_employee', ['emp_work_email' => null], ['emp_number' => 1]);

        $this->assertSame(1, (new WfoReminderService())->sendReminders());

        $this->assertEquals([[5, '2027-01-07']], $this->reminders());
        $this->assertSame([['esha@example.com']], array_column(WfoExceptionMailTest::queued($this), 'to'));
    }

    public function testTerminatedEmployeeIsNotReminded(): void
    {
        WfoExceptionMailTest::terminate($this, 1);

        $this->assertSame(1, (new WfoReminderService())->sendReminders());

        $this->assertEquals([[5, '2027-01-07']], $this->reminders());
        $this->assertSame([['esha@example.com']], array_column(WfoExceptionMailTest::queued($this), 'to'));
    }

    public function testClosedEntityManagerStopsTheRun(): void
    {
        $mailer = $this->getMockBuilder(WfoMailer::class)->onlyMethods(['queueMakeupReminder'])->getMock();
        $mailer->expects($this->once())->method('queueMakeupReminder')->willReturnCallback(function () {
            // as a failed flush does
            $this->getEntityManager()->close();
            return false;
        });
        $service = $this->getMockBuilder(WfoReminderService::class)->onlyMethods(['getWfoMailer'])->getMock();
        $service->method('getWfoMailer')->willReturn($mailer);

        $this->expectException(RuntimeException::class);
        $service->sendReminders();
    }

    public function testNoMailConfiguredSendsAndRecordsNothing(): void
    {
        WfoExceptionMailTest::unconfigureMail($this->getEntityManager()->getConnection());

        $this->assertSame(0, (new WfoReminderService())->sendReminders());

        $this->assertSame([], $this->reminders());
        $this->assertSame([], WfoExceptionMailTest::queued($this));
    }
}
