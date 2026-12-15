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
use OrangeHRM\Entity\WfoCorrection;
use OrangeHRM\Entity\WfoHistory;
use OrangeHRM\Wfo\Dao\WfoEmployeeSetupDao;
use OrangeHRM\Wfo\Traits\Service\EvaluateAfterWriteTrait;
use OrangeHRM\Wfo\Traits\Service\WfoClockTrait;
use Throwable;

/**
 * Fork patch (WFO)
 * Corrections (FR-4.5): WfoHr marks a past or today's day "in office" or "not in office" for WFO, with a reason;
 * the correction wins over presence. One per employee and date. WfoHr only (data group apiv2_wfo_corrections);
 * nobody may correct their own days (T-R25). Each write evaluates the employee after it commits.
 */
class CorrectionService
{
    use AuthUserTrait;
    use EntityManagerHelperTrait;
    use EvaluateAfterWriteTrait;
    use WfoClockTrait;

    public const HISTORY_ENTITY = 'correction';
    public const REASON_MAX_LENGTH = 255;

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
     * @return WfoCorrection[] newest first
     */
    public function getCorrections(
        int $empNumber,
        ?DateTimeInterface $from = null,
        ?DateTimeInterface $to = null
    ): array {
        return $this->getWfoEmployeeSetupDao()->getCorrections($empNumber, $from, $to);
    }

    /**
     * Adds the correction, or replaces the employee's correction on the same date, and records it
     * @throws ForbiddenException|InvalidParamException
     */
    public function save(int $empNumber, DateTimeInterface $date, bool $present, string $reason): WfoCorrection
    {
        $this->assertNotOwnRecord($empNumber);
        $dao = $this->getWfoEmployeeSetupDao();
        $employee = $dao->getEmployee($empNumber);
        if ($employee === null) {
            throw $this->invalidParam('empNumber', 'No such employee');
        }
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > self::REASON_MAX_LENGTH) {
            throw $this->invalidParam('reason', 'The reason is required (at most 255 characters)');
        }
        $date = new DateTime($date->format('Y-m-d'));
        if ($date->format('Y-m-d') > $this->getWfoClock()->today()->format('Y-m-d')) {
            throw $this->invalidParam('date', 'A future date can not be corrected');
        }

        $correction = $this->getWfoEmployeeLock()->run(
            $empNumber,
            function () use ($dao, $employee, $date, $present, $reason) {
                $correction = $dao->getCorrectionOn($employee->getEmpNumber(), $date);
                $old = null;
                $action = WfoHistory::ACTION_CREATE;
                if ($correction === null) {
                    $correction = new WfoCorrection();
                    $correction->setEmployee($employee);
                    $correction->setDate($date);
                    $correction->setCreatedAt($this->getWfoClock()->nowUtc());
                    $correction->setCreatedBy($this->getUserReference());
                } else {
                    $old = $this->getSnapshot($correction);
                    $action = WfoHistory::ACTION_UPDATE;
                    $correction->setUpdatedAt($this->getWfoClock()->nowUtc());
                    $correction->setUpdatedBy($this->getUserReference());
                }
                $correction->setPresent($present);
                $correction->setReason($reason);
                $dao->saveCorrection($correction);
                $this->record($correction, $action, $old, $this->getSnapshot($correction));
                return $correction;
            }
        );
        $this->evaluateAfterWrite([$empNumber]);
        return $correction;
    }

    /**
     * Deletes all or none, then evaluates the employees once
     * @param int[] $ids
     * @throws ForbiddenException|RecordNotFoundException
     */
    public function deleteCorrections(array $ids): void
    {
        $dao = $this->getWfoEmployeeSetupDao();
        $empNumbers = [];
        $this->beginTransaction();
        try {
            foreach ($ids as $id) {
                $correction = $dao->getCorrectionById($id) ?? throw new RecordNotFoundException();
                $empNumber = $correction->getEmployee()->getEmpNumber();
                $this->assertNotOwnRecord($empNumber);
                $this->getWfoEmployeeLock()->run($empNumber, function () use ($dao, $correction, $empNumber): void {
                    $snapshot = $this->getSnapshot($correction);
                    $id = $correction->getId();
                    $dao->deleteCorrection($correction);
                    $this->getWfoHistoryService()->record(
                        self::HISTORY_ENTITY,
                        $id,
                        $empNumber,
                        WfoHistory::ACTION_DELETE,
                        $snapshot,
                        null
                    );
                });
                $empNumbers[] = $empNumber;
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

    private function record(WfoCorrection $correction, string $action, ?array $old, ?array $new): void
    {
        $this->getWfoHistoryService()->record(
            self::HISTORY_ENTITY,
            $correction->getId(),
            $correction->getEmployee()->getEmpNumber(),
            $action,
            $old,
            $new
        );
    }

    private function getSnapshot(WfoCorrection $correction): array
    {
        return [
            'date' => $correction->getDate()->format('Y-m-d'),
            'present' => $correction->isPresent(),
            'reason' => $correction->getReason(),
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
