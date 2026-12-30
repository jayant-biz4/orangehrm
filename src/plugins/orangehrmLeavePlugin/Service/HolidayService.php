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
use OrangeHRM\Core\Traits\CacheTrait;
use OrangeHRM\Core\Traits\Service\ConfigServiceTrait;
use OrangeHRM\Entity\Holiday;
use OrangeHRM\Entity\WorkWeek;
use OrangeHRM\Leave\Dao\HolidayDao;
use OrangeHRM\Leave\Dto\HolidaySearchFilterParams;
use OrangeHRM\Pim\Traits\Service\EmployeeServiceTrait;

class HolidayService
{
    use CacheTrait;
    use ConfigServiceTrait;
    use EmployeeServiceTrait;

    public const LEAVE_HOLIDAYS_CACHE_KEY_PREFIX = 'leave.holidays';
    public const PARAMETER_DATA = 'data';
    public const PARAMETER_TOTAL = 'total';
    public const VALIDATION_CLASH = 'clash';
    public const VALIDATION_ALL_LOCATIONS = 'allLocations';

    /**
     * @var HolidayDao|null
     */
    private ?HolidayDao $holidayDao = null;

    /**
     * @var array<int, int|null> empNumber => locationId (null when the employee has no location)
     */
    private array $employeeLocationIds = [];

    /**
     * @return HolidayDao
     */
    public function getHolidayDao(): HolidayDao
    {
        if (is_null($this->holidayDao)) {
            $this->holidayDao = new HolidayDao();
        }
        return $this->holidayDao;
    }

    /**
     * @param Holiday $holiday
     * @return Holiday
     */
    public function saveHoliday(Holiday $holiday): Holiday
    {
        $this->getCache()->clear(self::LEAVE_HOLIDAYS_CACHE_KEY_PREFIX);
        return $this->getHolidayDao()->saveHoliday($holiday);
    }

    /**
     * @param DateTime $fromDate
     * @param DateTime $toDate
     * @param string|null $locationFilter
     * @param int|null $locationId
     * @return string
     */
    protected function getHolidaysCacheKey(
        DateTime $fromDate,
        DateTime $toDate,
        ?string $locationFilter = null,
        ?int $locationId = null
    ): string {
        return self::LEAVE_HOLIDAYS_CACHE_KEY_PREFIX .
            '.' . $fromDate->format('Y_m_d') . '.' . $toDate->format('Y_m_d') .
            '.' . ($locationFilter ?? 'all') . '.' . ($locationId ?? 'none');
    }

    /**
     * Search Holidays within a given leave period
     * @param HolidaySearchFilterParams $holidaySearchFilterParams
     * @return Holiday[]
     */
    public function searchHolidays(HolidaySearchFilterParams $holidaySearchFilterParams): array
    {
        $offset = $holidaySearchFilterParams->getOffset();
        $limit = $holidaySearchFilterParams->getLimit();
        if ($limit == 0) {  // when check uniqueness
            return $this->searchHolidaysAlongWithCache(
                $holidaySearchFilterParams
            )[self::PARAMETER_DATA];
        }
        return array_slice($this->searchHolidaysAlongWithCache(
            $holidaySearchFilterParams
        )[self::PARAMETER_DATA], $offset, $limit);
    }

    /**
     * @param HolidaySearchFilterParams $holidaySearchFilterParams
     * @return int
     */
    public function searchHolidaysCount(HolidaySearchFilterParams $holidaySearchFilterParams): int
    {
        return $this->searchHolidaysAlongWithCache(
            $holidaySearchFilterParams
        )[self::PARAMETER_TOTAL];
    }

    /**
     * @param HolidaySearchFilterParams $filterParams
     * @return array
     */
    protected function searchHolidaysAlongWithCache(HolidaySearchFilterParams $filterParams): array
    {
        $fromDate = $filterParams->getFromDate();
        $toDate = $filterParams->getToDate();
        return $this->getCache()->get(
            $this->getHolidaysCacheKey(
                $fromDate,
                $toDate,
                $filterParams->getLocationFilter(),
                $filterParams->getLocationId()
            ),
            function () use ($filterParams) {
                $holidays = $this->getCalculatedHolidays($filterParams);
                return [self::PARAMETER_DATA => $holidays, self::PARAMETER_TOTAL => count($holidays)];
            }
        );
    }

    /**
     * @param HolidaySearchFilterParams $filterParams
     * @return array
     */
    protected function getCalculatedHolidays(HolidaySearchFilterParams $filterParams): array
    {
        $fromDate = $filterParams->getFromDate();
        $toDate = $filterParams->getToDate();
        $holidaySearchFilterParams = new HolidaySearchFilterParams();
        $holidaySearchFilterParams->setFromDate($fromDate);
        $holidaySearchFilterParams->setToDate($toDate);
        $holidaySearchFilterParams->setLocationFilter(
            $filterParams->getLocationFilter(),
            $filterParams->getLocationId()
        );
        $holidayList = $this->getHolidayDao()->searchHolidays($holidaySearchFilterParams);

        $startYear = $fromDate->format('Y');
        $endYear = $toDate->format('Y');
        $results = [];

        foreach ($holidayList as $holiday) {
            if ($holiday->isRecurring()) {
                $holidayDate = $holiday->getDate();

                for ($year = $startYear; $year <= $endYear; $year++) {
                    $recurringDateStr = "{$year}-{$holidayDate->format('m')}-{$holidayDate->format('d')}";
                    $recurringDate = new DateTime($recurringDateStr);

                    if ($recurringDate >= $fromDate && $recurringDate <= $toDate) {
                        $recurringHoliday = clone $holiday;
                        $recurringHoliday->setDate($recurringDate);
                        $recurringHoliday->setId($holiday->getId());

                        $results[] = $recurringHoliday;
                    }
                }
            } else {
                $results[] = $holiday;
            }
        }

        usort(
            $results,
            function (Holiday $a, Holiday $b) {
                $timeStampA = strtotime($a->getDate()->format('Y-m-d'));
                $timeStampB = strtotime($b->getDate()->format('Y-m-d'));
                if ($timeStampA === $timeStampB) {
                    return $a->getId() - $b->getId();
                } else {
                    return $timeStampA - $timeStampB;
                }
            }
        );

        return array_values($results);
    }

    /**
     * @param int $empNumber
     * @return int|null
     */
    public function getEmployeeLocationId(int $empNumber): ?int
    {
        if (!array_key_exists($empNumber, $this->employeeLocationIds)) {
            $employee = $this->getEmployeeService()->getEmployeeByEmpNumber($empNumber);
            $this->employeeLocationIds[$empNumber] = $employee?->getDecorator()->getLocation()?->getId();
        }
        return $this->employeeLocationIds[$empNumber];
    }

    /**
     * @param int|null $empNumber null for a user with no employee record
     * @return int|null
     */
    public function getLocationIdForUser(?int $empNumber): ?int
    {
        return $empNumber === null ? null : $this->getEmployeeLocationId($empNumber);
    }

    /**
     * @param DateTime $day
     * @param int|null $empNumber null means the global (location independent) lookup
     * @return Holiday|null
     */
    private function getHolidayForDay(DateTime $day, ?int $empNumber): ?Holiday
    {
        if ($empNumber === null) {
            return $this->getHolidayDao()->getHolidayByDate($day);
        }
        return $this->getHolidayDao()->getHolidayForLocationByDate(
            $day,
            $this->getEmployeeLocationId($empNumber)
        );
    }

    /**
     * @param DateTime $day
     * @param int|null $empNumber
     * @return bool
     */
    public function isHoliday(DateTime $day, ?int $empNumber = null): bool
    {
        $holiday = $this->getHolidayForDay($day, $empNumber);
        if ($holiday != null && $holiday->getLength() == Holiday::HOLIDAY_FULL_DAY_LENGTH) {
            return true;
        }
        return false;
    }

    /**
     * @param DateTime $day
     * @param int|null $empNumber
     * @return bool
     */
    public function isHalfDay(DateTime $day, ?int $empNumber = null): bool
    {
        $holiday = $this->getHolidayForDay($day, $empNumber);
        if ($holiday != null &&
            $holiday->getLength() >= WorkWeek::WORKWEEK_LENGTH_HALF_DAY &&
            $holiday->getLength() < $this->getConfigService()->getDefaultWorkShiftLength()) {
            return true;
        }
        return false;
    }

    /**
     * @param DateTime $day
     * @param int|null $empNumber
     * @return bool
     */
    public function isHalfDayHoliday(DateTime $day, ?int $empNumber = null): bool
    {
        $holiday = $this->getHolidayForDay($day, $empNumber);
        if ($holiday != null && $holiday->getLength() == Holiday::HOLIDAY_HALF_DAY_LENGTH) {
            return true;
        }
        return false;
    }

    /**
     * @param Holiday $holiday
     * @return string|null null when valid, else self::VALIDATION_CLASH or self::VALIDATION_ALL_LOCATIONS
     */
    public function validateHoliday(Holiday $holiday): ?string
    {
        try {
            $holidayId = $holiday->getId();
        } catch (\Error) {
            $holidayId = null; // new holiday, id not assigned yet
        }
        $location = $holiday->getLocation();
        $result = $this->validateHolidayGroup(
            $holiday->getDate(),
            $holiday->isRecurring(),
            $location === null ? [] : [$location->getId()],
            $holidayId === null ? [] : [$holidayId]
        );
        return $result['reason'] ?? null;
    }

    /**
     * Whole-set check of a holiday group against the other holidays on its date.
     * @param DateTime $date
     * @param bool $recurring
     * @param int[] $locationIds normalised target set, [] = org-wide
     * @param int[] $excludeIds the stored group's own ids
     * @return array{reason: string, location: array{id: int, name: string}|null}|null null when valid
     */
    public function validateHolidayGroup(
        DateTime $date,
        bool $recurring,
        array $locationIds,
        array $excludeIds
    ): ?array {
        $same = $this->getHolidayDao()->getSameDateHolidays($date, $recurring, $excludeIds);
        if (empty($locationIds)) {
            return empty($same) ? null : ['reason' => self::VALIDATION_CLASH, 'location' => null];
        }

        $covered = array_fill_keys($locationIds, true);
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
            $covered[$existing->getLocation()->getId()] = true;
        }
        if (count($covered) >= $this->getHolidayDao()->getLocationCount()) {
            return ['reason' => self::VALIDATION_ALL_LOCATIONS, 'location' => null];
        }
        return null;
    }

    /**
     * @param int[] $locationIds
     * @return int[]
     */
    private function normaliseLocationIds(array $locationIds): array
    {
        return HolidayGroup::normaliseLocationIds($locationIds, $this->getHolidayDao()->getAllLocationIds());
    }

    /**
     * @param Holiday $holiday
     * @param string $name
     * @param DateTime $date
     * @param bool $recurring
     * @param int $length
     * @param int|null $locationId
     */
    private function fillHoliday(
        Holiday $holiday,
        string $name,
        DateTime $date,
        bool $recurring,
        int $length,
        ?int $locationId
    ): void {
        $holiday->setName($name);
        $holiday->setDate(clone $date);
        $holiday->setRecurring($recurring);
        $holiday->setLength($length);
        $holiday->getDecorator()->setLocationById($locationId);
    }

    /**
     * @param Holiday[] $save
     * @param int[] $deleteIds
     */
    private function writeHolidayGroup(array $save, array $deleteIds): void
    {
        try {
            $this->getHolidayDao()->writeHolidayGroup($save, $deleteIds);
        } finally {
            $this->getCache()->clear(self::LEAVE_HOLIDAYS_CACHE_KEY_PREFIX);
        }
    }

    /**
     * One row per location, or one org-wide row for none / every location.
     * @param string $name
     * @param DateTime $date
     * @param bool $recurring
     * @param int $length
     * @param int[] $locationIds
     * @return Holiday[]
     * @throws HolidayGroupException
     */
    public function createHolidayGroup(
        string $name,
        DateTime $date,
        bool $recurring,
        int $length,
        array $locationIds
    ): array {
        $locationIds = $this->normaliseLocationIds($locationIds);
        $invalid = $this->validateHolidayGroup($date, $recurring, $locationIds, []);
        if ($invalid !== null) {
            throw new HolidayGroupException($invalid['reason'], $invalid['location']);
        }

        $rows = [];
        foreach (empty($locationIds) ? [null] : $locationIds as $locationId) {
            $holiday = new Holiday();
            $this->fillHoliday($holiday, $name, $date, $recurring, $length, $locationId);
            $rows[] = $holiday;
        }
        $this->writeHolidayGroup($rows, []);
        return $rows;
    }

    /**
     * Updates the group of $row (limited to $loadedIds when given) to the target locations.
     * @param Holiday $row
     * @param string $name
     * @param DateTime $date
     * @param bool $recurring
     * @param int $length
     * @param int[] $locationIds
     * @param int[]|null $loadedIds the group ids the client loaded
     * @return Holiday[] saved rows, ascending id
     * @throws HolidayGroupException
     */
    public function updateHolidayGroup(
        Holiday $row,
        string $name,
        DateTime $date,
        bool $recurring,
        int $length,
        array $locationIds,
        ?array $loadedIds
    ): array {
        $group = $this->getHolidayDao()->getGroupOf($row);
        if ($loadedIds !== null) {
            $group = array_values(array_filter(
                $group,
                fn (Holiday $holiday) => in_array($holiday->getId(), $loadedIds)
            ));
        }
        $groupIds = array_map(fn (Holiday $holiday) => $holiday->getId(), $group);

        $locationIds = $this->normaliseLocationIds($locationIds);
        $invalid = $this->validateHolidayGroup($date, $recurring, $locationIds, $groupIds);
        if ($invalid !== null) {
            throw new HolidayGroupException($invalid['reason'], $invalid['location']);
        }

        // Targets keyed by location id; '' is the org-wide row
        $targets = empty($locationIds) ? [''] : $locationIds;
        $assigned = []; // target => Holiday
        $spare = [];
        foreach ($group as $holiday) {
            $target = $holiday->getLocation() === null ? '' : $holiday->getLocation()->getId();
            if (in_array($target, $targets, true) && !isset($assigned[$target])) {
                $assigned[$target] = $holiday;
            } else {
                $spare[] = $holiday;
            }
        }
        $save = [];
        foreach ($targets as $target) {
            $holiday = $assigned[$target] ?? array_shift($spare) ?? new Holiday();
            $this->fillHoliday($holiday, $name, $date, $recurring, $length, $target === '' ? null : $target);
            $save[] = $holiday;
        }
        $deleteIds = array_map(fn (Holiday $holiday) => $holiday->getId(), $spare);

        $this->writeHolidayGroup($save, $deleteIds);
        usort($save, fn (Holiday $a, Holiday $b) => $a->getId() <=> $b->getId());
        return $save;
    }

    /**
     * Admin list: holidays in the range grouped across locations.
     * @param DateTime $fromDate
     * @param DateTime $toDate
     * @param int|null $locationId only groups containing this location
     * @param bool $orgWideOnly only org-wide groups
     * @param int $limit 0 = all
     * @param int $offset
     * @return array{items: array, total: int} items are HolidayGroup::group() entries
     */
    public function getHolidayGroups(
        DateTime $fromDate,
        DateTime $toDate,
        ?int $locationId,
        bool $orgWideOnly,
        int $limit,
        int $offset
    ): array {
        $params = new HolidaySearchFilterParams();
        $params->setFromDate($fromDate);
        $params->setToDate($toDate);
        $params->setLimit(0);
        $rows = $this->searchHolidays($params);

        // Key plus shown date: a recurring holiday shown in two years stays two items
        $groups = HolidayGroup::group(
            $rows,
            fn (Holiday $holiday) => HolidayGroup::holidayKey($holiday) . '|' . $holiday->getDate()->format('Y-m-d')
        );
        $groups = array_values(array_filter($groups, function (array $group) use ($locationId, $orgWideOnly) {
            if ($orgWideOnly && !empty($group['locations'])) {
                return false;
            }
            if ($locationId !== null) {
                return in_array($locationId, array_column($group['locations'], 'id'), true);
            }
            return true;
        }));
        usort($groups, function (array $a, array $b) {
            return [$a['rows'][0]->getDate()->format('Y-m-d'), $a['ids'][0]]
                <=> [$b['rows'][0]->getDate()->format('Y-m-d'), $b['ids'][0]];
        });

        return [
            'items' => $limit === 0 ? $groups : array_slice($groups, $offset, $limit),
            'total' => count($groups),
        ];
    }

    /**
     * @param array $toDeleteIds
     * @return int
     */
    public function deleteHolidays(array $toDeleteIds): int
    {
        $this->getCache()->clear(self::LEAVE_HOLIDAYS_CACHE_KEY_PREFIX);
        return $this->getHolidayDao()->deleteHolidays($toDeleteIds);
    }
}
