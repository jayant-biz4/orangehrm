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

namespace OrangeHRM\Wfo\Mail;

use DateTimeInterface;
use OrangeHRM\Core\Service\EmailService;
use OrangeHRM\Core\Traits\LoggerTrait;
use OrangeHRM\Core\Traits\ORM\EntityManagerHelperTrait;
use OrangeHRM\Entity\Employee;
use OrangeHRM\Entity\WfoException;
use OrangeHRM\Entity\WfoHometownRequest;
use Throwable;

/**
 * Fork patch (WFO)
 * Queues the WFO emails (plan ruling 5) through EmailService, which does nothing when mail isn't configured.
 * Call it after the write has committed: a failure to queue is logged, never thrown, so the write stands. Each
 * queue* method returns whether the email was queued (false when mail isn't configured or queueing failed).
 */
class WfoMailer
{
    use EntityManagerHelperTrait;
    use LoggerTrait;

    public const EXCEPTION_SUBMITTED = 'wfo.exception.submitted';
    public const EXCEPTION_DECIDED = 'wfo.exception.decided';
    public const MAKEUP_REMINDER = 'wfo.makeup.reminder';
    public const HOMETOWN_SUBMITTED = 'wfo.hometown.submitted';
    public const HOMETOWN_DECIDED = 'wfo.hometown.decided';
    public const HOMETOWN_SENT_BACK = 'wfo.hometown.sent_back';
    public const HOMETOWN_RESUBMITTED = 'wfo.hometown.resubmitted';
    public const HOMETOWN_EMPLOYEE_CANCELLED = 'wfo.hometown.employee_cancelled';
    public const HOMETOWN_MANAGER = 'wfo.hometown.manager';

    private ?EmailService $emailService = null;

    public function getEmailService(): EmailService
    {
        return $this->emailService ??= new EmailService();
    }

    public function isConfigured(): bool
    {
        try {
            return $this->getEmailService()->isConfigSet();
        } catch (Throwable $e) {
            $this->logFailure('configuration', $e);
            return false;
        }
    }

    /**
     * FR-10.1: to WFO HR, without the person who acted
     */
    public function queueExceptionSubmitted(WfoException $exception, ?int $performerEmpNumber): bool
    {
        return $this->queue(self::EXCEPTION_SUBMITTED, WfoMailProcessor::RECIPIENT_HR, fn () => new WfoMailEvent(
            $exception->getEmployee(),
            $exception->getDate(),
            $this->findEmployee($performerEmpNumber),
            [
                'category' => $exception->getCategory(),
                'reason' => $exception->getReason(),
                'status' => $exception->getStatus(),
                'makeupDate' => $exception->getMakeupDate(),
                'raisedByHr' => $exception->isRaisedByHr(),
            ]
        ));
    }

    /**
     * FR-10.2: to the employee, when HR approves, rejects or cancels
     */
    public function queueExceptionDecided(WfoException $exception, ?int $performerEmpNumber): bool
    {
        return $this->queue(self::EXCEPTION_DECIDED, WfoMailProcessor::RECIPIENT_EMPLOYEE, fn () => new WfoMailEvent(
            $exception->getEmployee(),
            $exception->getDate(),
            $this->findEmployee($performerEmpNumber),
            [
                'status' => $exception->getStatus(),
                'comment' => $exception->getStatus() === WfoException::STATUS_CANCELLED
                    ? $exception->getCancelReason()
                    : $exception->getDecisionComment(),
                'makeupDate' => $exception->getMakeupDate(),
            ]
        ));
    }

    /**
     * FR-10.3: to the employee, for a final miss not made up with $daysLeft days left in its window
     */
    public function queueMakeupReminder(
        Employee $employee,
        DateTimeInterface $missDate,
        DateTimeInterface $windowEnd,
        int $daysLeft
    ): bool {
        return $this->queue(self::MAKEUP_REMINDER, WfoMailProcessor::RECIPIENT_EMPLOYEE, fn () => new WfoMailEvent(
            $employee,
            $missDate,
            null,
            ['windowEnd' => $windowEnd, 'daysLeft' => $daysLeft]
        ));
    }

    /**
     * FR-10.1: to WFO HR when an employee applies for a home-town period
     */
    public function queueHometownSubmitted(WfoHometownRequest $request, ?int $performerEmpNumber): bool
    {
        return $this->queue(self::HOMETOWN_SUBMITTED, WfoMailProcessor::RECIPIENT_HR, fn () => new WfoMailEvent(
            $request->getEmployee(),
            $request->getFromDate(),
            $this->findEmployee($performerEmpNumber),
            $this->getHometownDetails($request)
        ));
    }

    /**
     * FR-10.2: to the employee when HR records, approves, rejects, ends or cancels their home-town period; an
     * approval lists the exceptions it cancelled and the make-up dates it released (one email)
     * @param string[] $cancelledDates Y-m-d
     * @param string[] $releasedDates Y-m-d
     * @param string|null $comment of this action only (the stored decision comment may be an older one)
     */
    public function queueHometownDecided(
        WfoHometownRequest $request,
        ?int $performerEmpNumber,
        array $cancelledDates = [],
        array $releasedDates = [],
        ?string $comment = null
    ): bool {
        return $this->queue(self::HOMETOWN_DECIDED, WfoMailProcessor::RECIPIENT_EMPLOYEE, fn () => new WfoMailEvent(
            $request->getEmployee(),
            $request->getFromDate(),
            $this->findEmployee($performerEmpNumber),
            $this->getHometownDetails($request) + [
                'comment' => $comment,
                'cancelledDates' => $cancelledDates,
                'releasedDates' => $releasedDates,
            ]
        ));
    }

    /**
     * To the employee when WFO HR sends their home-town request back with a note
     */
    public function queueHometownSentBack(WfoHometownRequest $request, ?int $performerEmpNumber, string $note): bool
    {
        return $this->queue(self::HOMETOWN_SENT_BACK, WfoMailProcessor::RECIPIENT_EMPLOYEE, fn () => new WfoMailEvent(
            $request->getEmployee(),
            $request->getFromDate(),
            $this->findEmployee($performerEmpNumber),
            $this->getHometownDetails($request) + ['note' => $note]
        ));
    }

    /**
     * To WFO HR when the employee answers a sent-back home-town request
     */
    public function queueHometownResubmitted(WfoHometownRequest $request, ?int $performerEmpNumber, string $reply): bool
    {
        return $this->queue(self::HOMETOWN_RESUBMITTED, WfoMailProcessor::RECIPIENT_HR, fn () => new WfoMailEvent(
            $request->getEmployee(),
            $request->getFromDate(),
            $this->findEmployee($performerEmpNumber),
            $this->getHometownDetails($request) + ['reply' => $reply]
        ));
    }

    /**
     * To WFO HR when the employee cancels their home-town request
     */
    public function queueHometownCancelledByEmployee(WfoHometownRequest $request, ?int $performerEmpNumber): bool
    {
        return $this->queue(
            self::HOMETOWN_EMPLOYEE_CANCELLED,
            WfoMailProcessor::RECIPIENT_HR,
            fn () => new WfoMailEvent(
                $request->getEmployee(),
                $request->getFromDate(),
                $this->findEmployee($performerEmpNumber),
                $this->getHometownDetails($request)
            )
        );
    }

    /**
     * To the employee's managers (supervisors and DM) for $event: SUBMITTED, RECORDED, APPROVED, REJECTED, ENDED or CANCELLED
     */
    public function queueHometownManagers(WfoHometownRequest $request, ?int $performerEmpNumber, string $event): bool
    {
        return $this->queue(self::HOMETOWN_MANAGER, WfoMailProcessor::RECIPIENT_MANAGERS, fn () => new WfoMailEvent(
            $request->getEmployee(),
            $request->getFromDate(),
            $this->findEmployee($performerEmpNumber),
            $this->getHometownDetails($request) + ['event' => $event]
        ));
    }

    private function getHometownDetails(WfoHometownRequest $request): array
    {
        return [
            'status' => $request->getStatus(),
            'homeTown' => $request->getHomeTown(),
            'fromDate' => $request->getFromDate(),
            'toDate' => $request->getToDate(),
        ];
    }

    /**
     * @param callable(): WfoMailEvent $event built only when mail is configured
     */
    private function queue(string $emailName, string $recipientRole, callable $event): bool
    {
        try {
            if (!$this->getEmailService()->isConfigSet()) {
                return false;
            }
            $this->getEmailService()->queueEmailNotifications($emailName, [$recipientRole], '', $event());
            return true;
        } catch (Throwable $e) {
            $this->logFailure($emailName, $e);
            return false;
        }
    }

    private function findEmployee(?int $empNumber): ?Employee
    {
        return $empNumber === null ? null : $this->getEntityManager()->find(Employee::class, $empNumber);
    }

    private function logFailure(string $what, Throwable $e): void
    {
        $this->getLogger()->warning('WFO email could not be queued', ['email' => $what, 'error' => $e->getMessage()]);
    }
}
