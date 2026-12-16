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

namespace OrangeHRM\Attendance\Api;

use DateTime;
use DateTimeZone;
use Exception;
use OrangeHRM\Attendance\Exception\AttendanceServiceException;
use OrangeHRM\Attendance\Traits\Service\AttendanceServiceTrait;
use OrangeHRM\Core\Api\CommonParams;
use OrangeHRM\Core\Api\V2\Exception\ForbiddenException;
use OrangeHRM\Core\Api\V2\Validator\ParamRuleCollection;
use OrangeHRM\Core\Traits\Auth\AuthUserTrait;
use OrangeHRM\Core\Traits\Service\NumberHelperTrait;
use OrangeHRM\Entity\AttendanceRecord;
use OrangeHRM\Entity\WorkflowStateMachine;

class MyAttendanceRecordAPI extends EmployeeAttendanceRecordAPI
{
    use AttendanceServiceTrait;
    use AuthUserTrait;
    use NumberHelperTrait;

    public const MOBILE_USER_AGENT_PATTERN =
        '/Mobi|Android|iPhone|iPod|iPad|Windows Phone|Opera Mini|IEMobile|BlackBerry|webOS/i';

    // Fork patch (back-dated punch out): set by extractPunchOutDateTime()
    private bool $punchOutBackDated = false;

    /**
     * @inheritDoc
     */
    protected function getEmpNumber(): int
    {
        return $this->getAuthUser()->getEmpNumber();
    }

    /**
     * @inheritDoc
     */
    public function getValidationRuleForGetAll(): ParamRuleCollection
    {
        $paramRuleCollection = parent::getValidationRuleForGetAll();
        $paramRuleCollection->removeParamValidation(CommonParams::PARAMETER_EMP_NUMBER);
        return $paramRuleCollection;
    }

    /**
     * @inheritDoc
     */
    protected function extractPunchDateTime(string $dateTime, float $timezoneOffset): DateTime
    {
        $timezone = $this->getDateTimeHelper()->getTimezoneByTimezoneOffset($timezoneOffset);
        $userDateTime = new DateTime($dateTime, $timezone);
        //user can change current time config disabled and system generated date time is not valid
        if (!$this->getAttendanceService()->canUserChangeCurrentTime() && !$this->isCurrantDateTimeValid(
            $dateTime,
            $timezone
        )) {
            throw AttendanceServiceException::invalidDateTime();
        }
        return $userDateTime;
    }

    /**
     * Fork patch (back-dated punch out): an own punch out is never in the future. When the open punch in is from an
     * earlier day, any time after the punch in may be entered, even when users can't change the current time.
     * @inheritDoc
     */
    protected function extractPunchOutDateTime(
        string $dateTime,
        float $timezoneOffset,
        AttendanceRecord $punchInRecord
    ): DateTime {
        $timezone = $this->getDateTimeHelper()->getTimezoneByTimezoneOffset($timezoneOffset);
        $this->punchOutBackDated = $this->isPunchInFromEarlierDay($punchInRecord, $timezone);
        if (!$this->punchOutBackDated) {
            $punchOutDateTime = $this->extractPunchDateTime($dateTime, $timezoneOffset);
            $this->throwIfPunchOutInFuture($punchOutDateTime);
            return $punchOutDateTime;
        }

        $punchOutDateTime = new DateTime($dateTime, $timezone);
        $this->throwIfPunchOutInFuture($punchOutDateTime);
        $punchInUtcDateTime = $punchInRecord->getDecorator()->getPunchInUTCDateTime();
        if ($punchOutDateTime->getTimestamp() <= $punchInUtcDateTime->getTimestamp()) {
            throw AttendanceServiceException::punchOutTimeBehindThanPunchInTime();
        }
        return $punchOutDateTime;
    }

    /**
     * Fork patch (back-dated punch out): the punch in's date where it was punched in, against today where the punch
     * out is sent from
     */
    private function isPunchInFromEarlierDay(AttendanceRecord $punchInRecord, DateTimeZone $punchOutTimezone): bool
    {
        $today = $this->getDateTimeHelper()->getNow()->setTimezone($punchOutTimezone)->format('Y-m-d');
        return $punchInRecord->getPunchInUserTime()->format('Y-m-d') < $today;
    }

    /**
     * Fork patch (back-dated punch out): the usual 180 seconds of clock difference are allowed
     * @throws AttendanceServiceException
     */
    private function throwIfPunchOutInFuture(DateTime $punchOutDateTime): void
    {
        if ($punchOutDateTime->getTimestamp() - $this->getDateTimeHelper()->getNow()->getTimestamp() > 180) {
            throw AttendanceServiceException::punchOutInFuture();
        }
    }

    /**
     * Fork patch (back-dated punch out): only a back-dated punch out's time is entered by the employee; more than
     * 180 seconds before now tells it from one entered as the current time. Same-day punch outs stay unmarked.
     * @inheritDoc
     */
    protected function isPunchOutTimeEntered(DateTime $punchOutUtcDateTime): bool
    {
        return $this->punchOutBackDated
            && $this->getDateTimeHelper()->getNow()->getTimestamp() - $punchOutUtcDateTime->getTimestamp() > 180;
    }

    /**
     * If the configuration disabled for users to edit the date time, we should check the user provided timestamp with the
     * exact timestamp in the user's timezone. Those two should be same if the user provides true data. The margin of error
     * can be +/- 180 seconds
     * @param string $dateTime
     * @param DateTimeZone $timezone
     * @return bool
     * @throws Exception
     */
    protected function isCurrantDateTimeValid(string $dateTime, DateTimeZone $timezone): bool
    {
        $currentDateTime = $this->getDateTimeHelper()->getNow($timezone);
        $userProvidedDateTime = new DateTime($dateTime, $timezone);
        $dateTimeDifference = $currentDateTime->getTimestamp() - $userProvidedDateTime->getTimestamp();
        return ($dateTimeDifference < 180 && $dateTimeDifference > -180);
    }

    /**
     * @param array $allowedActions
     * @return void
     */
    protected function userAllowedPunchInActions(array $allowedActions): void
    {
        $this->throwIfMobileBrowser();
        $allowed = in_array(
            WorkflowStateMachine::ATTENDANCE_ACTION_EDIT_PUNCH_TIME,
            $allowedActions
        );
    }

    /**
     * @param array $allowedActions
     * @return void
     */
    protected function userAllowedPunchOutActions(array $allowedActions): void
    {
        $this->throwIfMobileBrowser();
        $allowed = in_array(
            WorkflowStateMachine::ATTENDANCE_ACTION_EDIT_PUNCH_TIME,
            $allowedActions
        );
    }

    /**
     * Fork patch: no punch in/out from phone or tablet browsers (by User-Agent, so best effort)
     * @throws ForbiddenException
     */
    private function throwIfMobileBrowser(): void
    {
        $userAgent = (string)$this->getRequest()->getHttpRequest()->headers->get('User-Agent');
        if (preg_match(self::MOBILE_USER_AGENT_PATTERN, $userAgent) === 1) {
            throw $this->getForbiddenException('Punch in/out is not allowed from mobile devices');
        }
    }
}
