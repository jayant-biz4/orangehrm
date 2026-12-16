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
use OrangeHRM\Core\Traits\ORM\EntityManagerHelperTrait;
use OrangeHRM\Entity\Employee;
use OrangeHRM\Wfo\Dao\WfoResultDao;
use OrangeHRM\Wfo\Mail\WfoMailer;
use OrangeHRM\Wfo\Traits\Service\WfoClockTrait;

/**
 * Fork patch (WFO)
 * Make-up reminders (FR-10.3, plan ruling 5), run by the nightly command after the evaluation: one email per
 * final MISSED_OPEN miss whose window ends within REMINDER_DAYS days (today included), once per miss
 * (ohrm_wfo_reminder). Nothing is sent or recorded while mail isn't configured, so a later run still reminds.
 */
class WfoReminderService
{
    use EntityManagerHelperTrait;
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
        $count = 0;
        foreach ($misses as $miss) {
            // recorded first: a reminder is never sent twice, even when queueing it fails (that is logged)
            if (!$this->getWfoResultDao()->addReminder($miss['emp_number'], $miss['date'], $sentAt)) {
                continue;
            }
            $windowEnd = new DateTimeImmutable($miss['window_end']);
            $this->getWfoMailer()->queueMakeupReminder(
                $this->getReference(Employee::class, $miss['emp_number']),
                new DateTimeImmutable($miss['date']),
                $windowEnd,
                (int)$today->diff($windowEnd)->days
            );
            $count++;
        }
        return $count;
    }
}
