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
use OrangeHRM\Leave\Dto\OptionalHolidaySearchFilterParams;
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
        $id = $optionalHoliday->getId();
        $location = $optionalHoliday->getLocation();
        $result = $this->validateOptionalHolidayGroup(
            $optionalHoliday->getDate(),
            $location === null ? [] : [$location->getId()],
            $id === null ? [] : [$id]
        );
        return $result['reason'] ?? null;
    }

    /**
     * Whole-set O1 check of an optional holiday group against the other rows on its date.
     * @param DateTime $date
     * @param int[] $locationIds normalised target set, [] = org-wide
     * @param int[] $excludeIds the stored group's own ids
     * @return array{reason: string, location: array{id: int, name: string}|null}|null null when valid
     */
    public function validateOptionalHolidayGroup(DateTime $date, array $locationIds, array $excludeIds): ?array
    {
        $same = $this->getOptionalHolidayDao()->getSameDateOptionalHolidays($date, $excludeIds);
        if (empty($locationIds)) {
            return empty($same) ? null : ['reason' => self::VALIDATION_CLASH, 'location' => null];
        }
        foreach ($same as $existing) {
            if ($existing->getDecorator()->isOrgWide()) {
                return ['reason' => self::VALIDATION_CLASH, 'location' => null];
            }
            if (in_array($existing->getLocation()->getId(), $locationIds)) {
                return [
                    'reason' => self::VALIDATION_CLASH,
                    'location' => $existing->getDecorator()->getLocationArray(),
                ];
            }
        }
        return null;
    }

    /**
     * @param int[] $locationIds
     * @return int[]
     */
    private function normaliseLocationIds(array $locationIds): array
    {
        return HolidayGroup::normaliseLocationIds(
            $locationIds,
            $this->getHolidayService()->getHolidayDao()->getAllLocationIds()
        );
    }

    private function fillOptionalHoliday(
        OptionalHoliday $optionalHoliday,
        string $name,
        DateTime $date,
        ?int $locationId
    ): void {
        $optionalHoliday->setName($name);
        $optionalHoliday->setDate(clone $date);
        $optionalHoliday->getDecorator()->setLocationById($locationId);
    }

    /**
     * One row per location, or one org-wide row for none / every location.
     * @param string $name
     * @param DateTime $date
     * @param int[] $locationIds
     * @return OptionalHoliday[]
     * @throws HolidayGroupException
     */
    public function createOptionalHolidayGroup(string $name, DateTime $date, array $locationIds): array
    {
        $locationIds = $this->normaliseLocationIds($locationIds);
        $invalid = $this->validateOptionalHolidayGroup($date, $locationIds, []);
        if ($invalid !== null) {
            throw new HolidayGroupException($invalid['reason'], $invalid['location']);
        }

        $rows = [];
        foreach (empty($locationIds) ? [null] : $locationIds as $locationId) {
            $optionalHoliday = new OptionalHoliday();
            $this->fillOptionalHoliday($optionalHoliday, $name, $date, $locationId);
            $rows[] = $optionalHoliday;
        }
        $this->getOptionalHolidayDao()->writeOptionalHolidayGroup($rows, []);
        return $rows;
    }

    /**
     * Updates the group of $row (limited to $loadedIds when given) to the target locations.
     * @param OptionalHoliday $row
     * @param string $name
     * @param DateTime $date
     * @param int[] $locationIds
     * @param int[]|null $loadedIds the group ids the client loaded
     * @return OptionalHoliday[] saved rows, ascending id
     * @throws HolidayGroupException
     */
    public function updateOptionalHolidayGroup(
        OptionalHoliday $row,
        string $name,
        DateTime $date,
        array $locationIds,
        ?array $loadedIds
    ): array {
        $group = $this->getOptionalHolidayDao()->getGroupOf($row);
        if ($loadedIds !== null) {
            $group = array_values(array_filter(
                $group,
                fn (OptionalHoliday $optionalHoliday) => in_array($optionalHoliday->getId(), $loadedIds)
            ));
        }
        $groupIds = array_map(fn (OptionalHoliday $optionalHoliday) => $optionalHoliday->getId(), $group);

        $locationIds = $this->normaliseLocationIds($locationIds);
        $invalid = $this->validateOptionalHolidayGroup($date, $locationIds, $groupIds);
        if ($invalid !== null) {
            throw new HolidayGroupException($invalid['reason'], $invalid['location']);
        }

        // Targets keyed by location id; '' is the org-wide row
        $targets = empty($locationIds) ? [''] : $locationIds;
        $assigned = []; // target => OptionalHoliday
        $spare = [];
        foreach ($group as $optionalHoliday) {
            $target = $optionalHoliday->getLocation() === null ? '' : $optionalHoliday->getLocation()->getId();
            if (in_array($target, $targets, true) && !isset($assigned[$target])) {
                $assigned[$target] = $optionalHoliday;
            } else {
                $spare[] = $optionalHoliday;
            }
        }
        $save = [];
        foreach ($targets as $target) {
            $optionalHoliday = $assigned[$target] ?? array_shift($spare) ?? new OptionalHoliday();
            $this->fillOptionalHoliday($optionalHoliday, $name, $date, $target === '' ? null : $target);
            $save[] = $optionalHoliday;
        }
        $deleteIds = array_map(fn (OptionalHoliday $optionalHoliday) => $optionalHoliday->getId(), $spare);

        $this->getOptionalHolidayDao()->writeOptionalHolidayGroup($save, $deleteIds);
        usort($save, fn (OptionalHoliday $a, OptionalHoliday $b) => $a->getId() <=> $b->getId());
        return $save;
    }

    /**
     * Admin list: optional holidays in the range grouped across locations.
     * @param DateTime|null $fromDate
     * @param DateTime|null $toDate
     * @param int|null $locationId only groups containing this location
     * @param bool $orgWideOnly only org-wide groups
     * @param string $sortField optionalHoliday.date or optionalHoliday.name
     * @param string $sortOrder ASC or DESC
     * @param int $limit 0 = all
     * @param int $offset
     * @return array{items: array, total: int} items are HolidayGroup::group() entries
     */
    public function getOptionalHolidayGroups(
        ?DateTime $fromDate,
        ?DateTime $toDate,
        ?int $locationId,
        bool $orgWideOnly,
        string $sortField,
        string $sortOrder,
        int $limit,
        int $offset
    ): array {
        $params = new OptionalHolidaySearchFilterParams();
        $params->setFromDate($fromDate);
        $params->setToDate($toDate);
        $params->setLimit(0);
        $rows = $this->getOptionalHolidayDao()->searchOptionalHolidays($params);

        $groups = HolidayGroup::group($rows, fn (OptionalHoliday $row) => HolidayGroup::optionalKey($row));
        $groups = array_values(array_filter($groups, function (array $group) use ($locationId, $orgWideOnly) {
            if ($orgWideOnly && !empty($group['locations'])) {
                return false;
            }
            if ($locationId !== null) {
                return in_array($locationId, array_column($group['locations'], 'id'), true);
            }
            return true;
        }));

        $direction = strtoupper($sortOrder) === 'DESC' ? -1 : 1;
        $byName = $sortField === 'optionalHoliday.name';
        usort($groups, function (array $a, array $b) use ($direction, $byName) {
            $first = $a['rows'][0];
            $second = $b['rows'][0];
            $compare = $byName
                ? strcasecmp($first->getName(), $second->getName())
                : $first->getDate() <=> $second->getDate();
            return $compare !== 0 ? $compare * $direction : $a['ids'][0] <=> $b['ids'][0];
        });

        return [
            'items' => $limit === 0 ? $groups : array_slice($groups, $offset, $limit),
            'total' => count($groups),
        ];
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
