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
 *     schema="Wfo-JobTitleDefaultModel",
 *     type="object",
 *     @OA\Property(property="jobTitleId", type="integer"),
 *     @OA\Property(property="jobTitleName", type="string"),
 *     @OA\Property(property="policyId", type="integer", nullable=true),
 *     @OA\Property(property="policyName", type="string", nullable=true)
 * )
 */
class WfoJobTitleDefaultModel implements Normalizable
{
    /**
     * @var array see WfoPolicyDao::getJobTitleDefaultRows
     */
    private array $row;

    public function __construct(array $row)
    {
        $this->row = $row;
    }

    public function toArray(): array
    {
        return [
            'jobTitleId' => $this->row['jobTitleId'],
            'jobTitleName' => $this->row['jobTitleName'],
            'policyId' => $this->row['policyId'],
            'policyName' => $this->row['policyName'],
        ];
    }
}
