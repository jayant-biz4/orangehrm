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

use DateTimeImmutable;
use DateTimeInterface;
use OrangeHRM\Entity\WfoPolicyVersion;

/**
 * Fork patch (WFO)
 * Period boundaries for policy periods (W Monday to Sunday, M calendar month, Q calendar quarter)
 */
class WfoPeriod
{
    public static function isPeriodStart(string $period, DateTimeInterface $date): bool
    {
        return self::periodStart($period, $date)->format('Y-m-d') === $date->format('Y-m-d');
    }

    public static function periodStart(string $period, DateTimeInterface $date): DateTimeImmutable
    {
        $day = new DateTimeImmutable($date->format('Y-m-d'));
        switch ($period) {
            case WfoPolicyVersion::PERIOD_WEEKLY:
                return $day->modify('-' . ((int)$day->format('N') - 1) . ' days');
            case WfoPolicyVersion::PERIOD_MONTHLY:
                return $day->modify('first day of this month');
            case WfoPolicyVersion::PERIOD_QUARTERLY:
                $firstMonth = intdiv((int)$day->format('n') - 1, 3) * 3 + 1;
                return $day->setDate((int)$day->format('Y'), $firstMonth, 1);
        }
        throw new \InvalidArgumentException("Unknown period '$period'");
    }

    /**
     * The last day of the period containing the date
     */
    public static function periodEnd(string $period, DateTimeInterface $date): DateTimeImmutable
    {
        $start = self::periodStart($period, $date);
        switch ($period) {
            case WfoPolicyVersion::PERIOD_WEEKLY:
                return $start->modify('+6 days');
            case WfoPolicyVersion::PERIOD_MONTHLY:
                return $start->modify('last day of this month');
            default:
                return $start->modify('+3 months')->modify('-1 day');
        }
    }
}
