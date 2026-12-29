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

use OrangeHRM\Core\Traits\ORM\EntityManagerHelperTrait;
use OrangeHRM\Entity\Employee;
use OrangeHRM\Entity\ReportTo;
use OrangeHRM\Entity\WfoRoleRule;
use OrangeHRM\Wfo\Dao\WfoRoleRuleDao;

/**
 * Fork patch (WFO)
 * The managers of an employee for the home-town emails: their direct supervisors (Report-to) plus their DM. The
 * DM is found by walking up Report-to level by level (supervisors, then theirs, ...): the first level holding
 * any WFO Viewer gives the DM(s) and the walk stops there. A Viewer counts whether or not they have a work email
 * (one without email gets no mail; the walk does not go past them).
 */
class HometownManagerResolver
{
    use EntityManagerHelperTrait;

    private ?WfoRoleRuleDao $wfoRoleRuleDao = null;

    public function getWfoRoleRuleDao(): WfoRoleRuleDao
    {
        return $this->wfoRoleRuleDao ??= new WfoRoleRuleDao();
    }

    /**
     * @return Employee[] each once, never the employee
     */
    public function getManagers(Employee $employee): array
    {
        $viewers = [];
        foreach ($this->getWfoRoleRuleDao()->getEmployeesWithRole(WfoRoleRule::ROLE_VIEWER, false) as $viewer) {
            $viewers[$viewer->getEmpNumber()] = $viewer;
        }

        $managers = [];
        $visited = [$employee->getEmpNumber() => true];
        $level = [$employee->getEmpNumber()];
        $isDirect = true;
        while ($level !== []) {
            $next = [];
            foreach ($this->getSupervisorEmpNumbers($level) as $empNumber) {
                if (isset($visited[$empNumber])) {
                    continue;
                }
                $visited[$empNumber] = true;
                $next[] = $empNumber;
            }
            if ($isDirect) {
                foreach ($next as $empNumber) {
                    $managers[$empNumber] = null;
                }
                $isDirect = false;
            }
            $dms = array_values(array_filter($next, fn (int $empNumber) => isset($viewers[$empNumber])));
            if ($dms !== []) {
                foreach ($dms as $empNumber) {
                    $managers[$empNumber] = null;
                }
                break;
            }
            $level = $next;
        }

        $result = [];
        foreach (array_keys($managers) as $empNumber) {
            $manager = $viewers[$empNumber] ?? $this->getEntityManager()->find(Employee::class, $empNumber);
            if ($manager !== null) {
                $result[] = $manager;
            }
        }
        return $result;
    }

    /**
     * @param int[] $subordinates
     * @return int[]
     */
    private function getSupervisorEmpNumbers(array $subordinates): array
    {
        $q = $this->createQueryBuilder(ReportTo::class, 'reportTo')
            ->select('IDENTITY(reportTo.supervisor) AS empNumber')
            ->andWhere('IDENTITY(reportTo.subordinate) IN (:subordinates)')
            ->setParameter('subordinates', $subordinates)
            ->addOrderBy('empNumber', 'ASC');
        return array_values(array_unique(array_map('intval', array_column($q->getQuery()->getArrayResult(), 'empNumber'))));
    }
}
