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

use OrangeHRM\Core\Api\V2\Serializer\Normalizable;
use OrangeHRM\Entity\WfoRoleRule;

/**
 * @OA\Schema(
 *     schema="Wfo-RoleRuleModel",
 *     type="object",
 *     @OA\Property(property="id", type="integer"),
 *     @OA\Property(property="role", type="string", enum={"HR", "VIEWER"}),
 *     @OA\Property(property="ruleType", type="string", enum={"SUBUNIT", "JOB_TITLE", "USER"}),
 *     @OA\Property(property="refId", type="integer"),
 *     @OA\Property(
 *         property="refName",
 *         type="string",
 *         nullable=true,
 *         description="Sub-unit name, job title name or user name; null if the ref no longer exists"
 *     ),
 *     @OA\Property(property="employeeName", type="string", nullable=true, description="USER rules only")
 * )
 */
class WfoRoleRuleModel implements Normalizable
{
    /**
     * @var array see WfoRoleRuleDao::getRoleRuleRows
     */
    private array $row;

    public function __construct(array $row)
    {
        $this->row = $row;
    }

    public function toArray(): array
    {
        $row = $this->row;
        $refName = null;
        $employeeName = null;
        switch ($row['ruleType']) {
            case WfoRoleRule::RULE_TYPE_SUBUNIT:
                $refName = $row['subunitName'];
                break;
            case WfoRoleRule::RULE_TYPE_JOB_TITLE:
                $refName = $row['jobTitleName'];
                break;
            case WfoRoleRule::RULE_TYPE_USER:
                $refName = $row['userName'];
                if ($row['empFirstName'] !== null) {
                    $employeeName = trim($row['empFirstName'] . ' ' . $row['empLastName']);
                }
                break;
        }
        return [
            'id' => $row['id'],
            'role' => $row['role'],
            'ruleType' => $row['ruleType'],
            'refId' => $row['refId'],
            'refName' => $refName,
            'employeeName' => $employeeName,
        ];
    }
}
