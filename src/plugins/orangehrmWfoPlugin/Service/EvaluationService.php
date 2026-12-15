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

use DateTimeZone;
use OrangeHRM\Core\Traits\LoggerTrait;
use OrangeHRM\Core\Traits\ORM\EntityManagerHelperTrait;
use OrangeHRM\Wfo\Dao\WfoResultDao;
use OrangeHRM\Wfo\Evaluation\DayResult;
use OrangeHRM\Wfo\Evaluation\EvaluationResult;
use OrangeHRM\Wfo\Evaluation\PeriodResult;
use OrangeHRM\Wfo\Evaluation\WfoEngine;
use OrangeHRM\Wfo\Evaluation\WfoInputLoader;
use OrangeHRM\Wfo\Exception\WfoEmployeeLockedException;
use OrangeHRM\Wfo\Traits\Service\WfoClockTrait;

/**
 * Fork patch (WFO): the one entry point of the evaluation (technical spec §5.3). Loads inputs a batch at a
 * time, runs the engine and replaces each employee's stored day and period rows under the employee lock.
 */
class EvaluationService
{
    use WfoClockTrait;
    use EntityManagerHelperTrait;
    use LoggerTrait;

    /**
     * Local time from which today counts as past (plan ruling 1)
     */
    public const DAY_CLOSES_AT = '23:30';

    private int $batchSize = WfoInputLoader::BATCH_SIZE;
    private ?WfoInputLoader $wfoInputLoader = null;
    private ?WfoEngine $wfoEngine = null;
    private ?WfoResultDao $wfoResultDao = null;
    private ?WfoEmployeeLock $wfoEmployeeLock = null;

    public function getWfoInputLoader(): WfoInputLoader
    {
        return $this->wfoInputLoader ??= new WfoInputLoader();
    }

    public function getWfoEngine(): WfoEngine
    {
        return $this->wfoEngine ??= new WfoEngine();
    }

    public function getWfoResultDao(): WfoResultDao
    {
        return $this->wfoResultDao ??= new WfoResultDao();
    }

    public function getWfoEmployeeLock(): WfoEmployeeLock
    {
        return $this->wfoEmployeeLock ??= new WfoEmployeeLock();
    }

    public function setWfoEmployeeLock(WfoEmployeeLock $wfoEmployeeLock): void
    {
        $this->wfoEmployeeLock = $wfoEmployeeLock;
    }

    /**
     * Employees loaded and evaluated together; the entity manager is cleared between batches
     */
    public function setBatchSize(int $batchSize): void
    {
        $this->batchSize = max(1, $batchSize);
    }

    /**
     * Plan ruling 1: today once the local time is DAY_CLOSES_AT or later, else yesterday ('Y-m-d')
     */
    public function getAsOf(): string
    {
        $now = $this->getWfoClock()->nowUtc()->setTimezone(new DateTimeZone(WfoClock::TIMEZONE));
        return $now->format('H:i') >= self::DAY_CLOSES_AT
            ? $now->format('Y-m-d')
            : $now->modify('-1 day')->format('Y-m-d');
    }

    /**
     * Every employee with an assignment, and every employee with stored rows (whose rows go when they have
     * no assignment any more)
     * @return int employees evaluated
     */
    public function evaluateAll(): int
    {
        return $this->evaluate($this->getWfoResultDao()->getEmpNumbersToEvaluate());
    }

    /**
     * Replaces each employee's day and period rows with a fresh evaluation of their whole history. An
     * employee with no assignment (or before go-live is set) is left with no rows. A locked employee is
     * skipped with a warning.
     * @param int[] $empNumbers
     * @return int employees evaluated
     */
    public function evaluate(array $empNumbers): int
    {
        $clock = $this->getWfoClock();
        $today = $clock->today()->format('Y-m-d');
        $asOf = $this->getAsOf();
        $evaluatedAt = $clock->nowUtc()->format('Y-m-d H:i:s');
        $loader = $this->getWfoInputLoader();

        $evaluated = 0;
        $batches = array_chunk(array_values(array_unique(array_map('intval', $empNumbers))), $this->batchSize);
        foreach ($batches as $i => $batch) {
            // Bounded memory: forget the previous batch's entities. Not before the first batch, so a caller
            // evaluating a few employees after its own write keeps its entities managed.
            if ($i > 0) {
                $this->getEntityManager()->clear();
            }
            $inputs = $loader->load($batch, $today);
            $facts = $loader->getWfoInputDao()->getEmployeeFacts(array_keys($inputs));
            foreach ($batch as $empNumber) {
                $result = isset($inputs[$empNumber])
                    ? $this->getWfoEngine()->evaluate($inputs[$empNumber], $asOf, $today)
                    : new EvaluationResult();
                try {
                    $this->getWfoEmployeeLock()->run(
                        $empNumber,
                        fn () => $this->store($empNumber, $result, $facts[$empNumber] ?? null, $evaluatedAt)
                    );
                    $evaluated++;
                } catch (WfoEmployeeLockedException $e) {
                    $this->getLogger()->warning('WFO evaluation skipped a locked employee', ['empNumber' => $empNumber]);
                }
            }
        }
        return $evaluated;
    }

    /**
     * @param array{locationId: ?int, subunitId: ?int, jobTitleId: ?int}|null $fact the employee's current values
     */
    private function store(int $empNumber, EvaluationResult $result, ?array $fact, string $evaluatedAt): void
    {
        $dao = $this->getWfoResultDao();
        $kept = $dao->getFinalSnapshots($empNumber);
        $current = [
            'location_id' => $fact['locationId'] ?? null,
            'subunit_id' => $fact['subunitId'] ?? null,
            'job_title_id' => $fact['jobTitleId'] ?? null,
        ];
        $common = fn (array $snapshot) => ['emp_number' => $empNumber] + $snapshot + ['evaluated_at' => $evaluatedAt];

        $dayRows = array_map(
            fn (DayResult $day) => $this->dayRow($day) + $common($kept['days'][$day->date] ?? $current),
            array_values($result->days)
        );
        $periodRows = array_map(
            fn (PeriodResult $period) => $this->periodRow($period)
                + $common($kept['periods'][$period->periodStart] ?? $current),
            array_values($result->periods)
        );
        $dao->replaceResults($empNumber, $dayRows, $periodRows);
    }

    private function dayRow(DayResult $day): array
    {
        return [
            'date' => $day->date,
            'policy_version_id' => $day->policyVersionId,
            'expected' => $day->expected,
            'makeup_named' => $day->makeupNamed,
            'status' => $day->status,
            'reason' => $day->reason,
            'present_source' => $day->presentSource,
            'web_punch_only' => $day->webPunchOnly,
            'device_in' => $day->deviceIn,
            'device_out' => $day->deviceOut,
            'makeup_day' => $day->makeupDay,
            'makeup_for' => $day->makeupFor,
            'window_end' => $day->windowEnd,
            'flag_no_approval' => $day->flagNoApproval,
            'is_final' => $day->isFinal,
        ];
    }

    private function periodRow(PeriodResult $period): array
    {
        return [
            'period_start' => $period->periodStart,
            'period_end' => $period->periodEnd,
            'policy_version_id' => $period->policyVersionId,
            'required' => $period->required,
            'achieved' => $period->achieved,
            'excused' => $period->excused,
            'made_up' => $period->madeUp,
            'open_misses' => $period->openMisses,
            'violations' => $period->violations,
            'no_approval_flags' => $period->noApprovalFlags,
            'coverage' => $period->coverage,
            'pace' => $period->pace,
            'status' => $period->status,
            'is_final' => $period->isFinal,
        ];
    }
}
