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

namespace OrangeHRM\Wfo\Traits\Service;

use OrangeHRM\Core\Traits\LoggerTrait;
use OrangeHRM\Core\Traits\ORM\EntityManagerHelperTrait;
use Throwable;

/**
 * Fork patch (WFO)
 * On-write evaluation (technical spec §5.3): a service that changed employees' WFO inputs evaluates them once its
 * write has committed, so My WFO is current at once.
 */
trait EvaluateAfterWriteTrait
{
    use EvaluationServiceTrait;
    use EntityManagerHelperTrait;
    use LoggerTrait;

    /**
     * Call after the write's lock and transaction have ended. Does nothing inside a caller's transaction (a bulk
     * write, the upload check, a PIM import): that caller evaluates after its own commit, or the nightly run does.
     * A failed evaluation is logged, never thrown: the write stands and the nightly run repairs the results.
     * @param int[] $empNumbers
     */
    protected function evaluateAfterWrite(array $empNumbers): void
    {
        if ($empNumbers === [] || $this->getEntityManager()->getConnection()->isTransactionActive()) {
            return;
        }
        try {
            $this->getEvaluationService()->evaluate($empNumbers);
        } catch (Throwable $e) {
            $this->getLogger()->warning('WFO evaluation after a write failed', [
                'empNumbers' => $empNumbers,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
