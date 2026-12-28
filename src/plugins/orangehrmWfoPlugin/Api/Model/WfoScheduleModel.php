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

namespace OrangeHRM\Wfo\Api\Model;

use OpenApi\Annotations as OA;
use OrangeHRM\Core\Api\V2\Serializer\Normalizable;
use OrangeHRM\Entity\WfoSchedule;

/**
 * Fork patch (WFO)
 * @OA\Schema(
 *     schema="Wfo-ScheduleModel",
 *     type="object",
 *     @OA\Property(property="id", type="integer"),
 *     @OA\Property(property="effectiveFrom", type="string", format="date"),
 *     @OA\Property(
 *         property="weekdays",
 *         type="array",
 *         @OA\Items(type="string", enum={"Mon", "Tue", "Wed", "Thu", "Fri", "Sat", "Sun"})
 *     ),
 *     @OA\Property(property="remark", type="string", nullable=true),
 *     @OA\Property(property="source", type="string", enum={"UPLOAD", "EDIT", "EARLIER"})
 * )
 */
class WfoScheduleModel implements Normalizable
{
    private WfoSchedule $schedule;

    public function __construct(WfoSchedule $schedule)
    {
        $this->schedule = $schedule;
    }

    public function toArray(): array
    {
        return [
            'id' => $this->schedule->getId(),
            'effectiveFrom' => $this->schedule->getEffectiveFrom()->format('Y-m-d'),
            'weekdays' => $this->schedule->getWeekdayNames(),
            'remark' => $this->schedule->getRemark(),
            'source' => self::sourceOf($this->schedule),
        ];
    }

    /**
     * An upload, an edit (HR set it and left a remark) or, for rows with neither, set up earlier
     */
    public static function sourceOf(WfoSchedule $schedule): string
    {
        if ($schedule->getUpload() !== null) {
            return 'UPLOAD';
        }
        if ($schedule->getRemark() !== null && $schedule->getCreatedBy() !== null) {
            return 'EDIT';
        }
        return 'EARLIER';
    }
}
