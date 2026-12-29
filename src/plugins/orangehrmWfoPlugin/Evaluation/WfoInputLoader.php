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

use DateTimeImmutable;
use DateTimeZone;
use OrangeHRM\Attendance\Service\AttendanceSourceService;
use OrangeHRM\Wfo\Dao\WfoEmployeeSetupDao;
use OrangeHRM\Wfo\Dao\WfoHometownDao;
use OrangeHRM\Wfo\Dao\WfoInputDao;
use OrangeHRM\Wfo\Dao\WfoPolicyDao;
use OrangeHRM\Wfo\Service\WfoSettingsService;
use OrangeHRM\Wfo\Traits\Service\WfoClockTrait;

/**
 * Fork patch (WFO)
 *
 * Turns database rows into the engine's EmployeeInputs, in batches of 50 employees. Dated inputs cover go-live to
 * today + 28, the widest evaluation range, unless the caller gives a narrower range.
 */
class WfoInputLoader
{
    use WfoClockTrait;

    public const BATCH_SIZE = 50;
    public const DAYS_AHEAD = 28;
    public const NO_SOURCE_EVER = '1970-01-01';

    private ?WfoInputDao $wfoInputDao = null;
    private ?WfoEmployeeSetupDao $wfoEmployeeSetupDao = null;
    private ?WfoHometownDao $wfoHometownDao = null;
    private ?WfoPolicyDao $wfoPolicyDao = null;
    private ?WfoSettingsService $wfoSettingsService = null;
    private ?AttendanceSourceService $attendanceSourceService = null;

    public function getWfoInputDao(): WfoInputDao
    {
        return $this->wfoInputDao ??= new WfoInputDao();
    }

    public function getWfoHometownDao(): WfoHometownDao
    {
        return $this->wfoHometownDao ??= new WfoHometownDao();
    }

    public function getWfoEmployeeSetupDao(): WfoEmployeeSetupDao
    {
        return $this->wfoEmployeeSetupDao ??= new WfoEmployeeSetupDao();
    }

    public function getWfoPolicyDao(): WfoPolicyDao
    {
        return $this->wfoPolicyDao ??= new WfoPolicyDao();
    }

    public function getWfoSettingsService(): WfoSettingsService
    {
        return $this->wfoSettingsService ??= new WfoSettingsService();
    }

    public function getAttendanceSourceService(): AttendanceSourceService
    {
        return $this->attendanceSourceService ??= new AttendanceSourceService();
    }

    /**
     * Used by the settings service and the input DAO as well
     */
    public function setAttendanceSourceService(AttendanceSourceService $attendanceSourceService): void
    {
        $this->attendanceSourceService = $attendanceSourceService;
        $this->getWfoSettingsService()->setAttendanceSourceService($attendanceSourceService);
        $this->getWfoInputDao()->setAttendanceSourceService($attendanceSourceService);
    }

    /**
     * @param int[] $empNumbers
     * @param string $today local 'Y-m-d'
     * @param string|null $from with $to: load leave, holidays, exceptions (also by make-up date), home town,
     *     presence and corrections of from..to only (default go-live to today + 28)
     * @return array<int, EmployeeInputs> by empNumber; only employees with an assignment, none before go-live is set
     */
    public function load(array $empNumbers, string $today, ?string $from = null, ?string $to = null): array
    {
        $goLive = $this->getWfoSettingsService()->getGoLiveDate();
        if ($goLive === null) {
            return [];
        }
        $ranged = $from !== null && $to !== null;
        $goLiveDate = $goLive->format('Y-m-d');
        if (!$ranged) {
            $from = $goLiveDate;
            $to = (new DateTimeImmutable($today))->modify('+' . self::DAYS_AHEAD . ' days')->format('Y-m-d');
        }
        $shared = [
            'goLiveDate' => $goLiveDate,
            'ranged' => $ranged,
            'workWeek' => $this->getWfoInputDao()->getWorkWeek(),
            'moduleSwitches' => $this->getModuleSwitches(),
            'settings' => $this->getSettings(),
            'noPresenceSourceSince' => $this->getNoPresenceSourceSince(),
            'presenceKeys' => $this->getWfoSettingsService()->getPresenceSources(),
        ];

        $inputs = [];
        $holidaysByLocation = [];
        foreach (array_chunk(array_values(array_unique($empNumbers)), self::BATCH_SIZE) as $batch) {
            $inputs += $this->loadBatch($batch, $from, $to, $shared, $holidaysByLocation);
        }
        return $inputs;
    }

    /**
     * @param int[] $empNumbers
     * @param array<string, array> $holidaysByLocation cache across batches, by location id ('' for none)
     * @return array<int, EmployeeInputs>
     */
    private function loadBatch(array $empNumbers, string $from, string $to, array $shared, array &$holidaysByLocation): array
    {
        $assignments = [];
        foreach ($this->getWfoEmployeeSetupDao()->getAssignmentsOf($empNumbers) as $assignment) {
            $assignments[$assignment->getEmployee()->getEmpNumber()][] = [
                'from' => $assignment->getEffectiveFrom()->format('Y-m-d'),
                'policyId' => $assignment->getPolicy()?->getId(),
            ];
        }
        $empNumbers = array_keys($assignments);
        if ($empNumbers === []) {
            return [];
        }

        $policyIds = array_values(array_unique(array_filter(
            array_merge(...array_map(fn (array $rows) => array_column($rows, 'policyId'), $assignments))
        )));
        $versions = [];
        foreach ($this->getWfoPolicyDao()->getPolicyVersionsOf($policyIds) as $version) {
            $versions[$version->getPolicy()->getId()][] = [
                'from' => $version->getEffectiveFrom()->format('Y-m-d'),
                'id' => $version->getId(),
                'period' => $version->getPeriod(),
                'scheduleType' => $version->getScheduleType(),
                'requiredDays' => $version->getRequiredDays(),
            ];
        }
        $schedules = [];
        foreach ($this->getWfoEmployeeSetupDao()->getSchedulesOf($empNumbers) as $schedule) {
            $schedules[$schedule->getEmployee()->getEmpNumber()][] = [
                'from' => $schedule->getEffectiveFrom()->format('Y-m-d'),
                'weekdays' => $schedule->getWeekdays(),
            ];
        }
        $postings = [];
        foreach ($this->getWfoEmployeeSetupDao()->getPostingsOf($empNumbers) as $posting) {
            $postings[$posting->getEmployee()->getEmpNumber()][] = [
                'from' => $posting->getFromDate()->format('Y-m-d'),
                'to' => $posting->getToDate()?->format('Y-m-d'),
                'clientName' => $posting->getClientName(),
            ];
        }

        $hometown = $shared['ranged']
            ? $this->getWfoHometownDao()->getApprovedPeriodsOf($empNumbers, $from, $to)
            : $this->getWfoHometownDao()->getApprovedPeriodsOf($empNumbers);

        $dao = $this->getWfoInputDao();
        $facts = $dao->getEmployeeFacts($empNumbers);
        $gaps = $dao->getGaps($empNumbers);
        $corrections = $dao->getCorrections($empNumbers, $from, $to);
        $leave = $dao->getLeave($empNumbers, $from, $to);
        $presence = $dao->getPresence($empNumbers, $from, $to, $shared['presenceKeys']);
        $exceptions = $dao->getActiveExceptions($empNumbers, $from, $to, $shared['ranged']);

        $inputs = [];
        foreach ($empNumbers as $empNumber) {
            $fact = $facts[$empNumber];
            $locationKey = (string)$fact['locationId'];
            $holidaysByLocation[$locationKey] ??= $dao->getHolidays($fact['locationId'], $from, $to);
            $policyVersions = [];
            foreach (array_unique(array_filter(array_column($assignments[$empNumber], 'policyId'))) as $policyId) {
                $policyVersions[$policyId] = $versions[$policyId] ?? [];
            }

            $inputs[$empNumber] = new EmployeeInputs(
                $empNumber,
                $fact['joined'],
                $shared['goLiveDate'],
                $this->withTermination($gaps[$empNumber] ?? [], $fact['terminatedOn']),
                $shared['moduleSwitches'],
                $assignments[$empNumber],
                $policyVersions,
                $schedules[$empNumber] ?? [],
                $postings[$empNumber] ?? [],
                $shared['workWeek'],
                $holidaysByLocation[$locationKey],
                $leave[$empNumber] ?? [],
                $presence[$empNumber] ?? [],
                $corrections[$empNumber] ?? [],
                $this->withDecisionDates($exceptions[$empNumber] ?? []),
                $shared['settings'],
                $shared['noPresenceSourceSince'],
                $hometown[$empNumber] ?? [],
            );
        }
        return $inputs;
    }

    /**
     * Safety net (spec 4.2): an employee terminated now with no open gap row is not employed after the
     * termination date
     * @param list<array{from: string, to: ?string}> $gaps
     * @return list<array{from: string, to: ?string}>
     */
    private function withTermination(array $gaps, ?string $terminatedOn): array
    {
        if ($terminatedOn === null || in_array(null, array_column($gaps, 'to'), true)) {
            return $gaps;
        }
        $gaps[] = ['from' => $terminatedOn, 'to' => null];
        usort($gaps, fn (array $a, array $b) => $a['from'] <=> $b['from']);
        return $gaps;
    }

    /**
     * @param array<string, array{status: string, makeupDate: ?string, decidedAt: ?string}> $exceptions
     * @return array<string, array{status: string, makeupDate: ?string, decidedOn: ?string}> decidedOn is local
     */
    private function withDecisionDates(array $exceptions): array
    {
        $utc = new DateTimeZone('UTC');
        return array_map(
            fn (array $exception) => [
                'status' => $exception['status'],
                'makeupDate' => $exception['makeupDate'],
                'decidedOn' => $exception['decidedAt'] === null ? null : $this->getWfoClock()
                    ->toLocalDate(new DateTimeImmutable($exception['decidedAt'], $utc))->format('Y-m-d'),
            ],
            $exceptions
        );
    }

    /**
     * @return list<array{date: string, on: bool}> local date of each change, oldest first
     */
    private function getModuleSwitches(): array
    {
        $utc = new DateTimeZone('UTC');
        return array_map(
            fn (array $switch) => [
                'date' => $this->getWfoClock()->toLocalDate(new DateTimeImmutable($switch['changedAt'], $utc))
                    ->format('Y-m-d'),
                'on' => $switch['on'],
            ],
            $this->getWfoInputDao()->getModuleSwitches()
        );
    }

    /**
     * @return array<string, list<array{from: string, value: string}>> name => versions, oldest first
     */
    private function getSettings(): array
    {
        $settings = [];
        foreach ($this->getWfoSettingsService()->getWfoSettingDao()->getSettingHistory() as $setting) {
            $settings[$setting->getName()][] = [
                'from' => $setting->getEffectiveFrom()->format('Y-m-d'),
                'value' => $setting->getValue(),
            ];
        }
        return $settings;
    }

    /**
     * Plan ruling 6: null while a configured presence source is active; else the latest local date one of them
     * was switched off, or 1970-01-01 when none of them ever was
     */
    private function getNoPresenceSourceSince(): ?string
    {
        $settingsService = $this->getWfoSettingsService();
        if ($settingsService->hasActivePresenceSource()) {
            return null;
        }
        $since = null;
        foreach ($settingsService->getPresenceSources() as $key) {
            foreach ($this->getAttendanceSourceService()->getStatusChanges($key) as $change) {
                if (!$change->isEnabled()) {
                    $date = $this->getWfoClock()->toLocalDate($change->getChangedAt())->format('Y-m-d');
                    $since = max($since ?? $date, $date);
                }
            }
        }
        return $since ?? self::NO_SOURCE_EVER;
    }
}
