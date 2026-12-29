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

namespace OrangeHRM\Wfo\Mail;

use DateTimeInterface;
use OrangeHRM\Entity\Employee;
use OrangeHRM\Framework\Event\Event;

/**
 * Fork patch (WFO)
 * What a WFO email is about (technical spec §10): the employee the request or miss belongs to, its date, the
 * person who acted (null for the nightly run), and the details the templates show
 */
class WfoMailEvent extends Event
{
    private Employee $employee;
    private DateTimeInterface $date;
    private ?Employee $performer;
    private array $details;

    /**
     * @param array{
     *     category?: string,
     *     reason?: string,
     *     status?: string,
     *     comment?: ?string,
     *     note?: string,
     *     reply?: string,
     *     event?: string,
     *     makeupDate?: ?DateTimeInterface,
     *     raisedByHr?: bool,
     *     windowEnd?: DateTimeInterface,
     *     daysLeft?: int,
     *     homeTown?: string,
     *     fromDate?: DateTimeInterface,
     *     toDate?: DateTimeInterface,
     *     cancelledDates?: string[],
     *     releasedDates?: string[]
     * } $details
     */
    public function __construct(Employee $employee, DateTimeInterface $date, ?Employee $performer, array $details)
    {
        $this->employee = $employee;
        $this->date = $date;
        $this->performer = $performer;
        $this->details = $details;
    }

    public function getEmployee(): Employee
    {
        return $this->employee;
    }

    public function getDate(): DateTimeInterface
    {
        return $this->date;
    }

    public function getPerformer(): ?Employee
    {
        return $this->performer;
    }

    /**
     * @return mixed
     */
    public function getDetail(string $key)
    {
        return $this->details[$key] ?? null;
    }
}
