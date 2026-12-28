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
use OrangeHRM\Core\Traits\Auth\AuthUserTrait;
use OrangeHRM\Core\Traits\ORM\EntityManagerHelperTrait;
use OrangeHRM\Entity\User;
use OrangeHRM\Entity\WfoHistory;
use OrangeHRM\Entity\WfoPolicyVersion;
use OrangeHRM\Entity\WfoSchedule;
use OrangeHRM\Entity\WfoScheduleUpload;
use OrangeHRM\Entity\WorkWeek;
use OrangeHRM\Wfo\Dao\WfoEmployeeSetupDao;
use OrangeHRM\Wfo\Traits\Service\EvaluateAfterWriteTrait;
use OrangeHRM\Wfo\Traits\Service\PolicyServiceTrait;
use OrangeHRM\Wfo\Traits\Service\WfoClockTrait;

/**
 * Fork patch (WFO)
 * Fixed weekdays for employees on a FIXED policy. WfoHr only (data group apiv2_wfo_schedules); nobody may change
 * their own schedule. A schedule stays in force until a later one starts; one on the same date replaces it.
 */
class ScheduleService
{
    use AuthUserTrait;
    use EntityManagerHelperTrait;
    use EvaluateAfterWriteTrait;
    use PolicyServiceTrait;
    use WfoClockTrait;

    public const HISTORY_ENTITY = 'schedule';
    public const REMARK_MAX_LENGTH = 255;
    private const MESSAGE_NOT_FIXED = 'The employee is not on a fixed-weekdays policy on this date';

    private const WORK_WEEK_GETTERS = [
        'Mon' => 'getMonday',
        'Tue' => 'getTuesday',
        'Wed' => 'getWednesday',
        'Thu' => 'getThursday',
        'Fri' => 'getFriday',
        'Sat' => 'getSaturday',
        'Sun' => 'getSunday',
    ];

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
     * @return WfoSchedule[] newest first
     */
    public function getSchedules(int $empNumber): array
    {
        return $this->getWfoEmployeeSetupDao()->getSchedules($empNumber);
    }

    /**
     * The date must be a Monday and the employee's assignment on it a FIXED policy. The weekdays must number the
     * version's required days, each a full working day of the organisation's work week.
     * The remark (an edit) and upload (an upload) record where the schedule came from; a same-date replace overwrites both.
     * @param string[] $weekdays e.g. ['Tue', 'Thu']
     * @throws ForbiddenException|InvalidParamException
     */
    public function save(
        int $empNumber,
        array $weekdays,
        DateTimeInterface $effectiveFrom,
        ?string $remark = null,
        ?WfoScheduleUpload $upload = null
    ): WfoSchedule {
        if ($this->getAuthUser()->getEmpNumber() === $empNumber) {
            throw new ForbiddenException(AssignmentService::SELF_CHANGE_MESSAGE);
        }
        $dao = $this->getWfoEmployeeSetupDao();
        $employee = $dao->getEmployee($empNumber);
        if ($employee === null) {
            throw $this->invalidParam('empNumber', 'No such employee');
        }
        foreach ($weekdays as $name) {
            if (!in_array($name, WfoSchedule::WEEKDAY_NAMES, true)) {
                throw $this->invalidParam('weekdays', 'Unknown weekday');
            }
        }
        $date = new DateTime($effectiveFrom->format('Y-m-d'));
        if ($date->format('N') !== '1') {
            throw $this->invalidParam('effectiveFrom', 'A schedule must start on a Monday');
        }
        $remark = $remark === null ? null : trim($remark);
        if ($remark === '') {
            $remark = null;
        }
        if ($remark !== null && mb_strlen($remark) > self::REMARK_MAX_LENGTH) {
            throw $this->invalidParam('remark', 'Remark can be at most ' . self::REMARK_MAX_LENGTH . ' characters');
        }

        $schedule = $this->getWfoEmployeeLock()->run($empNumber, function () use ($dao, $employee, $weekdays, $date, $remark, $upload) {
            $message = $this->checkWeekdays($employee->getEmpNumber(), $weekdays, $date);
            if ($message !== null) {
                throw $this->weekdaysError($message);
            }
            $schedule = $dao->getScheduleFrom($employee->getEmpNumber(), $date);
            $old = null;
            $action = WfoHistory::ACTION_CREATE;
            if ($schedule === null) {
                $schedule = new WfoSchedule();
                $schedule->setEmployee($employee);
                $schedule->setEffectiveFrom($date);
                $schedule->setCreatedAt($this->getWfoClock()->nowUtc());
                $schedule->setCreatedBy($this->getUserReference());
            } else {
                $old = $this->getSnapshot($schedule);
                $action = WfoHistory::ACTION_UPDATE;
                $schedule->setUpdatedAt($this->getWfoClock()->nowUtc());
                $schedule->setUpdatedBy($this->getUserReference());
            }
            $schedule->setWeekdays(WfoSchedule::weekdaysFromNames($weekdays));
            $schedule->setRemark($remark);
            $schedule->setUpload($upload);
            $dao->saveSchedule($schedule);
            $this->getWfoHistoryService()->record(
                self::HISTORY_ENTITY,
                $schedule->getId(),
                $employee->getEmpNumber(),
                $action,
                $old,
                $this->getSnapshot($schedule)
            );
            return $schedule;
        });
        $this->evaluateAfterWrite([$empNumber]);
        return $schedule;
    }

    /**
     * The message for the first reason the weekdays can't be set on the date, or null when they can
     * @param string[] $weekdays
     */
    public function checkWeekdays(int $empNumber, array $weekdays, DateTimeInterface $date): ?string
    {
        $date = new DateTime($date->format('Y-m-d'));
        $assignment = $this->getWfoEmployeeSetupDao()->getAssignmentOn($empNumber, $date);
        $version = $assignment === null || $assignment->getPolicy() === null
            ? null
            : $this->getPolicyService()->getWfoPolicyDao()->getPolicyVersionOn($assignment->getPolicy()->getId(), $date);
        if ($version === null || $version->getScheduleType() !== WfoPolicyVersion::SCHEDULE_TYPE_FIXED) {
            $type = match (true) {
                $assignment === null => 'No policy',
                $assignment->getPolicy() === null => 'Exempt',
                $version === null => 'No policy',
                $version->getScheduleType() === WfoPolicyVersion::SCHEDULE_TYPE_FLEX => 'Flexible',
                default => 'Block',
            };
            return self::MESSAGE_NOT_FIXED . " ($type)";
        }

        $weekdays = array_values(array_unique($weekdays));
        foreach ($weekdays as $name) {
            if (!in_array($name, WfoSchedule::WEEKDAY_NAMES, true)) {
                return "Unknown weekday '$name'";
            }
        }
        if (count($weekdays) !== $version->getRequiredDays()) {
            return 'Choose exactly ' . $version->getRequiredDays() . ' weekdays';
        }
        $workWeek = $this->getWfoEmployeeSetupDao()->getWorkWeek();
        foreach ($weekdays as $name) {
            $getter = self::WORK_WEEK_GETTERS[$name];
            if ($workWeek === null || $workWeek->$getter() !== WorkWeek::WORKWEEK_LENGTH_FULL_DAY) {
                return "$name is not a full working day";
            }
        }
        return null;
    }

    private function weekdaysError(string $message): InvalidParamException
    {
        return $this->invalidParam(str_starts_with($message, self::MESSAGE_NOT_FIXED) ? 'effectiveFrom' : 'weekdays', $message);
    }

    private function getSnapshot(WfoSchedule $schedule): array
    {
        return [
            'effectiveFrom' => $schedule->getEffectiveFrom()->format('Y-m-d'),
            'weekdays' => $schedule->getWeekdayNames(),
            'remark' => $schedule->getRemark(),
            'uploadId' => $schedule->getUpload()?->getId(),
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
