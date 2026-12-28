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

namespace OrangeHRM\Wfo\Command;

use OrangeHRM\Core\Service\EmailQueueService;
use OrangeHRM\Core\Traits\LoggerTrait;
use OrangeHRM\Core\Traits\ORM\EntityManagerTrait;
use OrangeHRM\Framework\Console\Command;
use OrangeHRM\Wfo\Dao\WfoEmployeeSetupDao;
use OrangeHRM\Wfo\Service\WfoEmploymentGapService;
use OrangeHRM\Wfo\Service\WfoReminderService;
use OrangeHRM\Wfo\Traits\Service\EvaluationServiceTrait;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Fork patch (WFO): the nightly evaluation (technical spec §5.3), scheduled at 23:30 India time. The full run then
 * queues the make-up reminders and sends the email queue itself (FR-10.3, FR-10.5)
 */
class WfoEvaluateCommand extends Command
{
    use EntityManagerTrait;
    use EvaluationServiceTrait;
    use LoggerTrait;

    public const OPTION_EMP = 'emp';

    private ?WfoEmployeeSetupDao $wfoEmployeeSetupDao = null;

    private ?WfoEmploymentGapService $wfoEmploymentGapService = null;

    private ?WfoReminderService $wfoReminderService = null;

    private ?EmailQueueService $emailQueueService = null;

    public function getWfoReminderService(): WfoReminderService
    {
        return $this->wfoReminderService ??= new WfoReminderService();
    }

    public function setWfoReminderService(WfoReminderService $service): void
    {
        $this->wfoReminderService = $service;
    }

    public function getEmailQueueService(): EmailQueueService
    {
        return $this->emailQueueService ??= new EmailQueueService();
    }

    public function setEmailQueueService(EmailQueueService $service): void
    {
        $this->emailQueueService = $service;
    }

    public function getWfoEmploymentGapService(): WfoEmploymentGapService
    {
        return $this->wfoEmploymentGapService ??= new WfoEmploymentGapService();
    }

    public function setWfoEmploymentGapService(WfoEmploymentGapService $service): void
    {
        $this->wfoEmploymentGapService = $service;
    }

    public function getWfoEmployeeSetupDao(): WfoEmployeeSetupDao
    {
        return $this->wfoEmployeeSetupDao ??= new WfoEmployeeSetupDao();
    }

    /**
     * @inheritDoc
     */
    public function getCommandName(): string
    {
        return 'orangehrm:wfo:evaluate';
    }

    /**
     * @inheritDoc
     */
    protected function configure(): void
    {
        $this->setDescription('Evaluate WFO compliance of every employee with an assignment, or of one employee')
            ->addOption(self::OPTION_EMP, null, InputOption::VALUE_REQUIRED, 'Only this employee (emp_number)');
    }

    /**
     * @inheritDoc
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!$this->getWfoEmployeeSetupDao()->isWfoModuleEnabled()) {
            $this->getIO()->note('WFO module is off: nothing evaluated');
            return self::SUCCESS;
        }
        $emp = $input->getOption(self::OPTION_EMP);
        if ($emp !== null && !ctype_digit((string)$emp)) {
            $this->getIO()->error('--emp must be an employee number');
            return self::INVALID;
        }
        if ($emp === null) {
            // Safety net for the gaps first, so the evaluation below sees them
            $this->getWfoEmploymentGapService()->sync();
        }
        $count = $emp === null
            ? $this->getEvaluationService()->evaluateAll()
            : $this->getEvaluationService()->evaluate([(int)$emp]);
        $this->getIO()->success(sprintf('Evaluated %d employee(s)', $count));
        $failed = false;
        if ($emp === null) {
            try {
                $reminders = $this->getWfoReminderService()->sendReminders();
                $this->getIO()->note(sprintf('Queued %d make-up reminder(s)', $reminders));
            } catch (Throwable $e) {
                $failed = true;
                $this->getLogger()->error('WFO make-up reminders failed', ['error' => $e->getMessage()]);
                $this->getIO()->warning('Make-up reminders failed: ' . $e->getMessage());
            } finally {
                // FR-10.5: no web request follows a cron run, so nothing else would send the queue
                $failed = !$this->sendQueue() || $failed;
            }
        }
        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @return bool false when the queue could not be sent; the next run sends what is left
     */
    private function sendQueue(): bool
    {
        if (!$this->getEntityManager()->isOpen()) {
            $this->getLogger()->error('WFO: the EntityManager is closed, the email queue was not sent');
            $this->getIO()->warning('The EntityManager is closed: the email queue was not sent');
            return false;
        }
        try {
            $this->getEmailQueueService()->sendAllPendingMails();
            return true;
        } catch (Throwable $e) {
            $this->getLogger()->error('WFO: sending the email queue failed', ['error' => $e->getMessage()]);
            $this->getIO()->warning('Sending the email queue failed: ' . $e->getMessage());
            return false;
        }
    }
}
