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

namespace OrangeHRM\Leave\Service;

use DateTime;
use OrangeHRM\Entity\Leave;
use OrangeHRM\Entity\OptionalHoliday;
use OrangeHRM\Leave\Dao\OptionalHolidayDao;
use OrangeHRM\Leave\Traits\Service\HolidayServiceTrait;
use OrangeHRM\Leave\Traits\Service\LeavePolicyServiceTrait;

/**
 * Fork patch (leave policy): declared optional holidays. They never count as holidays in leave
 * length, attendance or accrual calculations; they only decide on which dates the optional holiday
 * leave type may be taken. See docs/fork-leave-policy.md
 */
class OptionalHolidayService
{
    use HolidayServiceTrait;
    use LeavePolicyServiceTrait;

    public const SERVICE_ID = 'leave.optional_holiday_service';
    public const VALIDATION_CLASH = 'optionalHolidayClash';

    private ?OptionalHolidayDao $optionalHolidayDao = null;

    /**
     * @return OptionalHolidayDao
     */
    public function getOptionalHolidayDao(): OptionalHolidayDao
    {
        return $this->optionalHolidayDao ??= new OptionalHolidayDao();
    }

    /**
     * O1: a date holds either one org-wide optional holiday or at most one per location, never both.
     *
     * @param OptionalHoliday $optionalHoliday
     * @return string|null null when valid, else self::VALIDATION_CLASH
     */
    public function validateOptionalHoliday(OptionalHoliday $optionalHoliday): ?string
    {
        $same = $this->getOptionalHolidayDao()->getSameDateOptionalHolidays(
            $optionalHoliday->getDate(),
            $optionalHoliday->getId()
        );
        foreach ($same as $existing) {
            if ($optionalHoliday->getDecorator()->isOrgWide()
                || $existing->getDecorator()->isOrgWide()
                || $existing->getLocation()->getId() === $optionalHoliday->getLocation()->getId()) {
                return self::VALIDATION_CLASH;
            }
        }
        return null;
    }

    /**
     * Dates (Y-m-d) in the range holding an optional holiday effective for the employee
     * (org-wide plus the employee's location).
     *
     * @param int $empNumber
     * @param DateTime $fromDate
     * @param DateTime $toDate
     * @return string[]
     */
    public function getOptionalHolidayDatesForEmployee(int $empNumber, DateTime $fromDate, DateTime $toDate): array
    {
        return $this->getOptionalHolidayDao()->getEffectiveOptionalHolidayDates(
            $fromDate,
            $toDate,
            $this->getHolidayService()->getEmployeeLocationId($empNumber)
        );
    }

    /**
     * Effective optional holidays of the employee in the range with a status for the picker.
     *
     * @param int $empNumber
     * @param DateTime $from
     * @param DateTime $to
     * @param DateTime $today
     * @return array<array{id: int, date: string, name: string, status: string}>
     */
    public function getOptionalHolidayPicks(int $empNumber, DateTime $from, DateTime $to, DateTime $today): array
    {
        $holidays = $this->getOptionalHolidayDao()->getEffectiveOptionalHolidays(
            $from,
            $to,
            $this->getHolidayService()->getEmployeeLocationId($empNumber)
        );
        $leaveTypeId = $this->getLeavePolicyService()->getIntSetting(LeavePolicyService::KEY_OPTIONAL_LEAVE_TYPE_ID);
        $leaveStatuses = $leaveTypeId === null
            ? []
            : $this->getLeavePolicyService()->getLeavePolicyDao()
                ->getOptionalLeaveStatusByDate($empNumber, $leaveTypeId, $from, $to);
        $todayDate = $today->format('Y-m-d');

        return array_map(static function (array $holiday) use ($leaveStatuses, $todayDate): array {
            $date = $holiday['date']->format('Y-m-d');
            $status = match ($leaveStatuses[$date] ?? null) {
                Leave::LEAVE_STATUS_LEAVE_PENDING_APPROVAL => 'pending',
                Leave::LEAVE_STATUS_LEAVE_APPROVED => 'scheduled',
                Leave::LEAVE_STATUS_LEAVE_TAKEN => 'taken',
                default => $date < $todayDate ? 'past' : 'available',
            };
            return ['id' => (int)$holiday['id'], 'date' => $date, 'name' => $holiday['name'], 'status' => $status];
        }, $holidays);
    }
}
