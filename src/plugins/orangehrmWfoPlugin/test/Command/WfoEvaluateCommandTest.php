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

namespace OrangeHRM\Tests\Wfo\Command;

use OrangeHRM\Core\Service\EmailQueueService;
use OrangeHRM\Tests\Util\KernelTestCase;
use OrangeHRM\Tests\Wfo\Service\EvaluationServiceTest;
use OrangeHRM\Wfo\Command\WfoEvaluateCommand;
use OrangeHRM\Wfo\Service\WfoReminderService;
use RuntimeException;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * @group Wfo
 * @group Command
 */
class WfoEvaluateCommandTest extends KernelTestCase
{
    protected function setUp(): void
    {
        EvaluationServiceTest::populate($this->getEntityManager()->getConnection());
        EvaluationServiceTest::mockNow($this, EvaluationServiceTest::NOW_UTC);
    }

    protected function tearDown(): void
    {
        $this->setWfoModuleStatus(0);
        EvaluationServiceTest::cleanUp($this->getEntityManager()->getConnection());
        parent::tearDown();
    }

    private function setWfoModuleStatus(int $status): void
    {
        $this->getEntityManager()->getConnection()
            ->executeStatement("UPDATE ohrm_module SET status = :status WHERE name = 'wfo'", ['status' => $status]);
    }

    private function countDayRows(): int
    {
        return (int)$this->getEntityManager()->getConnection()->fetchOne('SELECT COUNT(*) FROM ohrm_wfo_day_result');
    }

    public function testName(): void
    {
        $this->assertSame('orangehrm:wfo:evaluate', (new WfoEvaluateCommand())->getCommandName());
    }

    /**
     * A command whose reminders and queue flush must run $times times, reminders first
     */
    private function commandExpectingMail(int $times, array &$calls = []): WfoEvaluateCommand
    {
        $reminderService = $this->getMockBuilder(WfoReminderService::class)->onlyMethods(['sendReminders'])->getMock();
        $reminderService->expects($this->exactly($times))->method('sendReminders')
            ->willReturnCallback(function () use (&$calls) {
                $calls[] = 'reminders';
                return 0;
            });
        $queueService = $this->getMockBuilder(EmailQueueService::class)->onlyMethods(['sendAllPendingMails'])->getMock();
        $queueService->expects($this->exactly($times))->method('sendAllPendingMails')
            ->willReturnCallback(function () use (&$calls) {
                $calls[] = 'send';
            });
        $command = new WfoEvaluateCommand();
        $command->setWfoReminderService($reminderService);
        $command->setEmailQueueService($queueService);
        return $command;
    }

    public function testModuleOffDoesNothing(): void
    {
        $this->setWfoModuleStatus(0);
        $tester = new CommandTester($this->commandExpectingMail(0));

        $this->assertSame(0, $tester->execute([]));
        $this->assertStringContainsString('WFO module is off', $tester->getDisplay());
        $this->assertSame(0, $this->countDayRows());
    }

    public function testEvaluatesEveryEmployeeWithAnAssignment(): void
    {
        $this->setWfoModuleStatus(1);
        $tester = new CommandTester(new WfoEvaluateCommand());

        $this->assertSame(0, $tester->execute([]));
        $this->assertStringContainsString('Evaluated 5 employee(s)', $tester->getDisplay());
        $this->assertSame(
            [1, 2, 3, 4, 5],
            array_map('intval', $this->getEntityManager()->getConnection()->fetchFirstColumn(
                'SELECT DISTINCT emp_number FROM ohrm_wfo_period_result ORDER BY emp_number'
            ))
        );
    }

    public function testNightlyRunSendsRemindersThenItsQueue(): void
    {
        $this->setWfoModuleStatus(1);
        $calls = [];
        $tester = new CommandTester($this->commandExpectingMail(1, $calls));

        $this->assertSame(0, $tester->execute([]));
        $this->assertSame(['reminders', 'send'], $calls);
    }

    public function testQueueIsSentEvenWhenRemindersFail(): void
    {
        $this->setWfoModuleStatus(1);
        $reminderService = $this->getMockBuilder(WfoReminderService::class)->onlyMethods(['sendReminders'])->getMock();
        $reminderService->expects($this->once())->method('sendReminders')
            ->willThrowException(new RuntimeException('database gone'));
        $queueService = $this->getMockBuilder(EmailQueueService::class)->onlyMethods(['sendAllPendingMails'])->getMock();
        $queueService->expects($this->once())->method('sendAllPendingMails');
        $command = new WfoEvaluateCommand();
        $command->setWfoReminderService($reminderService);
        $command->setEmailQueueService($queueService);
        $tester = new CommandTester($command);

        $this->assertSame(0, $tester->execute([]));
        $this->assertStringContainsString('Make-up reminders failed: database gone', $tester->getDisplay());
    }

    public function testOneEmployee(): void
    {
        $this->setWfoModuleStatus(1);
        $tester = new CommandTester(new WfoEvaluateCommand());

        $this->assertSame(0, $tester->execute(['--emp' => '1']));
        $this->assertStringContainsString('Evaluated 1 employee(s)', $tester->getDisplay());
        $this->assertSame(
            ['1'],
            array_map('strval', $this->getEntityManager()->getConnection()->fetchFirstColumn(
                'SELECT DISTINCT emp_number FROM ohrm_wfo_day_result'
            ))
        );
    }
}
