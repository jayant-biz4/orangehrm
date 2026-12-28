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
use OrangeHRM\Wfo\Exception\WfoEmployeeLockedException;
use Throwable;

/**
 * Fork patch (WFO)
 * Serialises changes to one employee's WFO setup: a MySQL named lock per employee, plus a transaction.
 */
class WfoEmployeeLock
{
    use EntityManagerHelperTrait;

    public const TIMEOUT_SECONDS = 10;
    public const LOCK_FAILED_MESSAGE = "The employee's WFO setup is being changed by another request, try again";

    /**
     * Runs $fn in a transaction while holding the lock `wfo_emp_<empNumber>`. The lock is always released.
     * @template T
     * @param callable(): T $fn
     * @return T
     * @throws WfoEmployeeLockedException when the lock isn't free within getTimeoutSeconds()
     */
    public function run(int $empNumber, callable $fn)
    {
        $connection = $this->getEntityManager()->getConnection();
        $name = 'wfo_emp_' . $empNumber;
        if ((int)$connection->fetchOne('SELECT GET_LOCK(?, ?)', [$name, $this->getTimeoutSeconds()]) !== 1) {
            throw new WfoEmployeeLockedException(self::LOCK_FAILED_MESSAGE);
        }
        try {
            $this->beginTransaction();
            try {
                $result = $fn();
                $this->commitTransaction();
            } catch (Throwable $e) {
                $this->rollBackTransaction();
                throw $e;
            }
            return $result;
        } finally {
            $connection->fetchOne('SELECT RELEASE_LOCK(?)', [$name]);
        }
    }

    /**
     * Seconds to wait for the lock
     */
    public function getTimeoutSeconds(): int
    {
        return self::TIMEOUT_SECONDS;
    }
}
