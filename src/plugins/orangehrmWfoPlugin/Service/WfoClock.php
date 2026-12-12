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
use DateTimeZone;
use OrangeHRM\Core\Traits\Service\DateTimeHelperTrait;

class WfoClock
{
    use DateTimeHelperTrait;

    public const TIMEZONE = 'Asia/Kolkata';

    /**
     * Current local (India) date at midnight.
     */
    public function today(): DateTimeImmutable
    {
        return $this->toLocalDate($this->nowUtc())->setTime(0, 0);
    }

    /**
     * Convert a UTC timestamp to its local (India) date at midnight.
     */
    public function toLocalDate(DateTimeInterface $utc): DateTimeImmutable
    {
        return DateTimeImmutable::createFromInterface($utc)
            ->setTimezone(new DateTimeZone(self::TIMEZONE))
            ->setTime(0, 0);
    }

    public function nowUtc(): DateTimeImmutable
    {
        return DateTimeImmutable::createFromInterface($this->getDateTimeHelper()->getNow())
            ->setTimezone(new DateTimeZone('UTC'));
    }
}
