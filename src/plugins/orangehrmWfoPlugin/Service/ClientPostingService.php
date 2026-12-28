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
use DateTimeInterface;
use InvalidArgumentException;
use OrangeHRM\Core\Api\V2\Exception\ForbiddenException;
use OrangeHRM\Core\Api\V2\Exception\InvalidParamException;
use OrangeHRM\Core\Api\V2\Exception\RecordNotFoundException;
use OrangeHRM\Core\Traits\Auth\AuthUserTrait;
use OrangeHRM\Core\Traits\ORM\EntityManagerHelperTrait;
use OrangeHRM\Entity\User;
use OrangeHRM\Entity\WfoClientPosting;
use OrangeHRM\Entity\WfoHistory;
use OrangeHRM\Wfo\Dao\WfoEmployeeSetupDao;
use OrangeHRM\Wfo\Traits\Service\EvaluateAfterWriteTrait;
use OrangeHRM\Wfo\Traits\Service\WfoClockTrait;
use Throwable;

/**
 * Fork patch (WFO)
 * Client postings: the employee is exempt from WFO for the posting's dates. WfoHr only (data group
 * apiv2_wfo_client_postings); nobody may create, end or delete their own posting. One employee's postings can't
 * overlap. Each write evaluates the employee after it commits.
 */
class ClientPostingService
{
    use AuthUserTrait;
    use EntityManagerHelperTrait;
    use EvaluateAfterWriteTrait;
    use WfoClockTrait;

    public const HISTORY_ENTITY = 'client_posting';
    public const CLIENT_NAME_MAX_LENGTH = 100;
    public const NOTE_MAX_LENGTH = 255;
    public const SOURCE_UPLOAD = 'upload';
    // What an upload row does to an existing posting it overlaps
    public const OVERWRITE_DELETE = 'DELETE';
    public const OVERWRITE_END = 'END';
    public const OVERWRITE_START = 'START';
    public const OVERWRITE_SPLIT = 'SPLIT';
    public const STATUSES = ['current', 'upcoming', 'past', 'all'];

    private ?WfoEmployeeSetupDao $wfoEmployeeSetupDao = null;
    private ?WfoHistoryService $wfoHistoryService = null;
    private ?WfoEmployeeLock $wfoEmployeeLock = null;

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

    /**
     * @return WfoClientPosting[] newest first
     */
    public function getPostings(int $empNumber): array
    {
        return $this->getWfoEmployeeSetupDao()->getPostings($empNumber);
    }

    /**
     * @param int|null $empNumber null lists every employee's postings
     * @param string $status current|upcoming|past|all, by the WFO calendar date
     * @return WfoClientPosting[] newest from date first
     */
    public function getPostingList(?int $empNumber, string $status, int $limit, int $offset): array
    {
        return $this->getWfoEmployeeSetupDao()->getPostingList(
            $empNumber,
            $status,
            $this->getWfoClock()->today(),
            $limit,
            $offset
        );
    }

    public function countPostings(?int $empNumber, string $status): int
    {
        return $this->getWfoEmployeeSetupDao()->getPostingCount($empNumber, $status, $this->getWfoClock()->today());
    }

    /**
     * @throws RecordNotFoundException
     */
    public function getPosting(int $id): WfoClientPosting
    {
        return $this->getWfoEmployeeSetupDao()->getPostingById($id) ?? throw new RecordNotFoundException();
    }

    /**
     * @param DateTimeInterface|null $to null while open-ended
     * @throws ForbiddenException|InvalidParamException
     */
    public function create(
        int $empNumber,
        DateTimeInterface $from,
        ?DateTimeInterface $to,
        string $clientName,
        ?string $note
    ): WfoClientPosting {
        $this->assertNotOwnRecord($empNumber);
        $dao = $this->getWfoEmployeeSetupDao();
        $employee = $dao->getEmployee($empNumber);
        if ($employee === null) {
            throw $this->invalidParam('empNumber', 'No such employee');
        }
        $clientName = trim($clientName);
        if ($clientName === '' || mb_strlen($clientName) > self::CLIENT_NAME_MAX_LENGTH) {
            throw $this->invalidParam('clientName', 'The client name is required (at most 100 characters)');
        }
        $from = new DateTime($from->format('Y-m-d'));
        $to = $to === null ? null : new DateTime($to->format('Y-m-d'));
        $this->assertToNotBeforeFrom($from, $to);

        $posting = $this->getWfoEmployeeLock()->run(
            $empNumber,
            function () use ($dao, $employee, $from, $to, $clientName, $note) {
                if ($dao->getPostingsOverlapping($employee->getEmpNumber(), $from, $to) !== []) {
                    throw $this->invalidParam('fromDate', 'The posting overlaps another posting of the employee');
                }
                $posting = new WfoClientPosting();
                $posting->setEmployee($employee);
                $posting->setFromDate($from);
                $posting->setToDate($to);
                $posting->setClientName($clientName);
                $posting->setNote($note);
                $posting->setCreatedAt($this->getWfoClock()->nowUtc());
                $posting->setCreatedBy($this->getUserReference());
                $dao->savePosting($posting);
                $this->record($posting, WfoHistory::ACTION_CREATE, null, $this->getSnapshot($posting));
                return $posting;
            }
        );
        $this->evaluateAfterWrite([$empNumber]);
        return $posting;
    }

    /**
     * Sets the posting's last day
     * @throws ForbiddenException|InvalidParamException|RecordNotFoundException
     */
    public function end(int $id, DateTimeInterface $to): void
    {
        $posting = $this->getPosting($id);
        $empNumber = $posting->getEmployee()->getEmpNumber();
        $this->assertNotOwnRecord($empNumber);
        $to = new DateTime($to->format('Y-m-d'));
        $this->assertToNotBeforeFrom($posting->getFromDate(), $to);

        $this->getWfoEmployeeLock()->run($empNumber, function () use ($posting, $empNumber, $to): void {
            $dao = $this->getWfoEmployeeSetupDao();
            if ($dao->getPostingsOverlapping($empNumber, $posting->getFromDate(), $to, $posting->getId()) !== []) {
                throw $this->invalidParam('toDate', 'The posting would overlap another posting of the employee');
            }
            $old = $this->getSnapshot($posting);
            $posting->setToDate($to);
            $posting->setUpdatedAt($this->getWfoClock()->nowUtc());
            $posting->setUpdatedBy($this->getUserReference());
            $dao->savePosting($posting);
            $this->record($posting, WfoHistory::ACTION_UPDATE, $old, $this->getSnapshot($posting));
        });
        $this->evaluateAfterWrite([$empNumber]);
    }

    /**
     * @throws ForbiddenException|RecordNotFoundException
     */
    public function delete(int $id): void
    {
        $posting = $this->getPosting($id);
        $empNumber = $posting->getEmployee()->getEmpNumber();
        $this->assertNotOwnRecord($empNumber);

        $this->getWfoEmployeeLock()->run($empNumber, function () use ($posting): void {
            $snapshot = $this->getSnapshot($posting);
            $id = $posting->getId();
            $empNumber = $posting->getEmployee()->getEmpNumber();
            $this->getWfoEmployeeSetupDao()->deletePosting($posting);
            $this->getWfoHistoryService()->record(
                self::HISTORY_ENTITY,
                $id,
                $empNumber,
                WfoHistory::ACTION_DELETE,
                $snapshot,
                null
            );
        });
        $this->evaluateAfterWrite([$empNumber]);
    }

    /**
     * Deletes all or none, then evaluates the employees once
     * @param int[] $ids
     * @throws ForbiddenException|RecordNotFoundException
     */
    public function deletePostings(array $ids): void
    {
        $empNumbers = [];
        $this->beginTransaction();
        try {
            foreach ($ids as $id) {
                $empNumbers[] = $this->getPosting($id)->getEmployee()->getEmpNumber();
                $this->delete($id);
            }
            $this->commitTransaction();
        } catch (Throwable $e) {
            $this->rollBackTransaction();
            throw $e;
        }
        $this->evaluateAfterWrite(array_values(array_unique($empNumbers)));
    }

    /**
     * What a new posting from..to does to the existing postings it overlaps: it wins for its own dates only.
     * DELETE: inside the new dates; END: starts before, ends the day before From; START: runs past To, starts the
     * day after To; SPLIT: the new posting is inside it: ends the day before From, and a copy runs from the day after
     * To to its old end (open-ended stays open-ended).
     * @param WfoClientPosting[] $postings
     * @param string $from Y-m-d
     * @param string $to Y-m-d
     * @return array{posting: WfoClientPosting, action: string, endDate: ?string, startDate: ?string}[]
     */
    public function planOverwrites(array $postings, string $from, string $to): array
    {
        $dayBefore = (new DateTime($from))->modify('-1 day')->format('Y-m-d');
        $dayAfter = (new DateTime($to))->modify('+1 day')->format('Y-m-d');
        $steps = [];
        foreach ($postings as $posting) {
            $pFrom = $posting->getFromDate()->format('Y-m-d');
            $pTo = $posting->getToDate()?->format('Y-m-d');
            if ($pFrom > $to || ($pTo !== null && $pTo < $from)) {
                continue;
            }
            $startsBefore = $pFrom < $from;
            $endsAfter = $pTo === null || $pTo > $to;
            if ($startsBefore && $endsAfter) {
                $steps[] = ['posting' => $posting, 'action' => self::OVERWRITE_SPLIT, 'endDate' => $dayBefore, 'startDate' => $dayAfter];
            } elseif ($startsBefore) {
                $steps[] = ['posting' => $posting, 'action' => self::OVERWRITE_END, 'endDate' => $dayBefore, 'startDate' => null];
            } elseif ($endsAfter) {
                $steps[] = ['posting' => $posting, 'action' => self::OVERWRITE_START, 'endDate' => null, 'startDate' => $dayAfter];
            } else {
                $steps[] = ['posting' => $posting, 'action' => self::OVERWRITE_DELETE, 'endDate' => null, 'startDate' => null];
            }
        }
        return $steps;
    }

    /**
     * Saves one row of a client postings upload: the new posting wins for its own dates (see planOverwrites()),
     * under the employee lock, each change audited with source 'upload'. The caller evaluates.
     * @param string $from Y-m-d
     * @param string $to Y-m-d
     * @return array{clientName: string, fromDate: string, toDate: ?string, action: string, endDate: ?string,
     *     startDate: ?string}[] the existing postings changed
     * @throws ForbiddenException|InvalidParamException
     */
    public function saveUploadedPosting(int $empNumber, string $from, string $to, string $clientName, ?string $note): array
    {
        $this->assertNotOwnRecord($empNumber);
        $dao = $this->getWfoEmployeeSetupDao();
        $employee = $dao->getEmployee($empNumber);
        if ($employee === null) {
            throw $this->invalidParam('empNumber', 'No such employee');
        }
        $clientName = trim($clientName);
        if ($clientName === '' || mb_strlen($clientName) > self::CLIENT_NAME_MAX_LENGTH) {
            throw $this->invalidParam('clientName', 'The client name is required (at most 100 characters)');
        }
        $note = $note === null || trim($note) === '' ? null : trim($note);
        if ($note !== null && mb_strlen($note) > self::NOTE_MAX_LENGTH) {
            throw $this->invalidParam('note', 'The note can have at most 255 characters');
        }
        $fromDate = new DateTime($from);
        $toDate = new DateTime($to);
        $this->assertToNotBeforeFrom($fromDate, $toDate);
        $origin = ['source' => self::SOURCE_UPLOAD];

        return $this->getWfoEmployeeLock()->run(
            $empNumber,
            function () use ($dao, $employee, $from, $to, $fromDate, $toDate, $clientName, $note, $origin): array {
                $done = [];
                $steps = $this->planOverwrites(
                    $dao->getPostingsOverlapping($employee->getEmpNumber(), $fromDate, $toDate),
                    $from,
                    $to
                );
                foreach ($steps as $step) {
                    $posting = $step['posting'];
                    $old = $this->getSnapshot($posting);
                    $done[] = [
                        'clientName' => $posting->getClientName(),
                        'fromDate' => $old['fromDate'],
                        'toDate' => $old['toDate'],
                        'action' => $step['action'],
                        'endDate' => $step['endDate'],
                        'startDate' => $step['startDate'],
                    ];
                    if ($step['action'] === self::OVERWRITE_DELETE) {
                        $id = $posting->getId();
                        $dao->deletePosting($posting);
                        $this->getWfoHistoryService()->record(
                            self::HISTORY_ENTITY,
                            $id,
                            $employee->getEmpNumber(),
                            WfoHistory::ACTION_DELETE,
                            $old + $origin,
                            null
                        );
                        continue;
                    }
                    $oldTo = $posting->getToDate();
                    if ($step['endDate'] !== null) {
                        $posting->setToDate(new DateTime($step['endDate']));
                    } else {
                        $posting->setFromDate(new DateTime($step['startDate']));
                    }
                    $this->touch($posting);
                    $dao->savePosting($posting);
                    $this->record($posting, WfoHistory::ACTION_UPDATE, $old, $this->getSnapshot($posting) + $origin);
                    if ($step['action'] === self::OVERWRITE_SPLIT) {
                        $rest = (new WfoClientPosting())
                            ->setEmployee($employee)
                            ->setFromDate(new DateTime($step['startDate']))
                            ->setToDate($oldTo === null ? null : new DateTime($oldTo->format('Y-m-d')))
                            ->setClientName($posting->getClientName())
                            ->setNote($posting->getNote());
                        $rest->setCreatedAt($this->getWfoClock()->nowUtc());
                        $rest->setCreatedBy($this->getUserReference());
                        $dao->savePosting($rest);
                        $this->record($rest, WfoHistory::ACTION_CREATE, null, $this->getSnapshot($rest) + $origin);
                    }
                }
                $posting = (new WfoClientPosting())
                    ->setEmployee($employee)
                    ->setFromDate($fromDate)
                    ->setToDate($toDate)
                    ->setClientName($clientName)
                    ->setNote($note);
                $posting->setCreatedAt($this->getWfoClock()->nowUtc());
                $posting->setCreatedBy($this->getUserReference());
                $dao->savePosting($posting);
                $this->record($posting, WfoHistory::ACTION_CREATE, null, $this->getSnapshot($posting) + $origin);
                return $done;
            }
        );
    }

    private function touch(WfoClientPosting $posting): void
    {
        $posting->setUpdatedAt($this->getWfoClock()->nowUtc());
        $posting->setUpdatedBy($this->getUserReference());
    }

    private function assertNotOwnRecord(int $empNumber): void
    {
        if ($this->getAuthUser()->getEmpNumber() === $empNumber) {
            throw new ForbiddenException(AssignmentService::SELF_CHANGE_MESSAGE);
        }
    }

    private function assertToNotBeforeFrom(DateTimeInterface $from, ?DateTimeInterface $to): void
    {
        if ($to !== null && $to->format('Y-m-d') < $from->format('Y-m-d')) {
            throw $this->invalidParam('toDate', 'The to date can not be before the from date');
        }
    }

    private function record(WfoClientPosting $posting, string $action, ?array $old, ?array $new): void
    {
        $this->getWfoHistoryService()->record(
            self::HISTORY_ENTITY,
            $posting->getId(),
            $posting->getEmployee()->getEmpNumber(),
            $action,
            $old,
            $new
        );
    }

    private function getSnapshot(WfoClientPosting $posting): array
    {
        return [
            'fromDate' => $posting->getFromDate()->format('Y-m-d'),
            'toDate' => $posting->getToDate() === null ? null : $posting->getToDate()->format('Y-m-d'),
            'clientName' => $posting->getClientName(),
            'note' => $posting->getNote(),
        ];
    }

    private function getUserReference(): ?User
    {
        $userId = $this->getAuthUser()->getUserId();
        return $userId === null ? null : $this->getReference(User::class, $userId);
    }

    private function invalidParam(string $key, string $message): InvalidParamException
    {
        return new InvalidParamException([$key => new InvalidArgumentException($message)]);
    }
}
