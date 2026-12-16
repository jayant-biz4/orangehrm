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
use OrangeHRM\Entity\WfoHistory;

/**
 * Fork patch (WFO): one history entry; the user is the acting user (employee name, else user name)
 * @OA\Schema(
 *     schema="Wfo-HistoryModel",
 *     type="object",
 *     @OA\Property(property="id", type="integer"),
 *     @OA\Property(property="entity", type="string"),
 *     @OA\Property(property="entityId", type="integer"),
 *     @OA\Property(property="action", type="string", enum={"CREATE", "UPDATE", "DELETE"}),
 *     @OA\Property(property="oldValue", type="object", nullable=true),
 *     @OA\Property(property="newValue", type="object", nullable=true),
 *     @OA\Property(property="createdAt", type="string", format="date-time", description="UTC"),
 *     @OA\Property(property="bulkAssignmentId", type="integer", nullable=true),
 *     @OA\Property(
 *         property="user",
 *         type="object",
 *         nullable=true,
 *         @OA\Property(property="id", type="integer"),
 *         @OA\Property(property="name", type="string")
 *     )
 * )
 */
class WfoHistoryModel implements Normalizable
{
    public const UTC_FORMAT = 'Y-m-d\\TH:i:s\\Z';

    private WfoHistory $history;

    public function __construct(WfoHistory $history)
    {
        $this->history = $history;
    }

    public function toArray(): array
    {
        $history = $this->history;
        return [
            'id' => $history->getId(),
            'entity' => $history->getEntity(),
            'entityId' => $history->getEntityId(),
            'action' => $history->getAction(),
            'oldValue' => $history->getOldValue(),
            'newValue' => $history->getNewValue(),
            'createdAt' => $history->getCreatedAt()->format(self::UTC_FORMAT),
            'bulkAssignmentId' => $history->getBulkAssignmentId(),
            'user' => $this->getUser(),
        ];
    }

    private function getUser(): ?array
    {
        $user = $this->history->getUser();
        if ($user === null) {
            return null;
        }
        $employee = $user->getEmployee();
        return [
            'id' => $user->getId(),
            'name' => $employee === null
                ? $user->getUserName()
                : trim($employee->getFirstName() . ' ' . $employee->getLastName()),
        ];
    }
}
