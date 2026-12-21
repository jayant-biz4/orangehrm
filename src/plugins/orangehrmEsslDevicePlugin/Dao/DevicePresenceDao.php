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

namespace OrangeHRM\EsslDevice\Dao;

use DateTime;
use DateTimeZone;
use OrangeHRM\Core\Dao\BaseDao;

/**
 * Fork patch (eSSL device), see docs/fork-essl-device.md.
 * One row per employee, source and work date, holding the first and last device punch seen.
 */
class DevicePresenceDao extends BaseDao
{
    private const FORMAT = 'Y-m-d H:i:s';

    /**
     * Inserts the day, or widens it to cover the punches (first = min, last = max): sending the same punches again
     * changes nothing
     * @param DateTime[] $times the day's punches, wall-clock in $timezone
     * @return bool whether a row was inserted or widened
     */
    public function widen(int $empNumber, string $sourceKey, string $workDate, array $times, DateTimeZone $timezone): bool
    {
        $first = min($times);
        $last = max($times);
        $connection = $this->getEntityManager()->getConnection();
        $existing = $connection->fetchAssociative(
            'SELECT presence.id, presence.first_utc, presence.last_utc
             FROM ohrm_attendance_device_presence presence
             JOIN ohrm_attendance_source source ON source.id = presence.source_id
             WHERE presence.emp_number = ? AND source.source_key = ? AND presence.work_date = ?',
            [$empNumber, $sourceKey, $workDate]
        );
        $utc = new DateTimeZone('UTC');
        $firstUtc = (clone $first)->setTimezone($utc)->format(self::FORMAT);
        $lastUtc = (clone $last)->setTimezone($utc)->format(self::FORMAT);
        $values = [
            'first_utc' => $firstUtc,
            'last_utc' => $lastUtc,
            'first_user_time' => $first->format(self::FORMAT),
            'last_user_time' => $last->format(self::FORMAT),
            'timezone_offset' => (string)($first->getOffset() / 3600),
            'timezone_name' => $timezone->getName(),
            'updated_at' => (new DateTime('now', $utc))->format(self::FORMAT),
        ];
        if ($existing === false) {
            $sourceId = $connection->fetchOne('SELECT id FROM ohrm_attendance_source WHERE source_key = ?', [$sourceKey]);
            $connection->insert(
                'ohrm_attendance_device_presence',
                ['emp_number' => $empNumber, 'source_id' => $sourceId, 'work_date' => $workDate] + $values
            );
            return true;
        }
        if ($firstUtc >= $existing['first_utc'] && $lastUtc <= $existing['last_utc']) {
            return false;
        }
        // Widen one side at a time: the other side keeps its punch and its wall-clock time
        $update = ['updated_at' => $values['updated_at']];
        if ($firstUtc < $existing['first_utc']) {
            $update += ['first_utc' => $firstUtc, 'first_user_time' => $values['first_user_time']];
        }
        if ($lastUtc > $existing['last_utc']) {
            $update += ['last_utc' => $lastUtc, 'last_user_time' => $values['last_user_time']];
        }
        $connection->update('ohrm_attendance_device_presence', $update, ['id' => $existing['id']]);
        return true;
    }
}
