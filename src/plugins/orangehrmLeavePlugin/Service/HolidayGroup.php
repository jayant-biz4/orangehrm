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

use OrangeHRM\Entity\Holiday;
use OrangeHRM\Entity\OptionalHoliday;

/**
 * Rows sharing a key are one holiday across several locations.
 */
class HolidayGroup
{
    /**
     * Name, recurring, length and date (month-day when recurring, so base years merge).
     * @param Holiday $holiday
     * @return string
     */
    public static function holidayKey(Holiday $holiday): string
    {
        return json_encode([
            $holiday->getName(),
            $holiday->isRecurring(),
            $holiday->getLength(),
            $holiday->getDate()->format($holiday->isRecurring() ? 'm-d' : 'Y-m-d'),
        ]);
    }

    /**
     * @param OptionalHoliday $optionalHoliday
     * @return string
     */
    public static function optionalKey(OptionalHoliday $optionalHoliday): string
    {
        return json_encode([$optionalHoliday->getName(), $optionalHoliday->getDate()->format('Y-m-d')]);
    }

    /**
     * @param int[] $ids
     * @param int[] $allLocationIds
     * @return int[] sorted distinct ids; [] means org-wide (empty or every location)
     */
    public static function normaliseLocationIds(array $ids, array $allLocationIds): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        sort($ids);
        $all = array_values(array_unique(array_map('intval', $allLocationIds)));
        sort($all);
        return $ids === $all ? [] : $ids;
    }

    /**
     * @param Holiday[]|OptionalHoliday[] $rows
     * @param callable $key row => string
     * @return array<int, array{rows: array, ids: int[], locations: array<int, array{id: int, name: string}>}>
     *     in first-seen order; locations sorted by name, [] when org-wide
     */
    public static function group(array $rows, callable $key): array
    {
        $byKey = [];
        foreach ($rows as $row) {
            $byKey[$key($row)][] = $row;
        }

        $groups = [];
        foreach ($byKey as $groupRows) {
            usort($groupRows, fn ($a, $b) => $a->getId() <=> $b->getId());
            $locations = [];
            $orgWide = false;
            foreach ($groupRows as $row) {
                $location = $row->getLocation();
                if ($location === null) {
                    $orgWide = true;
                    continue;
                }
                $locations[$location->getId()] = ['id' => $location->getId(), 'name' => $location->getName()];
            }
            $locations = $orgWide ? [] : array_values($locations);
            usort($locations, fn (array $a, array $b) => strcmp($a['name'], $b['name']));
            $groups[] = [
                'rows' => $groupRows,
                'ids' => array_map(fn ($row) => $row->getId(), $groupRows),
                'locations' => $locations,
            ];
        }
        return $groups;
    }
}
