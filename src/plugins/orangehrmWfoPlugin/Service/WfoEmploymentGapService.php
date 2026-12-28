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

use Doctrine\DBAL\Connection;
use OrangeHRM\Core\Traits\ORM\EntityManagerHelperTrait;
use OrangeHRM\Wfo\Exception\WfoEmployeeLockedException;
use OrangeHRM\Wfo\Traits\Service\EvaluateAfterWriteTrait;
use OrangeHRM\Wfo\Traits\Service\WfoClockTrait;
use Throwable;

/**
 * Fork patch (WFO)
 * Keeps the employment gaps (FR-5.10) in step with PIM. OrangeHRM forgets a termination when the employee is
 * re-activated; the gap rows keep it. A terminated employee with no open gap gets one starting on the termination
 * date; an active employee with an open gap has it closed today. Gaps are recorded whether or not the WFO module
 * is on, so the history is complete.
 */
class WfoEmploymentGapService
{
    use EntityManagerHelperTrait;
    use EvaluateAfterWriteTrait;
    use WfoClockTrait;

    private ?WfoEmployeeLock $wfoEmployeeLock = null;

    public function getWfoEmployeeLock(): WfoEmployeeLock
    {
        return $this->wfoEmployeeLock ??= new WfoEmployeeLock();
    }

    public function setWfoEmployeeLock(WfoEmployeeLock $wfoEmployeeLock): void
    {
        $this->wfoEmployeeLock = $wfoEmployeeLock;
    }

    /**
     * After a PIM save of the employee. Evaluates them when their gaps changed.
     */
    public function onEmployeeSaved(int $empNumber): void
    {
        if ($this->changedEmployees([$empNumber]) === []) {
            return;
        }
        $changed = $this->getWfoEmployeeLock()->run($empNumber, fn () => $this->reconcile($empNumber));
        if ($changed) {
            $this->evaluateAfterWrite([$empNumber]);
        }
    }

    /**
     * Nightly safety net: every employee, in bulk. Evaluates the employees whose gaps changed.
     * @return int[] the employees whose gaps changed
     */
    public function sync(): array
    {
        $changed = [];
        foreach ($this->changedEmployees(null) as $empNumber) {
            try {
                if ($this->getWfoEmployeeLock()->run($empNumber, fn () => $this->reconcile($empNumber))) {
                    $changed[] = $empNumber;
                }
            } catch (WfoEmployeeLockedException $e) {
                // The next night retries
                $this->getLogger()->warning('WFO gap sync skipped a locked employee', ['empNumber' => $empNumber]);
            } catch (Throwable $e) {
                $this->getLogger()->error(
                    'WFO gap sync failed for an employee',
                    ['empNumber' => $empNumber, 'exception' => $e->getMessage()]
                );
            }
        }
        $this->evaluateAfterWrite($changed);
        return $changed;
    }

    /**
     * Employees whose gap rows disagree with PIM: terminated with no open gap (or one opened on another date),
     * or active with an open gap. Two queries whatever the number of employees.
     * @param int[]|null $empNumbers null for everyone
     * @return int[]
     */
    private function changedEmployees(?array $empNumbers): array
    {
        $terminated = $this->terminationDates($empNumbers);
        $open = $this->openGaps($empNumbers);
        $changed = [];
        foreach ($terminated as $empNumber => $date) {
            if (($open[$empNumber] ?? null) !== $date) {
                $changed[$empNumber] = true;
            }
        }
        foreach ($open as $empNumber => $date) {
            if (!isset($terminated[$empNumber])) {
                $changed[$empNumber] = true;
            }
        }
        return array_keys($changed);
    }

    /**
     * Inside the employee's lock: brings their gap rows in step with PIM.
     * @return bool whether a row was written
     */
    private function reconcile(int $empNumber): bool
    {
        $terminatedOn = $this->terminationDates([$empNumber])[$empNumber] ?? null;
        $open = $this->openGaps([$empNumber])[$empNumber] ?? null;
        $connection = $this->getEntityManager()->getConnection();
        if ($terminatedOn === null) {
            if ($open === null) {
                return false;
            }
            $connection->executeStatement(
                'UPDATE ohrm_wfo_employment_gap SET reactivated_on = ? WHERE emp_number = ? AND reactivated_on IS NULL',
                [$this->getWfoClock()->today()->format('Y-m-d'), $empNumber]
            );
            return true;
        }
        if ($open === $terminatedOn) {
            return false;
        }
        if ($open === null) {
            $connection->insert('ohrm_wfo_employment_gap', ['emp_number' => $empNumber, 'terminated_on' => $terminatedOn]);
            return true;
        }
        // The termination date was edited while the gap is open
        $connection->executeStatement(
            'UPDATE ohrm_wfo_employment_gap SET terminated_on = ? WHERE emp_number = ? AND reactivated_on IS NULL',
            [$terminatedOn, $empNumber]
        );
        return true;
    }

    /**
     * @param int[]|null $empNumbers
     * @return array<int, string> empNumber => termination date (Y-m-d) of the employees terminated now
     */
    private function terminationDates(?array $empNumbers): array
    {
        $sql = 'SELECT e.emp_number, t.termination_date FROM hs_hr_employee e
                 JOIN ohrm_emp_termination t ON t.id = e.termination_id';
        return $this->fetchMap($sql, 'e.emp_number', $empNumbers);
    }

    /**
     * @param int[]|null $empNumbers
     * @return array<int, string> empNumber => terminated_on of the open gap
     */
    private function openGaps(?array $empNumbers): array
    {
        $sql = 'SELECT g.emp_number, MIN(g.terminated_on) FROM ohrm_wfo_employment_gap g WHERE g.reactivated_on IS NULL';
        return $this->fetchMap($sql, 'g.emp_number', $empNumbers, ' GROUP BY g.emp_number');
    }

    /**
     * @param int[]|null $empNumbers
     * @return array<int, string>
     */
    private function fetchMap(string $sql, string $empColumn, ?array $empNumbers, string $suffix = ''): array
    {
        $glue = str_contains($sql, ' WHERE ') ? ' AND ' : ' WHERE ';
        $params = [];
        $types = [];
        if ($empNumbers !== null) {
            $sql .= $glue . $empColumn . ' IN (:empNumbers)';
            $params['empNumbers'] = array_values($empNumbers);
            $types['empNumbers'] = Connection::PARAM_INT_ARRAY;
        }
        $map = [];
        foreach ($this->getEntityManager()->getConnection()->fetchAllNumeric($sql . $suffix, $params, $types) as [$emp, $date]) {
            $map[(int)$emp] = (string)$date;
        }
        return $map;
    }
}
