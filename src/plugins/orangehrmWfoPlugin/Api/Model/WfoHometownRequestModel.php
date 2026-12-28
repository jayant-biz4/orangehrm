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

use DateTimeImmutable;
use OpenApi\Annotations as OA;
use OrangeHRM\Core\Api\V2\Serializer\Normalizable;
use OrangeHRM\Entity\WfoAttachment;
use OrangeHRM\Entity\WfoHometownRequest;
use OrangeHRM\Entity\WorkWeek;
use OrangeHRM\Wfo\Dao\WfoAttachmentDao;
use OrangeHRM\Wfo\Dao\WfoHometownDao;
use OrangeHRM\Wfo\Dao\WfoInputDao;
use OrangeHRM\Wfo\Evaluation\EngineSupport;

/**
 * Fork patch (WFO)
 * One home-town request. Lists use WfoHometownRequestListModel, which reads the attachment counts, consulted names
 * and work week once for all rows and passes them in; alone, this model reads them itself.
 * @OA\Schema(
 *     schema="Wfo-HometownRequestModel",
 *     type="object",
 *     @OA\Property(property="id", type="integer"),
 *     @OA\Property(
 *         property="employee",
 *         type="object",
 *         @OA\Property(property="empNumber", type="integer"),
 *         @OA\Property(property="firstName", type="string"),
 *         @OA\Property(property="lastName", type="string"),
 *         @OA\Property(property="employeeId", type="string", nullable=true),
 *         @OA\Property(property="terminationId", type="integer", nullable=true)
 *     ),
 *     @OA\Property(property="requestedFrom", type="string", format="date", description="As applied"),
 *     @OA\Property(property="requestedTo", type="string", format="date", description="As applied"),
 *     @OA\Property(property="fromDate", type="string", format="date", description="In force"),
 *     @OA\Property(property="toDate", type="string", format="date", description="In force"),
 *     @OA\Property(property="workDays", type="integer", description="Working days of the work week in fromDate..toDate"),
 *     @OA\Property(property="homeTown", type="string"),
 *     @OA\Property(property="reason", type="string"),
 *     @OA\Property(property="status", type="string", enum={"PENDING", "APPROVED", "REJECTED", "CANCELLED"}),
 *     @OA\Property(property="source", type="string", enum={"EMPLOYEE", "HR"}),
 *     @OA\Property(
 *         property="consulted",
 *         type="array",
 *         description="The managers WFO HR consulted (purged employees left out)",
 *         @OA\Items(
 *             type="object",
 *             @OA\Property(property="empNumber", type="integer"),
 *             @OA\Property(property="firstName", type="string"),
 *             @OA\Property(property="lastName", type="string")
 *         )
 *     ),
 *     @OA\Property(property="decisionComment", type="string", nullable=true),
 *     @OA\Property(
 *         property="decidedBy",
 *         type="object",
 *         nullable=true,
 *         description="The user who decided; empNumber is null for a user without an employee, whose name is then the user name",
 *         @OA\Property(property="empNumber", type="integer", nullable=true),
 *         @OA\Property(property="name", type="string")
 *     ),
 *     @OA\Property(property="decidedAt", type="string", nullable=true, description="UTC, ISO 8601"),
 *     @OA\Property(property="createdAt", type="string", description="UTC, ISO 8601"),
 *     @OA\Property(property="attachmentCount", type="integer")
 * )
 */
class WfoHometownRequestModel implements Normalizable
{
    public const UTC_FORMAT = 'Y-m-d\\TH:i:s\\Z';

    private WfoHometownRequest $request;
    private ?int $attachmentCount;
    /**
     * @var array<int, array{empNumber: int, firstName: string, lastName: string}>|null
     */
    private ?array $employeeNames;
    /**
     * @var array<int, int>|null
     */
    private ?array $workWeek;

    /**
     * @param array<int, array{empNumber: int, firstName: string, lastName: string}>|null $employeeNames
     *        at least the consulted managers, by emp number (null: read here)
     * @param array<int, int>|null $workWeek WfoInputDao::getWorkWeek() (null: read here)
     */
    public function __construct(
        WfoHometownRequest $request,
        ?int $attachmentCount = null,
        ?array $employeeNames = null,
        ?array $workWeek = null
    ) {
        $this->request = $request;
        $this->attachmentCount = $attachmentCount;
        $this->employeeNames = $employeeNames;
        $this->workWeek = $workWeek;
    }

    public function toArray(): array
    {
        $request = $this->request;
        $employee = $request->getEmployee();
        $fromDate = $request->getFromDate()->format('Y-m-d');
        $toDate = $request->getToDate()->format('Y-m-d');
        return [
            'id' => $request->getId(),
            'employee' => [
                'empNumber' => $employee->getEmpNumber(),
                'firstName' => $employee->getFirstName(),
                'lastName' => $employee->getLastName(),
                'employeeId' => $employee->getEmployeeId(),
                'terminationId' => $employee->getEmployeeTerminationRecord()?->getId(),
            ],
            'requestedFrom' => $request->getRequestedFrom()->format('Y-m-d'),
            'requestedTo' => $request->getRequestedTo()->format('Y-m-d'),
            'fromDate' => $fromDate,
            'toDate' => $toDate,
            'workDays' => self::countWorkDays(
                $this->workWeek ?? (new WfoInputDao())->getWorkWeek(),
                $fromDate,
                $toDate
            ),
            'homeTown' => $request->getHomeTown(),
            'reason' => $request->getReason(),
            'status' => $request->getStatus(),
            'source' => $request->getSource(),
            'consulted' => $this->getConsulted(),
            'decisionComment' => $request->getDecisionComment(),
            'decidedBy' => $this->getDecidedBy(),
            'decidedAt' => $request->getDecidedAt()?->format(self::UTC_FORMAT),
            'createdAt' => $request->getCreatedAt()->format(self::UTC_FORMAT),
            'attachmentCount' => $this->attachmentCount ?? (new WfoAttachmentDao())
                ->countAttachments(WfoAttachment::OWNER_HOMETOWN, $request->getId()),
        ];
    }

    /**
     * Working days of the work week in from..to, as HometownService::preview() counts them
     * @param array<int, int> $workWeek
     */
    public static function countWorkDays(array $workWeek, string $from, string $to): int
    {
        $workDays = 0;
        for ($day = new DateTimeImmutable($from); $day->format('Y-m-d') <= $to; $day = $day->modify('+1 day')) {
            if (($workWeek[EngineSupport::isoWeekday($day->format('Y-m-d'))] ?? WorkWeek::WORKWEEK_LENGTH_NON_WORKING_DAY)
                !== WorkWeek::WORKWEEK_LENGTH_NON_WORKING_DAY) {
                $workDays++;
            }
        }
        return $workDays;
    }

    private function getConsulted(): array
    {
        $empNumbers = $this->request->getConsulted() ?? [];
        $names = $this->employeeNames ?? (new WfoHometownDao())->getEmployeeNames($empNumbers);
        $consulted = [];
        foreach ($empNumbers as $empNumber) {
            if (isset($names[$empNumber])) {
                $consulted[] = $names[$empNumber];
            }
        }
        return $consulted;
    }

    private function getDecidedBy(): ?array
    {
        $user = $this->request->getDecidedBy();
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
