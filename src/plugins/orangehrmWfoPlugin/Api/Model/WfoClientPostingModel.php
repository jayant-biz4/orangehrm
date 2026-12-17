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
use OrangeHRM\Entity\WfoClientPosting;

/**
 * Fork patch (WFO)
 * @OA\Schema(
 *     schema="Wfo-ClientPostingModel",
 *     type="object",
 *     @OA\Property(property="id", type="integer"),
 *     @OA\Property(property="empNumber", type="integer"),
 *     @OA\Property(property="fromDate", type="string", format="date"),
 *     @OA\Property(property="toDate", type="string", format="date", nullable=true),
 *     @OA\Property(property="clientName", type="string"),
 *     @OA\Property(property="note", type="string", nullable=true),
 *     @OA\Property(
 *         property="employee",
 *         type="object",
 *         @OA\Property(property="empNumber", type="integer"),
 *         @OA\Property(property="employeeId", type="string", nullable=true),
 *         @OA\Property(property="firstName", type="string"),
 *         @OA\Property(property="lastName", type="string"),
 *         @OA\Property(property="terminationId", type="integer", nullable=true, description="Set for a past employee")
 *     )
 * )
 */
class WfoClientPostingModel implements Normalizable
{
    private WfoClientPosting $posting;

    public function __construct(WfoClientPosting $posting)
    {
        $this->posting = $posting;
    }

    public function toArray(): array
    {
        $toDate = $this->posting->getToDate();
        $employee = $this->posting->getEmployee();
        return [
            'id' => $this->posting->getId(),
            'empNumber' => $this->posting->getEmployee()->getEmpNumber(),
            'fromDate' => $this->posting->getFromDate()->format('Y-m-d'),
            'toDate' => $toDate === null ? null : $toDate->format('Y-m-d'),
            'clientName' => $this->posting->getClientName(),
            'note' => $this->posting->getNote(),
            'employee' => [
                'empNumber' => $employee->getEmpNumber(),
                'employeeId' => $employee->getEmployeeId(),
                'firstName' => $employee->getFirstName(),
                'lastName' => $employee->getLastName(),
                'terminationId' => $employee->getEmployeeTerminationRecord()?->getId(),
            ],
        ];
    }
}
