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
use OrangeHRM\Entity\WfoException;

/**
 * Fork patch (WFO)
 * @OA\Schema(
 *     schema="Wfo-ExceptionModel",
 *     type="object",
 *     @OA\Property(property="id", type="integer"),
 *     @OA\Property(
 *         property="employee",
 *         type="object",
 *         @OA\Property(property="empNumber", type="integer"),
 *         @OA\Property(property="firstName", type="string"),
 *         @OA\Property(property="lastName", type="string"),
 *         @OA\Property(property="terminationId", type="integer", nullable=true)
 *     ),
 *     @OA\Property(property="date", type="string", format="date"),
 *     @OA\Property(property="category", type="string", enum={"PERSONAL", "ILLNESS", "OFFICIAL", "OTHER"}),
 *     @OA\Property(property="reason", type="string"),
 *     @OA\Property(property="makeupDate", type="string", format="date", nullable=true),
 *     @OA\Property(
 *         property="status",
 *         type="string",
 *         enum={"PENDING", "APPROVED_MAKEUP", "APPROVED_WAIVED", "REJECTED", "CANCELLED"}
 *     ),
 *     @OA\Property(property="raisedByHr", type="boolean"),
 *     @OA\Property(property="decisionComment", type="string", nullable=true),
 *     @OA\Property(property="cancelReason", type="string", nullable=true),
 *     @OA\Property(property="createdAt", type="string", description="UTC, ISO 8601"),
 *     @OA\Property(property="decidedAt", type="string", nullable=true, description="UTC, ISO 8601"),
 *     @OA\Property(
 *         property="decidedBy",
 *         type="object",
 *         nullable=true,
 *         description="The user who decided; empNumber is null for a user without an employee, whose name is then the user name",
 *         @OA\Property(property="empNumber", type="integer", nullable=true),
 *         @OA\Property(property="name", type="string")
 *     )
 * )
 */
class WfoExceptionModel implements Normalizable
{
    public const UTC_FORMAT = 'Y-m-d\\TH:i:s\\Z';

    private WfoException $exception;

    public function __construct(WfoException $exception)
    {
        $this->exception = $exception;
    }

    public function toArray(): array
    {
        $exception = $this->exception;
        $employee = $exception->getEmployee();
        return [
            'id' => $exception->getId(),
            'employee' => [
                'empNumber' => $employee->getEmpNumber(),
                'firstName' => $employee->getFirstName(),
                'lastName' => $employee->getLastName(),
                'terminationId' => $employee->getEmployeeTerminationRecord()?->getId(),
            ],
            'date' => $exception->getDate()->format('Y-m-d'),
            'category' => $exception->getCategory(),
            'reason' => $exception->getReason(),
            'makeupDate' => $exception->getMakeupDate()?->format('Y-m-d'),
            'status' => $exception->getStatus(),
            'raisedByHr' => $exception->isRaisedByHr(),
            'decisionComment' => $exception->getDecisionComment(),
            'cancelReason' => $exception->getCancelReason(),
            'createdAt' => $exception->getCreatedAt()->format(self::UTC_FORMAT),
            'decidedAt' => $exception->getDecidedAt()?->format(self::UTC_FORMAT),
            'decidedBy' => $this->getDecidedBy(),
        ];
    }

    private function getDecidedBy(): ?array
    {
        $user = $this->exception->getDecidedBy();
        if ($user === null) {
            return null;
        }
        $employee = $user->getEmployee();
        return [
            'empNumber' => $employee?->getEmpNumber(),
            'name' => $employee === null
                ? $user->getUserName()
                : trim($employee->getFirstName() . ' ' . $employee->getLastName()),
        ];
    }
}
