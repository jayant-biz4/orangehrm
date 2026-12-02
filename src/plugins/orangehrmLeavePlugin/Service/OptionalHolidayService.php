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
use OrangeHRM\Entity\OptionalHoliday;
use OrangeHRM\Leave\Dao\OptionalHolidayDao;
use OrangeHRM\Leave\Traits\Service\HolidayServiceTrait;

/**
 * Fork patch (leave policy): declared optional holidays. They never count as holidays in leave
 * length, attendance or accrual calculations; they only decide on which dates the optional holiday
 * leave type may be taken. See docs/fork-leave-policy.md
 */
class OptionalHolidayService
{
    use HolidayServiceTrait;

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
        try {
            $id = $optionalHoliday->getId();
        } catch (\Error $e) {
            $id = null; // new, id not assigned yet
        }
        $same = $this->getOptionalHolidayDao()->getSameDateOptionalHolidays($optionalHoliday->getDate(), $id);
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
}
