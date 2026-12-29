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

use DateTime;
use DateTimeImmutable;
use InvalidArgumentException;
use OrangeHRM\Core\Api\V2\Exception\ForbiddenException;
use OrangeHRM\Core\Api\V2\Exception\InvalidParamException;
use OrangeHRM\Core\Api\V2\Exception\RecordNotFoundException;
use OrangeHRM\Core\Traits\Auth\AuthUserTrait;
use OrangeHRM\Core\Traits\ORM\EntityManagerHelperTrait;
use OrangeHRM\Entity\Employee;
use OrangeHRM\Entity\User;
use OrangeHRM\Entity\WfoHistory;
use OrangeHRM\Entity\WfoHometownNote;
use OrangeHRM\Entity\WfoHometownRequest;
use OrangeHRM\Entity\WfoPolicyVersion;
use OrangeHRM\Wfo\Dao\WfoEmployeeSetupDao;
use OrangeHRM\Wfo\Dao\WfoExceptionDao;
use OrangeHRM\Wfo\Dao\WfoHometownDao;
use OrangeHRM\Wfo\Dao\WfoInputDao;
use OrangeHRM\Wfo\Dao\WfoPolicyDao;
use OrangeHRM\Wfo\Evaluation\EngineSupport;
use OrangeHRM\Wfo\Mail\WfoMailer;
use OrangeHRM\Wfo\Traits\Service\EvaluateAfterWriteTrait;
use OrangeHRM\Wfo\Traits\Service\WfoClockTrait;

/**
 * Fork patch (WFO)
 * Home-town periods (FR-8, spec 2026-12-28 "Rules"): an employee applies (unless the setting is approvers_only),
 * only WFO HR approves (optionally shorter), rejects (with a comment), records a period (approved at once), ends
 * one early or cancels it, never on their own record. One PENDING or APPROVED period per day. An approval (or a
 * recorded period) cancels the employee's exceptions inside it and releases the make-up dates inside it named by
 * exceptions outside it, in the same transaction under the employee lock. Each write is recorded (history entity
 * `hometown`); a change to an approved period evaluates the employee after it commits; the employee gets one email
 * per HR action, listing the cancelled exceptions and released make-up dates.
 */
class HometownService
{
    use AuthUserTrait;
    use EntityManagerHelperTrait;
    use EvaluateAfterWriteTrait;
    use WfoClockTrait;

    public const HISTORY_ENTITY = 'hometown';
    public const HOME_TOWN_MAX_LENGTH = 100;
    public const REASON_MAX_LENGTH = 5000;
    public const COMMENT_MAX_LENGTH = 1000;
    public const MANAGER_COMMENTS_MAX_LENGTH = 2000;
    public const DEFAULT_WARN_DAYS = 30;
    public const EVENT_SUBMITTED = 'SUBMITTED';
    public const EVENT_RECORDED = 'RECORDED';
    public const EVENT_APPROVED = 'APPROVED';
    public const EVENT_REJECTED = 'REJECTED';
    public const EVENT_ENDED = 'ENDED';
    public const EVENT_CANCELLED = 'CANCELLED';
    // the applicant cancelled their own request (WFO HR gets the HR mail for it)
    public const EVENT_EMPLOYEE_CANCELLED = 'EMPLOYEE_CANCELLED';
    public const DECISIONS = [WfoHometownRequest::STATUS_APPROVED, WfoHometownRequest::STATUS_REJECTED];
    public const COVERED_REASON = 'Covered by home-town period';

    public const OWN_ONLY_MESSAGE = 'You can only apply for a home-town period for yourself';
    public const APPROVERS_ONLY_MESSAGE = 'Home-town periods are recorded by WFO HR';
    public const DATE_MESSAGE = 'The date must be a valid date (Y-m-d)';
    public const TO_BEFORE_FROM_MESSAGE = 'The end date can not be before the start date';
    public const TOO_OLD_MESSAGE = 'The start date can be at most %d days in the past';
    public const BEFORE_GO_LIVE_MESSAGE = 'The start date can not be before the WFO go-live date (%s)';
    public const HOME_TOWN_MESSAGE = 'The home town is required (at most 100 characters)';
    public const REASON_MESSAGE = 'The reason is required (at most 5000 characters)';
    public const OVERLAP_MESSAGE = 'The period overlaps another pending, needs-information or approved home-town period';
    public const BLOCK_MESSAGE = 'A home-town period is not available while the employee is on a block schedule';
    public const CONSULTED_MESSAGE = 'The consulted managers must be employees';
    public const DECISION_MESSAGE = 'The decision must be APPROVED or REJECTED';
    public const NOTE_MESSAGE = 'A note is required (at most 1000 characters)';
    public const REPLY_MESSAGE = 'A reply is required (at most 1000 characters)';
    public const MANAGER_COMMENTS_MESSAGE = 'The comments can have at most 2000 characters';
    public const COMMENT_MESSAGE = 'The comment can have at most 1000 characters';
    public const REJECT_COMMENT_MESSAGE = 'A comment is required to reject';
    public const APPROVE_FROM_MESSAGE = 'The approved start date can not be before the requested start date';
    public const APPROVE_TO_MESSAGE = 'The approved end date can not be after the requested end date';
    public const END_EARLY_MESSAGE = 'The new end date must be from the day before the start date and before the current end date';
    public const TRANSITION_MESSAGE = 'The home-town request can not be changed in its current status';
    public const STARTED_MESSAGE = 'An approved home-town period can only be cancelled before it starts';

    private ?WfoHometownDao $wfoHometownDao = null;
    private ?WfoExceptionDao $wfoExceptionDao = null;
    private ?WfoEmployeeSetupDao $wfoEmployeeSetupDao = null;
    private ?WfoPolicyDao $wfoPolicyDao = null;
    private ?WfoInputDao $wfoInputDao = null;
    private ?ExceptionService $exceptionService = null;
    private ?WfoHistoryService $wfoHistoryService = null;
    private ?WfoEmployeeLock $wfoEmployeeLock = null;
    private ?WfoSettingsService $wfoSettingsService = null;
    private ?WfoMailer $wfoMailer = null;

    public function getWfoHometownDao(): WfoHometownDao
    {
        return $this->wfoHometownDao ??= new WfoHometownDao();
    }

    public function getWfoExceptionDao(): WfoExceptionDao
    {
        return $this->wfoExceptionDao ??= new WfoExceptionDao();
    }

    public function getWfoEmployeeSetupDao(): WfoEmployeeSetupDao
    {
        return $this->wfoEmployeeSetupDao ??= new WfoEmployeeSetupDao();
    }

    public function getWfoPolicyDao(): WfoPolicyDao
    {
        return $this->wfoPolicyDao ??= new WfoPolicyDao();
    }

    public function getWfoInputDao(): WfoInputDao
    {
        return $this->wfoInputDao ??= new WfoInputDao();
    }

    public function getExceptionService(): ExceptionService
    {
        return $this->exceptionService ??= new ExceptionService();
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

    public function getWfoMailer(): WfoMailer
    {
        return $this->wfoMailer ??= new WfoMailer();
    }

    /**
     * Looked up by (id, the logged-in employee); someone else's is not found
     * @throws ForbiddenException|RecordNotFoundException
     */
    public function getOwnRequest(int $id): WfoHometownRequest
    {
        $empNumber = $this->getAuthUser()->getEmpNumber() ?? throw new ForbiddenException();
        $request = $this->getWfoHometownDao()->find($id);
        if ($request === null || $request->getEmployee()->getEmpNumber() !== $empNumber) {
            throw new RecordNotFoundException();
        }
        return $request;
    }

    /**
     * @throws RecordNotFoundException
     */
    public function getRequest(int $id): WfoHometownRequest
    {
        return $this->getWfoHometownDao()->find($id) ?? throw new RecordNotFoundException();
    }

    /**
     * The employee applies for themselves: PENDING, WFO HR is emailed
     * @param array{fromDate: string, toDate: string, homeTown: string, reason: string} $data
     * @throws ForbiddenException|InvalidParamException
     */
    public function apply(int $empNumber, array $data): WfoHometownRequest
    {
        if ($this->getAuthUser()->getEmpNumber() !== $empNumber) {
            throw new ForbiddenException(self::OWN_ONLY_MESSAGE);
        }
        $this->assertHometownApplicable();
        [$employee, $from, $to, $homeTown, $reason] = $this->validateNew($empNumber, $data, false);

        $request = $this->getWfoEmployeeLock()->run(
            $empNumber,
            fn () => $this->create($employee, $from, $to, $homeTown, $reason, null, false)
        );
        $performer = $this->getAuthUser()->getEmpNumber();
        $this->getWfoMailer()->queueHometownSubmitted($request, $performer);
        $this->getWfoMailer()->queueHometownManagers($request, $performer, self::EVENT_SUBMITTED);
        return $request;
    }

    /**
     * WFO HR records a period (an email case): APPROVED at once, with the approval's side effects
     * @param array{fromDate: string, toDate: string, homeTown: string, reason: string} $data
     * @param int[]|null $consulted emp numbers of the managers HR consulted
     * @throws ForbiddenException|InvalidParamException
     */
    public function record(
        int $empNumber,
        array $data,
        ?array $consulted,
        ?string $managerComments = null
    ): WfoHometownRequest {
        $this->assertNotOwn($empNumber);
        [$employee, $from, $to, $homeTown, $reason] = $this->validateNew($empNumber, $data, true);
        $consulted = $this->validateConsulted($consulted);
        $managerComments = $this->validateManagerComments($managerComments);

        $effects = [];
        $request = $this->getWfoEmployeeLock()->run(
            $empNumber,
            function () use ($employee, $from, $to, $homeTown, $reason, $consulted, $managerComments, &$effects) {
                $request = $this->create($employee, $from, $to, $homeTown, $reason, $consulted, true, $managerComments);
                $effects = $this->applyApprovalEffects($request);
                return $request;
            }
        );
        $this->evaluateAfterWrite([$empNumber]);
        $performer = $this->getAuthUser()->getEmpNumber();
        $this->getWfoMailer()->queueHometownDecided(
            $request,
            $performer,
            $effects['cancelled'],
            $effects['released'],
            $request->getDecisionComment()
        );
        $this->getWfoMailer()->queueHometownManagers($request, $performer, self::EVENT_RECORDED);
        return $request;
    }

    /**
     * WFO HR approves a pending request (optionally a shorter range inside the requested one) or rejects a pending
     * or sent-back one (a comment is required)
     * @param int[]|null $consulted
     * @throws ForbiddenException|InvalidParamException|RecordNotFoundException
     */
    public function decide(
        int $id,
        string $decision,
        ?string $comment,
        ?string $fromDate,
        ?string $toDate,
        ?array $consulted,
        ?string $managerComments = null
    ): WfoHometownRequest {
        $request = $this->getRequest($id);
        $empNumber = $request->getEmployee()->getEmpNumber();
        $this->assertNotOwn($empNumber);
        if (!in_array($decision, self::DECISIONS, true)) {
            throw $this->invalidParam('decision', self::DECISION_MESSAGE);
        }
        $comment = $this->validateComment($comment);
        if ($decision === WfoHometownRequest::STATUS_REJECTED && $comment === null) {
            throw $this->invalidParam('comment', self::REJECT_COMMENT_MESSAGE);
        }
        $consulted = $this->validateConsulted($consulted);
        $managerComments = $this->validateManagerComments($managerComments);
        $approve = $decision === WfoHometownRequest::STATUS_APPROVED;
        $from = $fromDate === null ? null : $this->parseDate('fromDate', $fromDate);
        $to = $toDate === null ? null : $this->parseDate('toDate', $toDate);

        $effects = ['cancelled' => [], 'released' => []];
        $this->getWfoEmployeeLock()->run(
            $empNumber,
            function () use (
                $request,
                $empNumber,
                $decision,
                $comment,
                $consulted,
                $managerComments,
                $approve,
                $from,
                $to,
                &$effects
            ) {
                $this->getEntityManager()->refresh($request);
                // approving decides on what the applicant last sent: not while HR waits for their reply
                $allowed = $approve
                    ? [WfoHometownRequest::STATUS_PENDING]
                    : [WfoHometownRequest::STATUS_PENDING, WfoHometownRequest::STATUS_INFO_REQUESTED];
                if (!in_array($request->getStatus(), $allowed, true)) {
                    throw new ForbiddenException(self::TRANSITION_MESSAGE);
                }
                $old = $this->getSnapshot($request);
                if ($approve) {
                    $requestedFrom = $request->getRequestedFrom()->format('Y-m-d');
                    $requestedTo = $request->getRequestedTo()->format('Y-m-d');
                    $from ??= $requestedFrom;
                    $to ??= $requestedTo;
                    if ($from < $requestedFrom) {
                        throw $this->invalidParam('fromDate', self::APPROVE_FROM_MESSAGE);
                    }
                    if ($to > $requestedTo) {
                        throw $this->invalidParam('toDate', self::APPROVE_TO_MESSAGE);
                    }
                    if ($to < $from) {
                        throw $this->invalidParam('toDate', self::TO_BEFORE_FROM_MESSAGE);
                    }
                    // the schedule may have changed since the apply
                    $this->assertNoBlockPolicy($empNumber, $from, $to);
                    $this->assertNoOverlap($empNumber, $from, $to, $request->getId());
                    $request->setFromDate(new DateTime($from));
                    $request->setToDate(new DateTime($to));
                }
                if ($consulted !== null) {
                    $request->setConsulted($consulted);
                }
                if ($managerComments !== null) {
                    $request->setManagerComments($managerComments === '' ? null : $managerComments);
                }
                $request->setStatus($decision);
                $request->setDecisionComment($comment);
                $request->setDecidedBy($this->getUserReference());
                $request->setDecidedAt($this->getWfoClock()->nowUtc());
                $this->touch($request);
                $this->getWfoHometownDao()->save($request);
                $this->writeHistory($request, WfoHistory::ACTION_UPDATE, $old);
                if ($approve) {
                    $effects = $this->applyApprovalEffects($request);
                }
            }
        );
        if ($approve) {
            $this->evaluateAfterWrite([$empNumber]);
        }
        $performer = $this->getAuthUser()->getEmpNumber();
        $this->getWfoMailer()->queueHometownDecided(
            $request,
            $performer,
            $effects['cancelled'],
            $effects['released'],
            $request->getDecisionComment()
        );
        $this->getWfoMailer()->queueHometownManagers(
            $request,
            $performer,
            $approve ? self::EVENT_APPROVED : self::EVENT_REJECTED
        );
        return $request;
    }

    /**
     * WFO HR sends a pending request back to the applicant with a note (required); the request waits for their
     * resubmit. The managers HR consulted and what they said are kept when given
     * @param int[]|null $consulted
     * @throws ForbiddenException|InvalidParamException|RecordNotFoundException
     */
    public function sendBack(int $id, string $note, ?array $consulted, ?string $managerComments): WfoHometownRequest
    {
        $request = $this->getRequest($id);
        $empNumber = $request->getEmployee()->getEmpNumber();
        $this->assertNotOwn($empNumber);
        $note = $this->validateThreadText($note, 'note', self::NOTE_MESSAGE);
        $consulted = $this->validateConsulted($consulted);
        $managerComments = $this->validateManagerComments($managerComments);

        $this->getWfoEmployeeLock()->run(
            $empNumber,
            function () use ($request, $note, $consulted, $managerComments): void {
                $this->getEntityManager()->refresh($request);
                if ($request->getStatus() !== WfoHometownRequest::STATUS_PENDING) {
                    throw new ForbiddenException(self::TRANSITION_MESSAGE);
                }
                $old = $this->getSnapshot($request);
                $request->setStatus(WfoHometownRequest::STATUS_INFO_REQUESTED);
                if ($consulted !== null) {
                    $request->setConsulted($consulted);
                }
                if ($managerComments !== null) {
                    $request->setManagerComments($managerComments === '' ? null : $managerComments);
                }
                $this->touch($request);
                $this->getWfoHometownDao()->save($request);
                $this->addNote($request, WfoHometownNote::KIND_HR_NOTE, $note);
                $this->writeHistory($request, WfoHistory::ACTION_UPDATE, $old);
            }
        );
        $this->getWfoMailer()->queueHometownSentBack($request, $this->getAuthUser()->getEmpNumber(), $note);
        return $request;
    }

    /**
     * The applicant answers a sent-back request: new dates, home town and reason (the apply rules run again; the
     * overlap check leaves this request out) and a reply (required); the request is PENDING again. Someone else's
     * request is not found
     * @param array{fromDate: string, toDate: string, homeTown: string, reason: string} $data
     * @throws ForbiddenException|InvalidParamException|RecordNotFoundException
     */
    public function resubmit(int $id, array $data, string $reply): WfoHometownRequest
    {
        $request = $this->getOwnRequest($id);
        $empNumber = $request->getEmployee()->getEmpNumber();
        $this->assertHometownApplicable();
        $reply = $this->validateThreadText($reply, 'reply', self::REPLY_MESSAGE);
        [, $from, $to, $homeTown, $reason] = $this->validateNew($empNumber, $data, false);

        $this->getWfoEmployeeLock()->run(
            $empNumber,
            function () use ($request, $empNumber, $from, $to, $homeTown, $reason, $reply): void {
                $this->getEntityManager()->refresh($request);
                if ($request->getStatus() !== WfoHometownRequest::STATUS_INFO_REQUESTED) {
                    throw new ForbiddenException(self::TRANSITION_MESSAGE);
                }
                $this->assertNoOverlap($empNumber, $from, $to, $request->getId());
                $old = $this->getSnapshot($request);
                $request->setRequestedFrom(new DateTime($from));
                $request->setRequestedTo(new DateTime($to));
                $request->setFromDate(new DateTime($from));
                $request->setToDate(new DateTime($to));
                $request->setHomeTown($homeTown);
                $request->setReason($reason);
                $request->setStatus(WfoHometownRequest::STATUS_PENDING);
                $this->touch($request);
                $this->getWfoHometownDao()->save($request);
                $this->addNote($request, WfoHometownNote::KIND_REPLY, $reply);
                $this->writeHistory($request, WfoHistory::ACTION_UPDATE, $old);
            }
        );
        $this->getWfoMailer()->queueHometownResubmitted($request, $this->getAuthUser()->getEmpNumber(), $reply);
        return $request;
    }

    /**
     * WFO HR ends an approved period early: the new end date runs from the day before the start (the request is
     * then CANCELLED) to before the current end. The days after it are required again
     * @throws ForbiddenException|InvalidParamException|RecordNotFoundException
     */
    public function endEarly(int $id, string $newToDate, ?string $comment): WfoHometownRequest
    {
        $request = $this->getRequest($id);
        $empNumber = $request->getEmployee()->getEmpNumber();
        $this->assertNotOwn($empNumber);
        $newTo = $this->parseDate('toDate', $newToDate);
        $comment = $this->validateComment($comment);

        $this->getWfoEmployeeLock()->run($empNumber, function () use ($request, $newTo, $comment): void {
            $this->getEntityManager()->refresh($request);
            if ($request->getStatus() !== WfoHometownRequest::STATUS_APPROVED) {
                throw new ForbiddenException(self::TRANSITION_MESSAGE);
            }
            $from = $request->getFromDate()->format('Y-m-d');
            $dayBefore = (new DateTimeImmutable($from))->modify('-1 day')->format('Y-m-d');
            if ($newTo < $dayBefore || $newTo >= $request->getToDate()->format('Y-m-d')) {
                throw $this->invalidParam('toDate', self::END_EARLY_MESSAGE);
            }
            $old = $this->getSnapshot($request);
            if ($newTo < $from) {
                $this->markCancelled($request);
            } else {
                $request->setToDate(new DateTime($newTo));
            }
            if ($comment !== null) {
                $request->setDecisionComment($comment);
            }
            $this->touch($request);
            $this->getWfoHometownDao()->save($request);
            $this->writeHistory($request, WfoHistory::ACTION_UPDATE, $old);
        });
        $this->evaluateAfterWrite([$empNumber]);
        $performer = $this->getAuthUser()->getEmpNumber();
        $this->getWfoMailer()->queueHometownDecided($request, $performer, [], [], $comment);
        $this->getWfoMailer()->queueHometownManagers($request, $performer, self::EVENT_ENDED);
        return $request;
    }

    /**
     * The employee cancels their own request: PENDING or INFO_REQUESTED any time, APPROVED only before it starts
     * (someone else's is not found). WFO HR cancels any PENDING, INFO_REQUESTED or APPROVED request but their own. Exceptions an approval cancelled
     * are not restored
     * @throws ForbiddenException|InvalidParamException|RecordNotFoundException
     */
    public function cancel(int $id, ?string $reason, bool $byHr): WfoHometownRequest
    {
        $request = $this->getRequest($id);
        $empNumber = $request->getEmployee()->getEmpNumber();
        $own = $this->getAuthUser()->getEmpNumber() === $empNumber;
        if (!$byHr && !$own) {
            throw new RecordNotFoundException();
        }
        if ($byHr) {
            $this->assertNotOwn($empNumber);
        }
        $reason = $this->validateComment($reason, 'reason');

        $wasApproved = false;
        $this->getWfoEmployeeLock()->run($empNumber, function () use ($request, $reason, $byHr, &$wasApproved): void {
            $this->getEntityManager()->refresh($request);
            $status = $request->getStatus();
            if (!in_array($status, WfoHometownRequest::ACTIVE_STATUSES, true)) {
                throw new ForbiddenException(self::TRANSITION_MESSAGE);
            }
            $wasApproved = $status === WfoHometownRequest::STATUS_APPROVED;
            if (!$byHr && $wasApproved
                && $this->getWfoClock()->today()->format('Y-m-d') >= $request->getFromDate()->format('Y-m-d')) {
                throw new ForbiddenException(self::STARTED_MESSAGE);
            }
            $old = $this->getSnapshot($request);
            $this->markCancelled($request);
            if ($reason !== null) {
                $request->setDecisionComment($reason);
            }
            $this->touch($request);
            $this->getWfoHometownDao()->save($request);
            $this->writeHistory($request, WfoHistory::ACTION_UPDATE, $old);
        });
        if ($wasApproved) {
            $this->evaluateAfterWrite([$empNumber]);
        }
        $performer = $this->getAuthUser()->getEmpNumber();
        if ($byHr) {
            $this->getWfoMailer()->queueHometownDecided($request, $performer, [], [], $reason);
        } else {
            $this->getWfoMailer()->queueHometownCancelledByEmployee($request, $performer);
        }
        $this->getWfoMailer()->queueHometownManagers(
            $request,
            $performer,
            $byHr ? self::EVENT_CANCELLED : self::EVENT_EMPLOYEE_CANCELLED
        );
        return $request;
    }

    /**
     * What approving from..to would do: the dates of the exceptions it would cancel, the make-up dates it would
     * release, whether the range is longer than the warning setting (FR-8.7), and its work-week working days.
     * $excludeId is the request being decided; it has no effect on the result
     * @return array{exceptions: string[], makeups: string[], warn: bool, workDays: int}
     * @throws InvalidParamException
     */
    public function preview(int $empNumber, string $from, string $to, ?int $excludeId): array
    {
        $from = $this->parseDate('fromDate', $from);
        $to = $this->parseDate('toDate', $to);
        if ($to < $from) {
            throw $this->invalidParam('toDate', self::TO_BEFORE_FROM_MESSAGE);
        }
        $dao = $this->getWfoExceptionDao();
        $exceptions = array_map(
            fn ($exception) => $exception->getDate()->format('Y-m-d'),
            $dao->getActiveExceptionsIn($empNumber, $from, $to)
        );
        $makeups = array_values(array_unique(array_map(
            fn ($exception) => $exception->getMakeupDate()->format('Y-m-d'),
            $dao->getActiveExceptionsWithMakeupIn($empNumber, $from, $to)
        )));
        $days = (new DateTimeImmutable($from))->diff(new DateTimeImmutable($to))->days + 1;
        return [
            'exceptions' => $exceptions,
            'makeups' => $makeups,
            'warn' => $days > $this->getWarnDays(),
            'workDays' => EngineSupport::countWorkDays($this->getWfoInputDao()->getWorkWeek(), $from, $to),
        ];
    }

    public function getWarnDays(): int
    {
        $value = $this->getWfoSettingsService()->getConfig(WfoSettingsService::CONFIG_HOMETOWN_WARN_DAYS);
        return $value === '' ? self::DEFAULT_WARN_DAYS : max(0, (int)$value);
    }

    /**
     * Checks everything that needs no lock for a new request
     * @return array{0: Employee, 1: string, 2: string, 3: string, 4: string}
     * @throws InvalidParamException
     */
    private function validateNew(int $empNumber, array $data, bool $byHr): array
    {
        $employee = $this->getWfoEmployeeSetupDao()->getEmployee($empNumber);
        if ($employee === null) {
            throw $this->invalidParam('empNumber', 'No such employee');
        }
        $from = $this->parseDate('fromDate', (string)($data['fromDate'] ?? ''));
        $to = $this->parseDate('toDate', (string)($data['toDate'] ?? ''));
        if ($to < $from) {
            throw $this->invalidParam('toDate', self::TO_BEFORE_FROM_MESSAGE);
        }
        $homeTown = trim((string)($data['homeTown'] ?? ''));
        if ($homeTown === '' || mb_strlen($homeTown) > self::HOME_TOWN_MAX_LENGTH) {
            throw $this->invalidParam('homeTown', self::HOME_TOWN_MESSAGE);
        }
        $reason = trim((string)($data['reason'] ?? ''));
        if ($reason === '' || mb_strlen($reason) > self::REASON_MAX_LENGTH) {
            throw $this->invalidParam('reason', self::REASON_MESSAGE);
        }
        $goLive = $this->getWfoSettingsService()->getGoLiveDate()?->format('Y-m-d');
        if ($goLive !== null && $from < $goLive) {
            throw $this->invalidParam('fromDate', sprintf(self::BEFORE_GO_LIVE_MESSAGE, $goLive));
        }
        if (!$byHr) {
            $backdateDays = $this->getExceptionService()->getBackdateDays();
            $earliest = $this->getWfoClock()->today()->modify("-$backdateDays days")->format('Y-m-d');
            if ($from < $earliest) {
                throw $this->invalidParam('fromDate', sprintf(self::TOO_OLD_MESSAGE, $backdateDays));
            }
        }
        $this->assertNoBlockPolicy($empNumber, $from, $to);
        return [$employee, $from, $to, $homeTown, $reason];
    }

    /**
     * Inserts the request; runs under the employee lock, where the overlap is checked again
     * @param int[]|null $consulted
     */
    private function create(
        Employee $employee,
        string $from,
        string $to,
        string $homeTown,
        string $reason,
        ?array $consulted,
        bool $byHr,
        ?string $managerComments = null
    ): WfoHometownRequest {
        $this->assertNoOverlap($employee->getEmpNumber(), $from, $to, null);
        $now = $this->getWfoClock()->nowUtc();
        $request = new WfoHometownRequest();
        $request->setEmployee($employee);
        $request->setRequestedFrom(new DateTime($from));
        $request->setRequestedTo(new DateTime($to));
        $request->setFromDate(new DateTime($from));
        $request->setToDate(new DateTime($to));
        $request->setHomeTown($homeTown);
        $request->setReason($reason);
        $request->setConsulted($consulted);
        $request->setManagerComments($managerComments === '' ? null : $managerComments);
        $request->setSource($byHr ? WfoHometownRequest::SOURCE_HR : WfoHometownRequest::SOURCE_EMPLOYEE);
        $request->setStatus($byHr ? WfoHometownRequest::STATUS_APPROVED : WfoHometownRequest::STATUS_PENDING);
        if ($byHr) {
            $request->setDecidedBy($this->getUserReference());
            $request->setDecidedAt($now);
        }
        $request->setCreatedAt($now);
        $request->setCreatedBy($this->getUserReference());
        $this->getWfoHometownDao()->save($request);
        $this->writeHistory($request, WfoHistory::ACTION_CREATE, null);
        return $request;
    }

    /**
     * Under the employee lock: cancels the active exceptions inside the period and releases the make-up dates
     * inside it named by exceptions outside it (no email per exception: the caller sends one)
     * @return array{cancelled: string[], released: string[]} Y-m-d
     */
    private function applyApprovalEffects(WfoHometownRequest $request): array
    {
        $empNumber = $request->getEmployee()->getEmpNumber();
        $from = $request->getFromDate()->format('Y-m-d');
        $to = $request->getToDate()->format('Y-m-d');
        $dao = $this->getWfoExceptionDao();
        $exceptionService = $this->getExceptionService();
        $cancelled = [];
        foreach ($dao->getActiveExceptionsIn($empNumber, $from, $to) as $exception) {
            $exceptionService->cancelCovered($exception, self::COVERED_REASON);
            $cancelled[] = $exception->getDate()->format('Y-m-d');
        }
        $released = [];
        foreach ($dao->getActiveExceptionsWithMakeupIn($empNumber, $from, $to) as $exception) {
            $released[] = $exception->getMakeupDate()->format('Y-m-d');
            $exceptionService->releaseMakeup($exception);
        }
        return ['cancelled' => $cancelled, 'released' => array_values(array_unique($released))];
    }

    /**
     * @throws InvalidParamException
     */
    private function assertNoOverlap(int $empNumber, string $from, string $to, ?int $excludeId): void
    {
        if ($this->getWfoHometownDao()->getActiveOverlapping($empNumber, $from, $to, $excludeId) !== []) {
            throw $this->invalidParam('fromDate', self::OVERLAP_MESSAGE);
        }
    }

    /**
     * Q21: no period while the employee's policy is BLOCK on any day of from..to (the assignment in force on a
     * day, and that policy's version in force on it)
     * @throws InvalidParamException
     */
    private function assertNoBlockPolicy(int $empNumber, string $from, string $to): void
    {
        $assignments = array_values($this->getWfoEmployeeSetupDao()->getAssignmentsOf([$empNumber]));
        $segments = [];
        foreach ($assignments as $i => $assignment) {
            $start = $assignment->getEffectiveFrom()->format('Y-m-d');
            $next = $assignments[$i + 1] ?? null;
            $end = $next === null ? $to : $this->dayBefore($next->getEffectiveFrom()->format('Y-m-d'));
            if ($assignment->getPolicy() !== null && $start <= $to && $end >= $from) {
                $segments[] = [$assignment->getPolicy()->getId(), max($start, $from), min($end, $to)];
            }
        }
        if ($segments === []) {
            return;
        }
        $versionsByPolicy = [];
        foreach ($this->getWfoPolicyDao()->getPolicyVersionsOf(array_unique(array_column($segments, 0))) as $version) {
            $versionsByPolicy[$version->getPolicy()->getId()][] = $version;
        }
        foreach ($segments as [$policyId, $segmentFrom, $segmentTo]) {
            $versions = $versionsByPolicy[$policyId] ?? [];
            foreach ($versions as $i => $version) {
                $start = $version->getEffectiveFrom()->format('Y-m-d');
                $next = $versions[$i + 1] ?? null;
                $end = $next === null ? $segmentTo : $this->dayBefore($next->getEffectiveFrom()->format('Y-m-d'));
                if ($version->getScheduleType() === WfoPolicyVersion::SCHEDULE_TYPE_BLOCK
                    && $start <= $segmentTo && $end >= $segmentFrom) {
                    throw $this->invalidParam('fromDate', self::BLOCK_MESSAGE);
                }
            }
        }
    }

    /**
     * @param int[]|null $consulted
     * @return int[]|null
     * @throws InvalidParamException
     */
    private function validateConsulted(?array $consulted): ?array
    {
        if ($consulted === null || $consulted === []) {
            return null;
        }
        $empNumbers = array_values(array_unique(array_map('intval', $consulted)));
        foreach ($empNumbers as $empNumber) {
            if ($this->getWfoEmployeeSetupDao()->getEmployee($empNumber) === null) {
                throw $this->invalidParam('consulted', self::CONSULTED_MESSAGE);
            }
        }
        return $empNumbers;
    }

    /**
     * @throws ForbiddenException
     */
    private function assertHometownApplicable(): void
    {
        if ($this->getWfoSettingsService()->getConfig(WfoSettingsService::CONFIG_HOMETOWN_VISIBILITY)
            === WfoSettingsService::HOMETOWN_VISIBILITY_APPROVERS_ONLY) {
            throw new ForbiddenException(self::APPROVERS_ONLY_MESSAGE);
        }
    }

    /**
     * A required text of the send-back thread, trimmed
     * @throws InvalidParamException
     */
    private function validateThreadText(string $text, string $key, string $message): string
    {
        $text = trim($text);
        if ($text === '' || mb_strlen($text) > self::COMMENT_MAX_LENGTH) {
            throw $this->invalidParam($key, $message);
        }
        return $text;
    }

    /**
     * What the PM and/or DM said: optional; null (omitted) leaves what is stored, a blank value gives '' (clears it)
     * @throws InvalidParamException
     */
    private function validateManagerComments(?string $comments): ?string
    {
        $comments = $comments === null ? null : trim($comments);
        if ($comments !== null && mb_strlen($comments) > self::MANAGER_COMMENTS_MAX_LENGTH) {
            throw $this->invalidParam('managerComments', self::MANAGER_COMMENTS_MESSAGE);
        }
        return $comments;
    }

    /**
     * Appends to the thread, written by the logged-in employee (none: no author)
     */
    private function addNote(WfoHometownRequest $request, string $kind, string $text): void
    {
        $empNumber = $this->getAuthUser()->getEmpNumber();
        $note = new WfoHometownNote();
        $note->setKind($kind);
        $note->setNote($text);
        $note->setAuthor($empNumber === null ? null : $this->getReference(Employee::class, $empNumber));
        $note->setCreatedAt($this->getWfoClock()->nowUtc());
        $request->addNote($note);
        $this->getWfoHometownDao()->saveNote($note);
    }

    /**
     * @throws InvalidParamException
     */
    private function validateComment(?string $comment, string $key = 'comment'): ?string
    {
        $comment = $comment === null || trim($comment) === '' ? null : trim($comment);
        if ($comment !== null && mb_strlen($comment) > self::COMMENT_MAX_LENGTH) {
            throw $this->invalidParam($key, self::COMMENT_MESSAGE);
        }
        return $comment;
    }

    /**
     * WFO HR does not act on their own record
     * @throws ForbiddenException
     */
    private function assertNotOwn(int $empNumber): void
    {
        if ($this->getAuthUser()->getEmpNumber() === $empNumber) {
            throw new ForbiddenException(AssignmentService::SELF_CHANGE_MESSAGE);
        }
    }

    /**
     * @return string Y-m-d
     * @throws InvalidParamException
     */
    private function parseDate(string $key, string $value): string
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if ($date === false || $date->format('Y-m-d') !== $value) {
            throw $this->invalidParam($key, self::DATE_MESSAGE);
        }
        return $value;
    }

    private function dayBefore(string $date): string
    {
        return (new DateTimeImmutable($date))->modify('-1 day')->format('Y-m-d');
    }

    private function markCancelled(WfoHometownRequest $request): void
    {
        $request->setStatus(WfoHometownRequest::STATUS_CANCELLED);
        $request->setCancelledBy($this->getUserReference());
        $request->setCancelledAt($this->getWfoClock()->nowUtc());
    }

    private function touch(WfoHometownRequest $request): void
    {
        $request->setUpdatedAt($this->getWfoClock()->nowUtc());
        $request->setUpdatedBy($this->getUserReference());
    }

    private function writeHistory(WfoHometownRequest $request, string $action, ?array $old): void
    {
        $this->getWfoHistoryService()->record(
            self::HISTORY_ENTITY,
            $request->getId(),
            $request->getEmployee()->getEmpNumber(),
            $action,
            $old,
            $this->getSnapshot($request)
        );
    }

    private function getSnapshot(WfoHometownRequest $request): array
    {
        return [
            'fromDate' => $request->getFromDate()->format('Y-m-d'),
            'toDate' => $request->getToDate()->format('Y-m-d'),
            'requestedFrom' => $request->getRequestedFrom()->format('Y-m-d'),
            'requestedTo' => $request->getRequestedTo()->format('Y-m-d'),
            'homeTown' => $request->getHomeTown(),
            'reason' => $request->getReason(),
            'status' => $request->getStatus(),
            'source' => $request->getSource(),
            'consulted' => $request->getConsulted(),
            'decisionComment' => $request->getDecisionComment(),
            'managerComments' => $request->getManagerComments(),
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
