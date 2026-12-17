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
        $groups = [];
        foreach ($uploads as $upload) {
            $groups[$upload->getLocation()->getId() . '/' . $upload->getSubunit()->getId()][] = $upload;
        }
        $todayText = $today->format('Y-m-d');
        $statuses = [];
        foreach ($groups as $group) {
            usort($group, fn (WfoScheduleUpload $a, WfoScheduleUpload $b) => [$a->getEffectiveFrom()->format('Y-m-d'), $a->getId()]
                <=> [$b->getEffectiveFrom()->format('Y-m-d'), $b->getId()]);
            $current = null;
            foreach ($group as $index => $upload) {
                if ($upload->getEffectiveFrom()->format('Y-m-d') <= $todayText) {
                    $current = $index;
                }
            }
            foreach ($group as $index => $upload) {
                $status = ['status' => self::UPCOMING, 'replacedOn' => null];
                if ($current !== null && $index < $current) {
                    $status = [
                        'status' => self::REPLACED,
                        'replacedOn' => $group[$index + 1]->getEffectiveFrom()->format('Y-m-d'),
                    ];
                } elseif ($index === $current) {
                    $status['status'] = self::CURRENT;
                }
                $statuses[$upload->getId()] = $status;
            }
        }
        return $statuses;
    }
}
