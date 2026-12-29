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

use OrangeHRM\Wfo\Evaluation\EmployeeInputs;

/**
 * Fork patch (WFO)
 *
 * Builds engine inputs for the Standard scenario: Weekly FIXED 2, schedule Tue + Thu from Mon 4 Jan 2027.
 */
class EmployeeInputsBuilder
{
    public const MON = 0b0000001;
    public const TUE = 0b0000010;
    public const WED = 0b0000100;
    public const THU = 0b0001000;
    public const FRI = 0b0010000;

    private int $empNumber = 1;
    private ?string $joinedDate = null;
    private string $goLiveDate = '2027-01-04';
    private array $gaps = [];
    private array $moduleSwitches = [['date' => '2027-01-01', 'on' => true]];
    private array $assignments = [['from' => '2027-01-04', 'policyId' => 1]];
    private array $versions = [
        1 => [['from' => '2027-01-04', 'id' => 10, 'period' => 'W', 'scheduleType' => 'FIXED', 'requiredDays' => 2]],
    ];
    private array $schedules = [['from' => '2027-01-04', 'weekdays' => 0b0001010]];
    private array $postings = [];
    private array $workWeek = [1 => 0, 2 => 0, 3 => 0, 4 => 0, 5 => 0, 6 => 8, 7 => 8];
    private array $holidays = [];
    private array $leave = [];
    private array $presence = [];
    private array $corrections = [];
    private array $exceptions = [];
    private array $hometown = [];
    private array $settings = [
        'makeup_weeks' => [['from' => '1970-01-01', 'value' => '2']],
        'settling_work_days' => [['from' => '1970-01-01', 'value' => '2']],
        'half_day_excuses' => [['from' => '1970-01-01', 'value' => '0']],
    ];
    private ?string $noPresenceSourceSince = null;

    public function present(string $date, ?string $in = '09:00:00', ?string $out = '18:00:00'): self
    {
        $this->presence[$date] = ['in' => $in, 'out' => $out, 'webOnly' => false];
        return $this;
    }

    /**
     * Marks every date in [$from, $to] whose weekday is in $weekdays present, except $except.
     */
    public function presentOn(string $from, string $to, int $weekdays, array $except = []): self
    {
        for ($d = $from; $d <= $to; $d = date('Y-m-d', strtotime($d . ' +1 day'))) {
            $bit = 1 << ((int)date('N', strtotime($d)) - 1);
            if (($weekdays & $bit) !== 0 && !in_array($d, $except, true)) {
                $this->present($d);
            }
        }
        return $this;
    }

    public function webOnly(string $date): self
    {
        $this->presence[$date] = ['in' => null, 'out' => null, 'webOnly' => true];
        return $this;
    }

    public function holiday(string $date, bool $half = false): self
    {
        $this->holidays[$date] = $half ? 4 : 0;
        return $this;
    }

    public function leave(string $date, string $kind): self
    {
        $this->leave[$date] = $kind;
        return $this;
    }

    public function correction(string $date, bool $present): self
    {
        $this->corrections[$date] = $present;
        return $this;
    }

    public function exception(string $date, string $status, ?string $makeupDate = null, ?string $decidedOn = null): self
    {
        $this->exceptions[$date] = ['status' => $status, 'makeupDate' => $makeupDate, 'decidedOn' => $decidedOn];
        ksort($this->exceptions);
        return $this;
    }

    public function hometown(string $from, string $to): self
    {
        $this->hometown[] = ['from' => $from, 'to' => $to];
        return $this;
    }

    public function joined(string $date): self
    {
        $this->joinedDate = $date;
        return $this;
    }

    /**
     * The first (and only) assignment starts on $date instead of go-live.
     */
    public function assignedFrom(string $date): self
    {
        $this->assignments = [['from' => $date, 'policyId' => 1]];
        return $this;
    }

    public function terminated(string $from, ?string $to = null): self
    {
        $this->gaps[] = ['from' => $from, 'to' => $to];
        return $this;
    }

    /**
     * Module off for the local dates $from..$to. A switch counts from the next day, so the
     * switches are dated the day before $from and on $to.
     */
    public function moduleOff(string $from, string $to): self
    {
        $this->moduleSwitches[] = ['date' => date('Y-m-d', strtotime($from . ' -1 day')), 'on' => false];
        $this->moduleSwitches[] = ['date' => $to, 'on' => true];
        usort($this->moduleSwitches, fn (array $a, array $b) => $a['date'] <=> $b['date']);
        return $this;
    }

    public function posting(string $from, ?string $to = null, string $clientName = 'Northwind Traders'): self
    {
        $this->postings[] = ['from' => $from, 'to' => $to, 'clientName' => $clientName];
        return $this;
    }

    public function policyFrom(
        string $date,
        int $policyId,
        int $versionId,
        int $requiredDays,
        int $weekdays,
        string $scheduleType = 'FIXED'
    ): self {
        $this->addAssignment($date, $policyId);
        $this->versions[$policyId][] = [
            'from' => $date,
            'id' => $versionId,
            'period' => 'W',
            'scheduleType' => $scheduleType,
            'requiredDays' => $requiredDays,
        ];
        usort($this->versions[$policyId], fn (array $a, array $b) => $a['from'] <=> $b['from']);
        return $this->schedule($date, $weekdays);
    }

    public function exempt(string $from): self
    {
        return $this->addAssignment($from, null);
    }

    public function schedule(string $from, int $weekdays): self
    {
        $this->schedules = array_values(array_filter($this->schedules, fn (array $s) => $s['from'] !== $from));
        $this->schedules[] = ['from' => $from, 'weekdays' => $weekdays];
        usort($this->schedules, fn (array $a, array $b) => $a['from'] <=> $b['from']);
        return $this;
    }

    public function noSchedule(): self
    {
        $this->schedules = [];
        return $this;
    }

    public function setting(string $name, string $value, string $from = '1970-01-01'): self
    {
        $rows = array_filter($this->settings[$name] ?? [], fn (array $r) => $r['from'] !== $from);
        $rows[] = ['from' => $from, 'value' => $value];
        usort($rows, fn (array $a, array $b) => $a['from'] <=> $b['from']);
        $this->settings[$name] = $rows;
        return $this;
    }

    public function noPresenceSourceSince(string $date): self
    {
        $this->noPresenceSourceSince = $date;
        return $this;
    }

    public function build(): EmployeeInputs
    {
        return new EmployeeInputs(
            $this->empNumber,
            $this->joinedDate,
            $this->goLiveDate,
            $this->gaps,
            $this->moduleSwitches,
            $this->assignments,
            $this->versions,
            $this->schedules,
            $this->postings,
            $this->workWeek,
            $this->holidays,
            $this->leave,
            $this->presence,
            $this->corrections,
            $this->exceptions,
            $this->settings,
            $this->noPresenceSourceSince,
            $this->hometown,
        );
    }

    private function addAssignment(string $from, ?int $policyId): self
    {
        $this->assignments = array_values(array_filter($this->assignments, fn (array $a) => $a['from'] !== $from));
        $this->assignments[] = ['from' => $from, 'policyId' => $policyId];
        usort($this->assignments, fn (array $a, array $b) => $a['from'] <=> $b['from']);
        return $this;
    }
}
