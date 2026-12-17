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
