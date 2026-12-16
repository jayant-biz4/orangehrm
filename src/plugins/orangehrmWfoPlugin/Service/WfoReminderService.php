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

namespace OrangeHRM\Wfo\Service;

use DateTimeImmutable;
use DateTimeZone;
use OrangeHRM\Core\Traits\LoggerTrait;
use OrangeHRM\Core\Traits\ORM\EntityManagerHelperTrait;
use OrangeHRM\Entity\Employee;
use OrangeHRM\Wfo\Dao\WfoResultDao;
use OrangeHRM\Wfo\Mail\WfoMailer;
use OrangeHRM\Wfo\Traits\Service\WfoClockTrait;
use RuntimeException;
use Throwable;

/**
 * Fork patch (WFO)
 * Make-up reminders (FR-10.3, plan ruling 5), run by the nightly command after the evaluation: one email per
 * final MISSED_OPEN miss whose window ends within REMINDER_DAYS days (today included), once per miss
 * (ohrm_wfo_reminder, recorded in the same transaction as the queued email). Nothing is sent or recorded while
 * mail isn't configured or the employee has no work email, so a later run still reminds.
 */
class WfoReminderService
{
    use EntityManagerHelperTrait;
    use LoggerTrait;
    use WfoClockTrait;

    public const REMINDER_DAYS = 3;

    private ?WfoResultDao $wfoResultDao = null;
    private ?WfoMailer $wfoMailer = null;

    public function getWfoResultDao(): WfoResultDao
    {
        return $this->wfoResultDao ??= new WfoResultDao();
    }

    public function getWfoMailer(): WfoMailer
    {
        return $this->wfoMailer ??= new WfoMailer();
    }

    /**
     * @return int reminders queued
     */
    public function sendReminders(): int
    {
        if (!$this->getWfoMailer()->isConfigured()) {
            return 0;
        }
        $today = $this->getWfoClock()->today();
        $misses = $this->getWfoResultDao()->getMissesDueForReminder(
            $today->format('Y-m-d'),
            $today->modify('+' . self::REMINDER_DAYS . ' days')->format('Y-m-d')
        );
        $sentAt = $this->getWfoClock()->nowUtc()->format('Y-m-d H:i:s');
        $timezone = new DateTimeZone(WfoClock::TIMEZONE);
        $count = 0;
        foreach ($misses as $index => $miss) {
            if (!$this->getEntityManager()->isOpen()) {
                // a failed flush closed it: nothing more can be queued in this run
                $this->getLogger()->error('WFO make-up reminders stopped: the EntityManager is closed', [
                    'queued' => $count,
                    'skipped' => count($misses) - $index,
                ]);
                throw new RuntimeException('The EntityManager is closed');
            }
            $employee = $this->getEntityManager()->find(Employee::class, $miss['emp_number']);
            if ((string)$employee?->getWorkEmail() === '') {
                // nothing to send; not recorded, so a work email added later still gets the reminder
                continue;
            }
            $windowEnd = new DateTimeImmutable($miss['window_end'], $timezone);
            if ($this->remind($employee, $miss, $sentAt, $windowEnd, (int)$today->diff($windowEnd)->days)) {
                $count++;
            }
        }
        return $count;
    }

    /**
     * Records the reminder and queues it in one transaction: a reminder that could not be queued is rolled back, so
     * the next run tries again (at least once), and one already recorded is skipped (at most once)
     * @param array{emp_number: int, date: string, window_end: string} $miss
     */
    private function remind(
        Employee $employee,
        array $miss,
        string $sentAt,
        DateTimeImmutable $windowEnd,
        int $daysLeft
    ): bool {
        $this->beginTransaction();
        try {
            $queued = $this->getWfoResultDao()->addReminder($miss['emp_number'], $miss['date'], $sentAt)
                && $this->getWfoMailer()->queueMakeupReminder(
                    $employee,
                    new DateTimeImmutable($miss['date'], $windowEnd->getTimezone()),
                    $windowEnd,
                    $daysLeft
                );
            if ($queued) {
                $this->commitTransaction();
                return true;
            }
            $this->rollBack();
        } catch (Throwable $e) {
            $this->rollBack();
            $this->getLogger()->warning('WFO make-up reminder failed', [
                'empNumber' => $miss['emp_number'],
                'date' => $miss['date'],
                'error' => $e->getMessage(),
            ]);
        }
        return false;
    }

    /**
     * Also forgets entities the failed attempt may have left managed (a queued mail whose row is rolled back)
     */
    private function rollBack(): void
    {
        $this->rollBackTransaction();
        $this->getEntityManager()->clear();
    }
}
