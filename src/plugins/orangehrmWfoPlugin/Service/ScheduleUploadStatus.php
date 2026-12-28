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

use DateTimeInterface;
use OrangeHRM\Entity\WfoScheduleUpload;

/**
 * Fork patch (WFO)
 * The status of uploads, derived and never stored. Per location + sub-unit, by effective date then id: the last one
 * that has started is Current, later ones are Upcoming and all earlier ones are Replaced (by the next one's date).
 * An upload whose location or sub-unit was deleted has no scope any more: it is Replaced, on no date.
 */
class ScheduleUploadStatus
{
    public const CURRENT = 'CURRENT';
    public const UPCOMING = 'UPCOMING';
    public const REPLACED = 'REPLACED';

    /**
     * @param WfoScheduleUpload[] $uploads
     * @return array<int, array{status: string, replacedOn: string|null}> by upload id
     */
    public function statuses(array $uploads, DateTimeInterface $today): array
    {
        return $this->statusesOfRows(array_map(fn (WfoScheduleUpload $upload) => [
            'id' => $upload->getId(),
            'locationId' => $upload->getLocation()?->getId(),
            'subunitId' => $upload->getSubunit()?->getId(),
            'effectiveFrom' => $upload->getEffectiveFrom()->format('Y-m-d'),
        ], $uploads), $today);
    }

    /**
     * @param array<int, array{id: int, locationId: int|null, subunitId: int|null, effectiveFrom: string}> $rows
     * @return array<int, array{status: string, replacedOn: string|null}> by upload id
     */
    public function statusesOfRows(array $rows, DateTimeInterface $today): array
    {
        $groups = [];
        $statuses = [];
        foreach ($rows as $row) {
            if ($row['locationId'] === null || $row['subunitId'] === null) {
                $statuses[$row['id']] = ['status' => self::REPLACED, 'replacedOn' => null];
                continue;
            }
            $groups[$row['locationId'] . '/' . $row['subunitId']][] = $row;
        }
        $todayText = $today->format('Y-m-d');
        foreach ($groups as $group) {
            usort($group, fn (array $a, array $b) => [$a['effectiveFrom'], $a['id']] <=> [$b['effectiveFrom'], $b['id']]);
            $current = null;
            foreach ($group as $index => $upload) {
                if ($upload['effectiveFrom'] <= $todayText) {
                    $current = $index;
                }
            }
            foreach ($group as $index => $upload) {
                $status = ['status' => self::UPCOMING, 'replacedOn' => null];
                if ($current !== null && $index < $current) {
                    $status = [
                        'status' => self::REPLACED,
                        'replacedOn' => $group[$index + 1]['effectiveFrom'],
                    ];
                } elseif ($index === $current) {
                    $status['status'] = self::CURRENT;
                }
                $statuses[$upload['id']] = $status;
            }
        }
        return $statuses;
    }
}
