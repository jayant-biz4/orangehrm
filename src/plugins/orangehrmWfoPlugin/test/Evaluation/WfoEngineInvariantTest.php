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

namespace OrangeHRM\Tests\Wfo\Evaluation;

use OrangeHRM\Entity\WfoDayResult;
use OrangeHRM\Wfo\Evaluation\WfoEngine;
use PHPUnit\Framework\TestCase;

/**
 * Fork patch (WFO)
 *
 * Make-up matching invariants over seeded random histories.
 *
 * @group Wfo
 * @group Evaluation
 */
class WfoEngineInvariantTest extends TestCase
{
    private const START = '2027-01-04';
    private const WEEKS = 12;
    private const SECOND_SCHEDULE_FROM = '2027-02-15'; // week 7
    private const AS_OF = '2027-03-28';

    public function testSeededRandomInvariants(): void
    {
        mt_srand(20270104);
        $statuses = [];
        for ($run = 0; $run < 50; $run++) {
            foreach ($this->assertInvariants($run, $this->randomInputs()) as $status) {
                $statuses[$status] = true;
            }
        }
        // The histories must exercise matching, not pass vacuously.
        $this->assertArrayHasKey(WfoDayResult::STATUS_MADE_UP, $statuses);
        $this->assertArrayHasKey(WfoDayResult::STATUS_VIOLATION, $statuses);
    }

    private function randomInputs(): EmployeeInputsBuilder
    {
        $first = EmployeeInputsBuilder::TUE | EmployeeInputsBuilder::THU;
        $second = EmployeeInputsBuilder::MON | EmployeeInputsBuilder::WED;
        $b = (new EmployeeInputsBuilder())->schedule(self::SECOND_SCHEDULE_FROM, $second);
        for ($week = 0; $week < self::WEEKS; $week++) {
            $monday = self::addDays(self::START, 7 * $week);
            $weekdays = $monday < self::SECOND_SCHEDULE_FROM ? $first : $second;
            $expected = [];
            $others = [];
            for ($i = 0; $i < 5; $i++) {
                $date = self::addDays($monday, $i);
                if (($weekdays & (1 << $i)) !== 0) {
                    $expected[] = $date;
                } else {
                    $others[] = $date;
                }
            }
            $misses = min(mt_rand(0, 3), count($expected));
            shuffle($expected);
            foreach (array_slice($expected, $misses) as $date) {
                $b->present($date);
            }
            foreach ($others as $date) {
                if (mt_rand(0, 2) === 0) {
                    $b->present($date);
                }
            }
        }
        return $b;
    }

    /**
     * @return string[] the statuses seen
     */
    private function assertInvariants(int $run, EmployeeInputsBuilder $b): array
    {
        $result = (new WfoEngine())->evaluate($b->build(), self::AS_OF, self::AS_OF);
        $days = $result->days;
        $usedFor = [];
        foreach ($days as $date => $day) {
            if ($day->status === WfoDayResult::STATUS_EXTRA && $day->makeupFor !== null) {
                $this->assertNotContains($day->makeupFor, $usedFor, "run $run: $day->makeupFor matched twice");
                $usedFor[] = $day->makeupFor;
                $this->assertSame($date, $days[$day->makeupFor]->makeupDay, "run $run: $date ↔ $day->makeupFor");
            }
            if ($day->status === WfoDayResult::STATUS_VIOLATION) {
                $this->assertTrue($day->isFinal, "run $run: violation on $date not final");
            }
            if ($day->status === WfoDayResult::STATUS_MADE_UP) {
                $this->assertGreaterThan($date, $day->makeupDay, "run $run: $date made up too early");
                $this->assertLessThanOrEqual($day->windowEnd, $day->makeupDay, "run $run: $date made up after its window");
            }
        }
        $this->assertNotEmpty($result->periods, "run $run: no periods");
        foreach ($result->periods as $start => $period) {
            $expected = 0;
            $excused = 0;
            $achieved = 0;
            foreach ($days as $date => $day) {
                if ($date < $start || $date > $period->periodEnd) {
                    continue;
                }
                $expected += $day->expected !== WfoDayResult::EXPECTED_NONE ? 1 : 0;
                $excused += in_array($day->status, [WfoDayResult::STATUS_EXCUSED, WfoDayResult::STATUS_EXCUSED_PENDING], true) ? 1 : 0;
                $achieved += in_array(
                    $day->status,
                    [WfoDayResult::STATUS_ATTENDED, WfoDayResult::STATUS_ATTENDED_MANUAL, WfoDayResult::STATUS_MADE_UP],
                    true
                ) ? 1 : 0;
            }
            $this->assertSame($expected - $excused, $period->required, "run $run: required in week $start");
            $this->assertSame($achieved, $period->achieved, "run $run: achieved in week $start");
        }
        return array_map(fn ($day) => $day->status, $days);
    }

    private static function addDays(string $date, int $days): string
    {
        return date('Y-m-d', strtotime("$date +$days day"));
    }
}
