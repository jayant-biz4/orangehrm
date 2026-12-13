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

/**
 * Fork patch (WFO)
 * @OA\Schema(
 *     schema="Wfo-NeedsSetupModel",
 *     type="object",
 *     @OA\Property(property="empNumber", type="integer"),
 *     @OA\Property(property="name", type="string"),
 *     @OA\Property(property="employeeId", type="string", nullable=true),
 *     @OA\Property(
 *         property="reasons",
 *         type="array",
 *         @OA\Items(
 *             type="string",
 *             enum={"NO_POLICY", "NO_VALID_SCHEDULE", "INACTIVE_POLICY", "DIFFERS_FROM_JOB_TITLE_DEFAULT",
 *             "NO_LOCATION", "NOT_SEEN_ON_DEVICE"}
 *         )
 *     ),
 *     @OA\Property(
 *         property="policyName",
 *         type="string",
 *         nullable=true,
 *         description="Of the assignment in force, or else the next one; null when none or Exempt"
 *     ),
 *     @OA\Property(property="exempt", type="boolean"),
 *     @OA\Property(property="effectiveFrom", type="string", format="date", nullable=true)
 * )
 */
class WfoNeedsSetupModel implements Normalizable
{
    /**
     * @var array see WfoNeedsSetupDao::getNeedsSetup
     */
    private array $row;

    public function __construct(array $row)
    {
        $this->row = $row;
    }

    public function toArray(): array
    {
        return [
            'empNumber' => $this->row['empNumber'],
            'name' => $this->row['name'],
            'employeeId' => $this->row['employeeId'],
            'reasons' => $this->row['reasons'],
            'policyName' => $this->row['policyName'],
            'exempt' => $this->row['exempt'],
            'effectiveFrom' => $this->row['effectiveFrom'],
        ];
    }
}
