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

namespace OrangeHRM\Wfo\Evaluation;

use OrangeHRM\Entity\WfoAssignmentRule;

/**
 * Fork patch (WFO)
 *
 * Picks the assignment rule that decides an employee's policy: the first rule, by sort order, whose criteria all
 * match. Same semantics as WfoLookupDao::getCurrentEmpNumbersMatching(): an empty criterion means "any", a
 * sub-unit includes its descendants (lft/rgt) when the rule includes children, and the location criterion matches
 * when any of the employee's locations is listed. An employee with no job title matches EXCEPT but not ONLY.
 * A named rule matches exactly the employees it lists, whatever their sub-unit, job title or location.
 */
final class AssignmentRuleMatcher
{
    /**
     * @param WfoAssignmentRule[] $rules sorted by sortOrder
     * @param array{empNumber: int, subunitLft: ?int, subunitRgt: ?int, jobTitleId: ?int, locationIds: int[]} $employee
     * @param array<int, array{lft:int, rgt:int}> $subunits by id
     */
    public function match(array $rules, array $employee, array $subunits): ?WfoAssignmentRule
    {
        foreach ($rules as $rule) {
            if ($rule->isNamed()) {
                if (in_array($employee['empNumber'] ?? null, $rule->getEmpNumbers(), true)) {
                    return $rule;
                }
                continue;
            }
            if ($this->matchesSubunit($rule, $employee, $subunits)
                && $this->matchesJobTitle($rule, $employee['jobTitleId'])
                && $this->intersects($rule->getLocationIds(), $employee['locationIds'])
            ) {
                return $rule;
            }
        }
        return null;
    }

    /**
     * @param array<int, array{lft:int, rgt:int}> $subunits
     */
    private function matchesSubunit(WfoAssignmentRule $rule, array $employee, array $subunits): bool
    {
        if ($rule->getSubunitIds() === []) {
            return true;
        }
        $lft = $employee['subunitLft'];
        if ($lft === null) {
            return false;
        }
        foreach ($rule->getSubunitIds() as $subunitId) {
            $subunit = $subunits[$subunitId] ?? null;
            if ($subunit === null) {
                continue;
            }
            if ($rule->isIncludeChildren()
                ? $lft >= $subunit['lft'] && $lft <= $subunit['rgt']
                : $lft === $subunit['lft']
            ) {
                return true;
            }
        }
        return false;
    }

    private function matchesJobTitle(WfoAssignmentRule $rule, ?int $jobTitleId): bool
    {
        switch ($rule->getJobTitleMode()) {
            case WfoAssignmentRule::JOB_TITLES_ONLY:
                return $jobTitleId !== null && in_array($jobTitleId, $rule->getJobTitleIds(), true);
            case WfoAssignmentRule::JOB_TITLES_EXCEPT:
                return $jobTitleId === null || !in_array($jobTitleId, $rule->getJobTitleIds(), true);
            default:
                return true;
        }
    }

    /**
     * @param int[] $ids
     * @param int[] $employeeIds
     */
    private function intersects(array $ids, array $employeeIds): bool
    {
        return $ids === [] || array_intersect($employeeIds, $ids) !== [];
    }
}
