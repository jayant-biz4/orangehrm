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

use Closure;
use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use InvalidArgumentException;
use OrangeHRM\Core\Api\V2\Exception\ForbiddenException;
use OrangeHRM\Core\Api\V2\Exception\InvalidParamException;
use OrangeHRM\Core\Api\V2\Exception\RecordNotFoundException;
use OrangeHRM\Core\Traits\Auth\AuthUserTrait;
use OrangeHRM\Core\Traits\ORM\EntityManagerHelperTrait;
use OrangeHRM\Entity\User;
use OrangeHRM\Entity\WfoDayResult;
use OrangeHRM\Entity\WfoException;
use OrangeHRM\Entity\WfoHistory;
use OrangeHRM\Entity\WorkWeek;
use OrangeHRM\Wfo\Dao\WfoEmployeeSetupDao;
use OrangeHRM\Wfo\Dao\WfoExceptionDao;
use OrangeHRM\Wfo\Dao\WfoHometownDao;
use OrangeHRM\Wfo\Dto\WfoExceptionSearchFilterParams;
use OrangeHRM\Wfo\Evaluation\DayResult;
use OrangeHRM\Wfo\Evaluation\EmployeeInputs;
use OrangeHRM\Wfo\Evaluation\EngineSupport;
use OrangeHRM\Wfo\Evaluation\WfoEngine;
use OrangeHRM\Wfo\Evaluation\WfoInputLoader;
use OrangeHRM\Wfo\Mail\WfoMailer;
use OrangeHRM\Wfo\Traits\Service\EvaluateAfterWriteTrait;
use OrangeHRM\Wfo\Traits\Service\WfoClockTrait;
use Throwable;

/**
 * Fork patch (WFO)
 * Exceptions (FR-7, plan rulings 1-3): an employee applies for one expected day, WfoHr approves it (make-up or
 * waived) or rejects it, or raises one on the employee's behalf. The employee cancels while pending; WfoHr
 * cancels an approved one, with a reason. Nobody decides, raises or cancels as HR on their own record (T-R25).
 * Which days are expected, and a miss's make-up window, come from the stored day rows up to today + 28; beyond
 * them, or before the employee was evaluated, from an in-memory evaluation of the employee (plan ruling A).
 * Each write is recorded (history entity `exception`) and, after it commits, evaluates the employee and queues
 * the emails (plan ruling 5): a new exception to WFO HR, an HR decision or cancel to the employee.
 * No exception, and no make-up date, inside an approved home-town period (FR-8); a home-town approval cancels the
 * exceptions it covers and releases the make-up dates inside it (cancelCovered(), releaseMakeup()).
 */
class ExceptionService
{
    use AuthUserTrait;
    use EntityManagerHelperTrait;
    use EvaluateAfterWriteTrait;
    use WfoClockTrait;

    public const HISTORY_ENTITY = 'exception';
    public const TEXT_MAX_LENGTH = 1000;
    public const DEFAULT_BACKDATE_DAYS = 7;
    public const DECISIONS = [
        WfoException::STATUS_APPROVED_MAKEUP,
        WfoException::STATUS_APPROVED_WAIVED,
        WfoException::STATUS_REJECTED,
    ];

    public const OWN_ONLY_MESSAGE = 'You can only apply for an exception for yourself';
    public const EXEMPT_MESSAGE = 'Exempt employees can not apply for exceptions';
    public const NOT_EXPECTED_MESSAGE = 'The date is not an expected office day';
    public const TOO_OLD_MESSAGE = 'The date can be at most %d days in the past';
    public const REASON_MESSAGE = 'The reason is required (at most 1000 characters)';
    public const CATEGORY_MESSAGE = 'The category must be PERSONAL, ILLNESS, OFFICIAL or OTHER';
    public const ACTIVE_EXISTS_MESSAGE = 'There is already an active exception for this date';
    public const MAKEUP_AFTER_MESSAGE = 'The make-up date must be after the date';
    public const MAKEUP_NOT_WORK_DAY_MESSAGE = 'The make-up date must be a work day';
    public const MAKEUP_EXPECTED_MESSAGE = 'The make-up date is already an expected office day';
    public const MAKEUP_HOLIDAY_MESSAGE = 'The make-up date is a holiday';
    public const MAKEUP_LEAVE_MESSAGE = 'The make-up date is a full-day leave day';
    public const MAKEUP_WINDOW_MESSAGE = 'The make-up date must be inside the make-up window (until %s)';
    public const MAKEUP_NO_WINDOW_MESSAGE = 'The date has no make-up window';
    public const MAKEUP_TAKEN_MESSAGE = 'The make-up date is already named in another exception';
    public const MAKEUP_ONLY_MESSAGE = 'A make-up date can only be set when approving as make-up';
    public const DECISION_MESSAGE = 'The decision must be APPROVED_MAKEUP, APPROVED_WAIVED or REJECTED';
    public const COMMENT_MESSAGE = 'The comment can have at most 1000 characters';
    public const REJECT_COMMENT_MESSAGE = 'A comment is required to reject';
    public const CANCEL_REASON_MESSAGE = 'A reason is required to cancel an approved exception';
    public const CANCEL_REASON_LENGTH_MESSAGE = 'The cancel reason can have at most 1000 characters';
    public const MAKEUP_BEFORE_PAST_MESSAGE = 'A make-up date before the date must be after today';
    public const TRANSITION_MESSAGE = 'The exception can not be changed in its current status';
    public const NOT_PENDING_MESSAGE = 'Only a pending exception can be changed.';
    public const RAISED_BY_HR_MESSAGE = 'This exception was raised by WFO HR and can\'t be changed.';
    public const IN_HOMETOWN_MESSAGE = 'The date is inside an approved home-town period';
    public const MAKEUP_IN_HOMETOWN_MESSAGE = 'The make-up date is inside an approved home-town period';

    private ?WfoExceptionDao $wfoExceptionDao = null;
    private ?WfoEmployeeSetupDao $wfoEmployeeSetupDao = null;
    private ?WfoHistoryService $wfoHistoryService = null;
    private ?WfoEmployeeLock $wfoEmployeeLock = null;
    private ?WfoSettingsService $wfoSettingsService = null;
    private ?WfoInputLoader $wfoInputLoader = null;
    private ?WfoEngine $wfoEngine = null;
    private ?WfoMailer $wfoMailer = null;
    private ?WfoHometownDao $wfoHometownDao = null;

    /**
     * In-memory evaluations of this request, by "empNumber|asOf|today"
     * @var array<string, array<string, DayResult>>
     */
    private array $evaluated = [];

    public function getWfoExceptionDao(): WfoExceptionDao
    {
        return $this->wfoExceptionDao ??= new WfoExceptionDao();
    }

    public function getWfoEmployeeSetupDao(): WfoEmployeeSetupDao
    {
        return $this->wfoEmployeeSetupDao ??= new WfoEmployeeSetupDao();
    }

    public function getWfoHistoryService(): WfoHistoryService
    {
        return $this->wfoHistoryService ??= new WfoHistoryService();
    }

    public function getWfoEmployeeLock(): WfoEmployeeLock
    {
        return $this->wfoEmployeeLock ??= new WfoEmployeeLock();
    }

    public function getWfoSettingsService(): WfoSettingsService
    {
        return $this->wfoSettingsService ??= new WfoSettingsService();
    }

    public function getWfoInputLoader(): WfoInputLoader
    {
        return $this->wfoInputLoader ??= new WfoInputLoader();
    }

    public function getWfoEngine(): WfoEngine
    {
        return $this->wfoEngine ??= new WfoEngine();
    }

    public function getWfoMailer(): WfoMailer
    {
        return $this->wfoMailer ??= new WfoMailer();
    }

    public function getWfoHometownDao(): WfoHometownDao
    {
        return $this->wfoHometownDao ??= new WfoHometownDao();
    }

    /**
     * The logged-in user's employee, for /my/* (T-R48: none → 403)
     * @throws ForbiddenException
     */
    public function getAuthEmpNumber(): int
    {
        return $this->getAuthUser()->getEmpNumber() ?? throw new ForbiddenException();
    }

    /**
     * T-R26: looked up by (id, the logged-in employee); someone else's is not found
     * @throws ForbiddenException|RecordNotFoundException
     */
    public function getOwnException(int $id): WfoException
    {
        $empNumber = $this->getAuthEmpNumber();
        $exception = $this->getWfoExceptionDao()->getExceptionById($id);
        if ($exception === null || $exception->getEmployee()->getEmpNumber() !== $empNumber) {
            throw new RecordNotFoundException();
        }
        return $exception;
    }

    /**
     * @throws RecordNotFoundException
     */
    public function getException(int $id): WfoException
    {
        return $this->getWfoExceptionDao()->getExceptionById($id) ?? throw new RecordNotFoundException();
    }

    /**
     * T-R25: WfoHr does not act on their own record
     * @throws ForbiddenException
     */
    public function assertNotOwnRecord(WfoException $exception): void
    {
        if ($this->getAuthUser()->getEmpNumber() === $exception->getEmployee()->getEmpNumber()) {
            throw new ForbiddenException(AssignmentService::SELF_CHANGE_MESSAGE);
        }
    }

    /**
     * @return WfoException[]
     */
    public function getExceptions(WfoExceptionSearchFilterParams $filterParams): array
    {
        return $this->getWfoExceptionDao()->getExceptions($filterParams);
    }

    public function getExceptionCount(WfoExceptionSearchFilterParams $filterParams): int
    {
        return $this->getWfoExceptionDao()->getExceptionCount($filterParams);
    }

    /**
     * Exempt today: the current assignment has no policy (FR-7.3)
     */
    public function isExempt(int $empNumber): bool
    {
        $current = $this->getWfoEmployeeSetupDao()->getAssignmentOn($empNumber, $this->getWfoClock()->today());
        return $current !== null && $current->getPolicy() === null;
    }

    /**
     * The dates the employee can apply for, for the page's date picker: stored expected (scheduled) days from
     * today − the backdate days to the end of the stored range, without an active exception. Days without a
     * stored row yet (before the first evaluation) are not offered
     * @return string[] Y-m-d, oldest first
     */
    public function getApplicableDates(int $empNumber): array
    {
        $today = $this->getWfoClock()->today();
        $backdateDays = $this->getBackdateDays();
        return $this->getWfoExceptionDao()->getExpectedDatesWithoutActiveException(
            $empNumber,
            $today->modify("-$backdateDays days")->format('Y-m-d'),
            $today->modify('+' . WfoInputLoader::DAYS_AHEAD . ' days')->format('Y-m-d')
        );
    }

    /**
     * @param array{date: DateTimeInterface, category: string, reason: string, makeupDate?: ?DateTimeInterface} $data
     * @param bool $byHr raised by WfoHr on the employee's behalf (FR-7.7); else the employee applies for themselves
     * @throws ForbiddenException|InvalidParamException
     */
    public function apply(int $empNumber, array $data, bool $byHr): WfoException
    {
        $create = $this->prepareCreate($empNumber, $data, $byHr);
        $exception = $this->getWfoEmployeeLock()->run($empNumber, $create);
        $this->evaluateAfterWrite([$empNumber]);
        $this->getWfoMailer()->queueExceptionSubmitted($exception, $this->getAuthUser()->getEmpNumber());
        return $exception;
    }

    /**
     * WfoHr raises an exception on the employee's behalf (FR-7.7) and, optionally, decides it in the same request:
     * one employee lock and one transaction, so a refused decision leaves nothing behind
     * @param array{date: DateTimeInterface, category: string, reason: string, makeupDate?: ?DateTimeInterface} $data
     * @param string|null $decision one of DECISIONS, or null to leave it pending
     * @param DateTimeInterface|null $makeupDate a make-up date named with the decision (as in decide())
     * @throws ForbiddenException|InvalidParamException
     */
    public function raise(
        int $empNumber,
        array $data,
        ?string $decision,
        ?string $comment,
        ?DateTimeInterface $makeupDate
    ): WfoException {
        $create = $this->prepareCreate($empNumber, $data, true);
        $decide = $decision === null ? null : $this->prepareDecision($empNumber, $decision, $comment, $makeupDate);
        $exception = null;
        try {
            $exception = $this->getWfoEmployeeLock()->run($empNumber, function () use ($create, $decide, &$exception) {
                $exception = $create();
                if ($decide !== null) {
                    $decide($exception);
                }
                return $exception;
            });
        } catch (Throwable $e) {
            // rolled back: the new row was never stored
            if ($exception !== null) {
                $this->getEntityManager()->detach($exception);
            }
            throw $e;
        }
        $this->evaluateAfterWrite([$empNumber]);
        $performer = $this->getAuthUser()->getEmpNumber();
        $this->getWfoMailer()->queueExceptionSubmitted($exception, $performer);
        if ($decision !== null) {
            $this->getWfoMailer()->queueExceptionDecided($exception, $performer);
        }
        return $exception;
    }

    /**
     * Checks everything that needs no lock, and returns the insert to run under the employee lock
     * @throws ForbiddenException|InvalidParamException
     */
    private function prepareCreate(int $empNumber, array $data, bool $byHr): Closure
    {
        $own = $this->getAuthUser()->getEmpNumber() === $empNumber;
        if ($byHr && $own) {
            throw new ForbiddenException(AssignmentService::SELF_CHANGE_MESSAGE);
        }
        if (!$byHr && !$own) {
            throw new ForbiddenException(self::OWN_ONLY_MESSAGE);
        }
        $employee = $this->getWfoEmployeeSetupDao()->getEmployee($empNumber);
        if ($employee === null) {
            throw $this->invalidParam('empNumber', 'No such employee');
        }
        $today = $this->getWfoClock()->today();
        // WfoHr may raise one for a past FIXED day of an employee who is Exempt today: that day's rules decide
        if (!$byHr && $this->isExempt($empNumber)) {
            throw new ForbiddenException(self::EXEMPT_MESSAGE);
        }

        $reason = trim((string)($data['reason'] ?? ''));
        if ($reason === '' || mb_strlen($reason) > self::TEXT_MAX_LENGTH) {
            throw $this->invalidParam('reason', self::REASON_MESSAGE);
        }
        $category = (string)($data['category'] ?? '');
        if (!in_array($category, WfoException::CATEGORIES, true)) {
            throw $this->invalidParam('category', self::CATEGORY_MESSAGE);
        }
        $date = new DateTime($data['date']->format('Y-m-d'));
        $backdateDays = $this->getBackdateDays();
        if ($date->format('Y-m-d') < $today->modify("-$backdateDays days")->format('Y-m-d')) {
            throw $this->invalidParam('date', sprintf(self::TOO_OLD_MESSAGE, $backdateDays));
        }
        if (!$this->isExpectedDay($empNumber, $date->format('Y-m-d'))) {
            throw $this->invalidParam('date', self::NOT_EXPECTED_MESSAGE);
        }
        $makeupDate = isset($data['makeupDate']) ? new DateTime($data['makeupDate']->format('Y-m-d')) : null;

        return function () use ($employee, $empNumber, $date, $category, $reason, $makeupDate, $byHr): WfoException {
            $dao = $this->getWfoExceptionDao();
            if ($dao->hasActiveExceptionOn($empNumber, $date)) {
                throw $this->invalidParam('date', self::ACTIVE_EXISTS_MESSAGE);
            }
            if ($this->isInApprovedHometown($empNumber, $date->format('Y-m-d'))) {
                throw $this->invalidParam('date', self::IN_HOMETOWN_MESSAGE);
            }
            if ($makeupDate !== null) {
                $this->validateMakeupDate($empNumber, $date, $makeupDate, null);
            }
            $exception = new WfoException();
            $exception->setEmployee($employee);
            $exception->setDate($date);
            $exception->setCategory($category);
            $exception->setReason($reason);
            $exception->setMakeupDate($makeupDate);
            $exception->setStatus(WfoException::STATUS_PENDING);
            $exception->setRaisedByHr($byHr);
            $exception->setCreatedAt($this->getWfoClock()->nowUtc());
            $exception->setCreatedBy($this->getUserReference());
            $dao->saveException($exception);
            $this->record($exception, WfoHistory::ACTION_CREATE, null);
            return $exception;
        };
    }

    /**
     * WfoHr approves a pending exception as make-up (optionally naming a new make-up date, FR-7.6) or waived, or
     * rejects it (a comment is required)
     * @throws ForbiddenException|InvalidParamException|RecordNotFoundException
     */
    public function decide(int $id, string $decision, ?string $comment, ?DateTimeInterface $makeupDate): WfoException
    {
        $exception = $this->getWfoExceptionDao()->getExceptionById($id) ?? throw new RecordNotFoundException();
        $empNumber = $exception->getEmployee()->getEmpNumber();
        if ($this->getAuthUser()->getEmpNumber() === $empNumber) {
            throw new ForbiddenException(AssignmentService::SELF_CHANGE_MESSAGE);
        }
        $decide = $this->prepareDecision($empNumber, $decision, $comment, $makeupDate);
        $this->getWfoEmployeeLock()->run($empNumber, function () use ($exception, $decide) {
            $this->getEntityManager()->refresh($exception);
            $decide($exception);
        });
        $this->evaluateAfterWrite([$empNumber]);
        $this->getWfoMailer()->queueExceptionDecided($exception, $this->getAuthUser()->getEmpNumber());
        return $exception;
    }

    /**
     * Checks the decision's own parameters, and returns the change to run under the employee lock
     * @throws InvalidParamException
     */
    private function prepareDecision(
        int $empNumber,
        string $decision,
        ?string $comment,
        ?DateTimeInterface $makeupDate
    ): Closure {
        if (!in_array($decision, self::DECISIONS, true)) {
            throw $this->invalidParam('decision', self::DECISION_MESSAGE);
        }
        $comment = $comment === null || trim($comment) === '' ? null : trim($comment);
        if ($comment !== null && mb_strlen($comment) > self::TEXT_MAX_LENGTH) {
            throw $this->invalidParam('comment', self::COMMENT_MESSAGE);
        }
        if ($decision === WfoException::STATUS_REJECTED && $comment === null) {
            throw $this->invalidParam('comment', self::REJECT_COMMENT_MESSAGE);
        }
        if ($makeupDate !== null && $decision !== WfoException::STATUS_APPROVED_MAKEUP) {
            throw $this->invalidParam('makeupDate', self::MAKEUP_ONLY_MESSAGE);
        }
        $makeupDate = $makeupDate === null ? null : new DateTime($makeupDate->format('Y-m-d'));

        return function (WfoException $exception) use ($empNumber, $decision, $comment, $makeupDate): void {
            if ($exception->getStatus() !== WfoException::STATUS_PENDING) {
                throw $this->invalidParam('status', self::TRANSITION_MESSAGE);
            }
            $old = $this->getSnapshot($exception);
            // the schedule may have changed since the apply: an approval checks the day again
            if ($decision !== WfoException::STATUS_REJECTED
                && !$this->isExpectedDay($empNumber, $exception->getDate()->format('Y-m-d'))) {
                throw $this->invalidParam('date', self::NOT_EXPECTED_MESSAGE);
            }
            $named = $makeupDate ?? $exception->getMakeupDate();
            if ($decision === WfoException::STATUS_APPROVED_MAKEUP && $named !== null) {
                // FR-7.9: a make-up date that became a holiday or full-day leave falls back, so those don't refuse
                $this->validateMakeupDate($empNumber, $exception->getDate(), $named, $exception->getId(), true);
                $exception->setMakeupDate($named);
            }
            if ($decision === WfoException::STATUS_APPROVED_WAIVED) {
                // a waived day needs no make-up: the named date is released
                $exception->setMakeupDate(null);
            }
            $exception->setStatus($decision);
            $exception->setDecisionComment($comment);
            $exception->setDecidedBy($this->getUserReference());
            $exception->setDecidedAt($this->getWfoClock()->nowUtc());
            $this->touch($exception);
            $this->getWfoExceptionDao()->saveException($exception);
            $this->record($exception, WfoHistory::ACTION_UPDATE, $old);
        };
    }

    /**
     * The employee cancels their own pending exception (someone else's is not found, T-R26); WfoHr cancels an
     * approved one with a reason (FR-7.8), never on their own record
     * @throws ForbiddenException|InvalidParamException|RecordNotFoundException
     */
    public function cancel(int $id, ?string $reason, bool $byHr): WfoException
    {
        $exception = $this->getWfoExceptionDao()->getExceptionById($id) ?? throw new RecordNotFoundException();
        $empNumber = $exception->getEmployee()->getEmpNumber();
        $own = $this->getAuthUser()->getEmpNumber() === $empNumber;
        if (!$byHr && !$own) {
            throw new RecordNotFoundException();
        }
        if ($byHr && $own) {
            throw new ForbiddenException(AssignmentService::SELF_CHANGE_MESSAGE);
        }
        $reason = $reason === null || trim($reason) === '' ? null : trim($reason);
        if ($reason !== null && mb_strlen($reason) > self::TEXT_MAX_LENGTH) {
            throw $this->invalidParam('reason', self::CANCEL_REASON_LENGTH_MESSAGE);
        }
        $from = $byHr ? WfoException::APPROVED_STATUSES : [WfoException::STATUS_PENDING];

        $this->getWfoEmployeeLock()->run($empNumber, function () use ($exception, $reason, $byHr, $from) {
            $this->getEntityManager()->refresh($exception);
            if (!in_array($exception->getStatus(), $from, true)) {
                throw $this->invalidParam('status', self::TRANSITION_MESSAGE);
            }
            if ($byHr && $reason === null) {
                throw $this->invalidParam('reason', self::CANCEL_REASON_MESSAGE);
            }
            $old = $this->getSnapshot($exception);
            $exception->setStatus(WfoException::STATUS_CANCELLED);
            $exception->setCancelReason($reason);
            $this->touch($exception);
            $this->getWfoExceptionDao()->saveException($exception);
            $this->record($exception, WfoHistory::ACTION_UPDATE, $old);
        });
        $this->evaluateAfterWrite([$empNumber]);
        if ($byHr) {
            $this->getWfoMailer()->queueExceptionDecided($exception, $this->getAuthUser()->getEmpNumber());
        }
        return $exception;
    }

    /**
     * A home-town approval covers the exception's date: cancelled with the system reason and recorded. Runs inside
     * the caller's employee lock; the caller evaluates and sends one summary email (no email per exception)
     */
    public function cancelCovered(WfoException $exception, string $reason): void
    {
        $old = $this->getSnapshot($exception);
        $exception->setStatus(WfoException::STATUS_CANCELLED);
        $exception->setCancelReason($reason);
        $this->touch($exception);
        $this->getWfoExceptionDao()->saveException($exception);
        $this->record($exception, WfoHistory::ACTION_UPDATE, $old);
    }

    /**
     * A home-town approval covers the exception's make-up date: the date is released (the exception keeps its
     * status, so any extra office day in its window can still make up the miss) and recorded. Runs inside the
     * caller's employee lock, like cancelCovered()
     */
    public function releaseMakeup(WfoException $exception): void
    {
        $old = $this->getSnapshot($exception);
        $exception->setMakeupDate(null);
        $this->touch($exception);
        $this->getWfoExceptionDao()->saveException($exception);
        $this->record($exception, WfoHistory::ACTION_UPDATE, $old);
    }

    /**
     * The employee edits their own pending exception: category, reason and make-up date (the date can't change).
     * Validated as in apply(); a history row is written and the employee is evaluated. No email
     * @param string|null $makeupDate Y-m-d
     * @throws ForbiddenException|InvalidParamException|RecordNotFoundException
     */
    public function update(int $empNumber, int $id, string $category, string $reason, ?string $makeupDate): WfoException
    {
        $exception = $this->getWfoExceptionDao()->getExceptionById($id);
        if ($exception === null
            || $exception->getEmployee()->getEmpNumber() !== $empNumber
            || $this->getAuthUser()->getEmpNumber() !== $empNumber) {
            throw new RecordNotFoundException();
        }
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > self::TEXT_MAX_LENGTH) {
            throw $this->invalidParam('reason', self::REASON_MESSAGE);
        }
        if (!in_array($category, WfoException::CATEGORIES, true)) {
            throw $this->invalidParam('category', self::CATEGORY_MESSAGE);
        }
        $makeup = $makeupDate === null ? null : new DateTime($makeupDate);

        $this->getWfoEmployeeLock()->run($empNumber, function () use ($exception, $empNumber, $category, $reason, $makeup) {
            $this->getEntityManager()->refresh($exception);
            if ($exception->getStatus() !== WfoException::STATUS_PENDING) {
                throw $this->invalidParam('status', self::NOT_PENDING_MESSAGE);
            }
            if ($exception->isRaisedByHr()) {
                throw $this->invalidParam('status', self::RAISED_BY_HR_MESSAGE);
            }
            if ($makeup !== null && $makeup->format('Y-m-d') !== $exception->getMakeupDate()?->format('Y-m-d')) {
                $this->validateMakeupDate($empNumber, $exception->getDate(), $makeup, $exception->getId());
            }
            $old = $this->getSnapshot($exception);
            $exception->setCategory($category);
            $exception->setReason($reason);
            $exception->setMakeupDate($makeup);
            $this->touch($exception);
            $this->getWfoExceptionDao()->saveException($exception);
            $this->record($exception, WfoHistory::ACTION_UPDATE, $old);
        });
        $this->evaluateAfterWrite([$empNumber]);
        return $exception;
    }

    /**
     * The make-up window end of the miss on $date: the stored day row's, else (a future day, or no stored row with
     * a window) an in-memory evaluation with the day taken as missed (ruling A). Null when the date is no expected
     * day, or the day is not a miss (attended or excused)
     */
    public function getMakeupWindowEnd(int $empNumber, DateTimeInterface $date): ?DateTimeInterface
    {
        $date = $date->format('Y-m-d');
        $stored = $this->getStoredDay($empNumber, $date);
        if ($stored !== null && $stored['window_end'] !== null) {
            return new DateTimeImmutable($stored['window_end']);
        }
        $row = $this->evaluateInMemory($empNumber, $date, $date);
        if ($row === null || $row->expected !== WfoDayResult::EXPECTED_SCHEDULED || $row->windowEnd === null) {
            return null;
        }
        return new DateTimeImmutable($row->windowEnd);
    }

    /**
     * Ruling 2: a work day, after the date (or before it when `allow_makeup_before` was on on the date), not an
     * expected day, no full holiday, no full-day leave, inside the miss's window, and named by no other active
     * exception of the employee (S23). On a decision ($onDecide) a holiday or full-day leave does not refuse it: the
     * make-up falls back (FR-7.9)
     * @throws InvalidParamException
     */
    private function validateMakeupDate(
        int $empNumber,
        DateTimeInterface $date,
        DateTimeInterface $makeupDate,
        ?int $excludeId,
        bool $onDecide = false
    ): void {
        $day = $date->format('Y-m-d');
        $makeup = $makeupDate->format('Y-m-d');
        $before = $makeup < $day && $this->getWfoSettingsService()
            ->getEvaluationSetting(WfoSettingsService::ALLOW_MAKEUP_BEFORE, $date) === '1';
        if ($makeup <= $day && !$before) {
            throw $this->invalidParam('makeupDate', self::MAKEUP_AFTER_MESSAGE);
        }
        $this->assertEarlierMakeupIsAhead($date, $makeupDate);
        if ($this->isInApprovedHometown($empNumber, $makeup)) {
            throw $this->invalidParam('makeupDate', self::MAKEUP_IN_HOMETOWN_MESSAGE);
        }
        $inputDao = $this->getWfoInputLoader()->getWfoInputDao();
        $workWeek = $inputDao->getWorkWeek();
        if (($workWeek[EngineSupport::isoWeekday($makeup)] ?? WorkWeek::WORKWEEK_LENGTH_NON_WORKING_DAY)
            === WorkWeek::WORKWEEK_LENGTH_NON_WORKING_DAY) {
            throw $this->invalidParam('makeupDate', self::MAKEUP_NOT_WORK_DAY_MESSAGE);
        }
        if ($this->isExpectedDay($empNumber, $makeup)) {
            throw $this->invalidParam('makeupDate', self::MAKEUP_EXPECTED_MESSAGE);
        }
        if (!$onDecide) {
            $locationId = $inputDao->getEmployeeFacts([$empNumber])[$empNumber]['locationId'] ?? null;
            $holiday = $inputDao->getHolidays($locationId, $makeup, $makeup)[$makeup] ?? null;
            if ($holiday === WorkWeek::WORKWEEK_LENGTH_FULL_DAY) {
                throw $this->invalidParam('makeupDate', self::MAKEUP_HOLIDAY_MESSAGE);
            }
            if (($inputDao->getLeave([$empNumber], $makeup, $makeup)[$empNumber][$makeup] ?? null) === EmployeeInputs::LEAVE_FULL) {
                throw $this->invalidParam('makeupDate', self::MAKEUP_LEAVE_MESSAGE);
            }
        }
        // The window runs forward from the miss; a day before it is allowed by the setting alone
        if (!$before) {
            $windowEnd = $this->getMakeupWindowEnd($empNumber, $date);
            if ($windowEnd === null) {
                throw $this->invalidParam('makeupDate', self::MAKEUP_NO_WINDOW_MESSAGE);
            }
            if ($makeup > $windowEnd->format('Y-m-d')) {
                throw $this->invalidParam(
                    'makeupDate',
                    sprintf(self::MAKEUP_WINDOW_MESSAGE, $windowEnd->format('Y-m-d'))
                );
            }
        }
        if ($this->getWfoExceptionDao()->isMakeupDateNamed($empNumber, $makeupDate, $excludeId)) {
            throw $this->invalidParam('makeupDate', self::MAKEUP_TAKEN_MESSAGE);
        }
    }

    /**
     * The engine honours an earlier make-up day only when it was approved strictly before that day, so an earlier
     * date of today or before could never count (this also keeps it inside the backdate limit)
     * @throws InvalidParamException
     */
    private function assertEarlierMakeupIsAhead(DateTimeInterface $date, DateTimeInterface $makeupDate): void
    {
        $makeup = $makeupDate->format('Y-m-d');
        if ($makeup < $date->format('Y-m-d') && $makeup <= $this->getWfoClock()->today()->format('Y-m-d')) {
            throw $this->invalidParam('makeupDate', self::MAKEUP_BEFORE_PAST_MESSAGE);
        }
    }

    /**
     * Scheduled under a FIXED version (BLOCK days come in step 4): the stored row's `expected`, else in memory
     */
    private function isExpectedDay(int $empNumber, string $date): bool
    {
        $stored = $this->getStoredDay($empNumber, $date);
        if ($stored !== null) {
            return $stored['expected'] === WfoDayResult::EXPECTED_SCHEDULED;
        }
        $row = $this->evaluateInMemory($empNumber, $date, $date);
        return $row !== null && $row->expected === WfoDayResult::EXPECTED_SCHEDULED;
    }

    /**
     * The stored row, ['expected' => NONE] for a date in the stored range without one, or null when the stored rows
     * can't tell: beyond today + 28, or the employee has no stored rows
     * @return array{expected: string, window_end: ?string}|null
     */
    private function getStoredDay(int $empNumber, string $date): ?array
    {
        $rangeEnd = $this->getWfoClock()->today()->modify('+' . WfoInputLoader::DAYS_AHEAD . ' days')->format('Y-m-d');
        $dao = $this->getWfoExceptionDao();
        if ($date > $rangeEnd || !$dao->hasDayResults($empNumber)) {
            return null;
        }
        return $dao->getDayResult($empNumber, $date)
            ?? ['expected' => WfoDayResult::EXPECTED_NONE, 'window_end' => null];
    }

    /**
     * Plan ruling A: the employee's day row from the loader and the engine, nothing stored. Days up to $asOf count
     * as past (so an expected day on $asOf without presence is a miss with its window); the range reaches
     * $date + 28 at least
     */
    private function evaluateInMemory(int $empNumber, string $date, string $asOf): ?DayResult
    {
        $today = max($this->getWfoClock()->today()->format('Y-m-d'), $date);
        $key = "$empNumber|$asOf|$today";
        if (!isset($this->evaluated[$key])) {
            $inputs = $this->getWfoInputLoader()->load([$empNumber], $today)[$empNumber] ?? null;
            $this->evaluated[$key] = $inputs === null
                ? []
                : $this->getWfoEngine()->evaluate($inputs, $asOf, $today)->days;
        }
        return $this->evaluated[$key][$date] ?? null;
    }

    private function isInApprovedHometown(int $empNumber, string $date): bool
    {
        foreach ($this->getWfoHometownDao()->getApprovedPeriodsOf([$empNumber])[$empNumber] ?? [] as $period) {
            if ($date >= $period['from'] && $date <= $period['to']) {
                return true;
            }
        }
        return false;
    }

    public function getBackdateDays(): int
    {
        $value = $this->getWfoSettingsService()->getConfig(WfoSettingsService::CONFIG_EXCEPTION_BACKDATE_DAYS);
        return $value === '' ? self::DEFAULT_BACKDATE_DAYS : max(0, (int)$value);
    }

    private function touch(WfoException $exception): void
    {
        $exception->setUpdatedAt($this->getWfoClock()->nowUtc());
        $exception->setUpdatedBy($this->getUserReference());
    }

    private function record(WfoException $exception, string $action, ?array $old): void
    {
        $this->getWfoHistoryService()->record(
            self::HISTORY_ENTITY,
            $exception->getId(),
            $exception->getEmployee()->getEmpNumber(),
            $action,
            $old,
            $this->getSnapshot($exception)
        );
    }

    private function getSnapshot(WfoException $exception): array
    {
        return [
            'date' => $exception->getDate()->format('Y-m-d'),
            'category' => $exception->getCategory(),
            'reason' => $exception->getReason(),
            'makeupDate' => $exception->getMakeupDate()?->format('Y-m-d'),
            'status' => $exception->getStatus(),
            'raisedByHr' => $exception->isRaisedByHr(),
            'decisionComment' => $exception->getDecisionComment(),
            'cancelReason' => $exception->getCancelReason(),
        ];
    }

    private function getUserReference(): ?User
    {
        $userId = $this->getAuthUser()->getUserId();
        return $userId === null ? null : $this->getReference(User::class, $userId);
    }

    private function invalidParam(string $key, string $message): InvalidParamException
    {
        // The message too, so the API's 422 names the reason for the page to show
        return new InvalidParamException([$key => new InvalidArgumentException($message)], $message);
    }
}
