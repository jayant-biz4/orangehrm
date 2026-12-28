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

/**
 * Fork patch (WFO)
 * The employees created during this request that still need their first assignment, and the policy WfoHr chose
 * on Add Employee (if any) for the next one created
 */
class WfoNewEmployees
{
    /**
     * @var array<int, true>
     */
    private array $pending = [];

    private bool $chosen = false;
    private ?int $chosenPolicyId = null;

    public function add(int $empNumber): void
    {
        $this->pending[$empNumber] = true;
    }

    /**
     * @return bool whether the employee was pending (it no longer is)
     */
    public function take(int $empNumber): bool
    {
        if (!isset($this->pending[$empNumber])) {
            return false;
        }
        unset($this->pending[$empNumber]);
        return true;
    }

    /**
     * @param int|null $policyId null = Exempt
     */
    public function choose(?int $policyId): void
    {
        $this->chosen = true;
        $this->chosenPolicyId = $policyId;
    }

    /**
     * The choice for the next new employee, then forgotten
     * @return array{chosen: bool, policyId: int|null}
     */
    public function takeChoice(): array
    {
        $choice = ['chosen' => $this->chosen, 'policyId' => $this->chosenPolicyId];
        $this->chosen = false;
        $this->chosenPolicyId = null;
        return $choice;
    }
}
