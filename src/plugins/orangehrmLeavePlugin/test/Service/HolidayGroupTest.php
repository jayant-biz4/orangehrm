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

namespace OrangeHRM\Tests\Leave\Service;

use DateTime;
use OrangeHRM\Entity\Holiday;
use OrangeHRM\Entity\Location;
use OrangeHRM\Leave\Service\HolidayGroup;
use OrangeHRM\Tests\Util\TestCase;

/**
 * @group Leave
 * @group Service
 */
class HolidayGroupTest extends TestCase
{
    private function holiday(int $id, string $date, bool $recurring, ?Location $location = null): Holiday
    {
        $holiday = new Holiday();
        $holiday->setId($id);
        $holiday->setName('Republic Day');
        $holiday->setDate(new DateTime($date));
        $holiday->setRecurring($recurring);
        $holiday->setLength(8);
        $holiday->setLocation($location);
        return $holiday;
    }

    private function location(int $id, string $name): Location
    {
        $location = new Location();
        $location->setId($id);
        $location->setName($name);
        return $location;
    }

    public function testRecurringRowsOfDifferentYearsAreOneGroup(): void
    {
        $this->assertSame(
            HolidayGroup::holidayKey($this->holiday(1, '2025-01-26', true)),
            HolidayGroup::holidayKey($this->holiday(2, '2026-01-26', true))
        );
        $this->assertNotSame(
            HolidayGroup::holidayKey($this->holiday(1, '2025-01-26', false)),
            HolidayGroup::holidayKey($this->holiday(2, '2026-01-26', false))
        );
    }

    public function testNormaliseLocationIds(): void
    {
        $this->assertSame([1, 3], HolidayGroup::normaliseLocationIds([3, 1, 3], [1, 2, 3]));
        $this->assertSame([], HolidayGroup::normaliseLocationIds([3, 2, 1], [1, 2, 3]));
        $this->assertSame([], HolidayGroup::normaliseLocationIds([], [1, 2]));
    }

    public function testGroupSortsLocationsByNameAndKeepsIds(): void
    {
        $rows = [
            $this->holiday(7, '2027-01-26', false, $this->location(2, 'Pune')),
            $this->holiday(5, '2027-01-26', false, $this->location(1, 'Indore')),
            $this->holiday(9, '2027-08-15', false),
        ];
        $groups = HolidayGroup::group($rows, [HolidayGroup::class, 'holidayKey']);

        $this->assertCount(2, $groups);
        $this->assertSame([5, 7], $groups[0]['ids']);
        $this->assertSame([5, 7], array_map(fn (Holiday $h) => $h->getId(), $groups[0]['rows']));
        $this->assertSame(['Indore', 'Pune'], array_column($groups[0]['locations'], 'name'));
        $this->assertSame([9], $groups[1]['ids']);
        $this->assertSame([], $groups[1]['locations']);
    }
}
