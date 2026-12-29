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

use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use InvalidArgumentException;
use OrangeHRM\Core\Api\V2\Exception\ForbiddenException;
use OrangeHRM\Core\Api\V2\Exception\InvalidParamException;
use OrangeHRM\Core\Traits\ORM\EntityManagerHelperTrait;
use OrangeHRM\Entity\Employee;
use OrangeHRM\Entity\WfoAssignment;
use OrangeHRM\Entity\WfoPolicyVersion;
use OrangeHRM\Entity\WfoSchedule;
use OrangeHRM\Wfo\Api\Model\WfoScheduleModel;
use OrangeHRM\Wfo\Dao\WfoEmployeeSetupDao;
use OrangeHRM\Wfo\Dao\WfoLookupDao;
use OrangeHRM\Wfo\Exception\WfoEmployeeLockedException;
use OrangeHRM\Wfo\Traits\Service\EvaluateAfterWriteTrait;
use OrangeHRM\Wfo\Traits\Service\PolicyServiceTrait;
use OrangeHRM\Wfo\Traits\Service\ScheduleServiceTrait;
use OrangeHRM\Wfo\Traits\Service\WfoClockTrait;
use Throwable;

/**
 * Fork patch (WFO)
 * The Set schedule tab: the employees HR can pick, each with the policy and schedule in force today, and saving one
 * set of office days for many employees. Every save goes through ScheduleService::save() in its own transaction.
 */
class ScheduleBulkService
{
    use EntityManagerHelperTrait;
    use EvaluateAfterWriteTrait;
    use PolicyServiceTrait;
    use ScheduleServiceTrait;
    use WfoClockTrait;

    public const MAX_EMPLOYEES = 1000;

    private ?WfoEmployeeSetupDao $wfoEmployeeSetupDao = null;
    private ?WfoLookupDao $wfoLookupDao = null;

    public function getWfoEmployeeSetupDao(): WfoEmployeeSetupDao
    {
        return $this->wfoEmployeeSetupDao ??= new WfoEmployeeSetupDao();
    }

    public function getWfoLookupDao(): WfoLookupDao
    {
        return $this->wfoLookupDao ??= new WfoLookupDao();
    }

    /**
     * Current employees by Employee Id (natural order), with what is in force today.
     * show: all (default); tracked: the shown policy is not Exempt; exempt: it is; notSet: a fixed policy shown but
     * no schedule shown; changesComing: something shown starts later or a next one is known.
     * @param array{locationId?: int|null, subunitId?: int|null, jobTitleId?: int|null, empNumber?: int|null, notSetOnly?: bool, show?: string|null} $filters
     * @return array[] see WfoScheduleEmployeeAPI
     * @throws InvalidParamException more than MAX_EMPLOYEES employees match
     */
    public function getEmployees(array $filters): array
    {
        $empNumbers = $this->getMatchingEmpNumbers($filters);
        $dao = $this->getWfoEmployeeSetupDao();
        $employees = self::sortByEmployeeId($dao->getScheduleEmployeeRows($empNumbers));
        $empNumbers = array_column($employees, 'empNumber');

        $today = $this->inPhpZone($this->getWfoClock()->today());
        $schedules = $this->getSchedulesInForce($empNumbers, $today);
        $notSetOnly = !empty($filters['notSetOnly']);
        if ($notSetOnly) {
            $employees = array_values(array_filter(
                $employees,
                fn (array $employee) => !isset($schedules[$employee['empNumber']])
            ));
        }
        $resolved = $this->resolveShownAndNext($empNumbers, $today);
        $show = $filters['show'] ?? 'all';
        if ($show !== 'all') {
            $employees = array_values(array_filter(
                $employees,
                fn (array $employee) => match ($show) {
                    'notSet' => $this->isNotSet($resolved[$employee['empNumber']]),
                    'changesComing' => $this->hasChangesComing($resolved[$employee['empNumber']], $today),
                    'tracked' => !$this->isExempt($resolved[$employee['empNumber']]),
                    'exempt' => $this->isExempt($resolved[$employee['empNumber']]),
                }
            ));
        }
        if (count($employees) > self::MAX_EMPLOYEES) {
            throw $this->invalidParam('filters', 'Narrow the filters');
        }
        $empNumbers = array_column($employees, 'empNumber');

        $locations = $dao->getLocationNamesOf($empNumbers);
        $policies = $this->getPoliciesInForce($empNumbers, $today);
        $userIds = [];
        foreach (array_merge(array_values($schedules), array_filter(array_column($resolved, 'shownSchedule'))) as $schedule) {
            $userId = $this->getAuthorUserId($schedule);
            $userId === null || $userIds[$userId] = $userId;
        }
        $authors = $dao->getUserEmployeeNames(array_values($userIds));

        return array_map(function (array $employee) use ($locations, $policies, $schedules, $authors, $resolved) {
            $empNumber = $employee['empNumber'];
            $schedule = $schedules[$empNumber] ?? null;
            $found = $resolved[$empNumber];
            return [
                'empNumber' => $empNumber,
                'employeeId' => $employee['employeeId'],
                'name' => trim($employee['firstName'] . ' ' . $employee['lastName']),
                'jobTitle' => $employee['jobTitle'],
                'subunit' => $employee['subunit'],
                'locations' => $locations[$empNumber] ?? [],
                'policy' => $policies[$empNumber] ?? ['name' => null, 'type' => 'NONE', 'requiredDays' => null],
                'weekdays' => $schedule === null ? [] : $schedule->getWeekdayNames(),
                'effectiveFrom' => $schedule?->getEffectiveFrom()->format('Y-m-d'),
                'source' => $this->getSource($schedule, $authors),
                'shown' => [
                    'policy' => $found['shownPolicy'],
                    'schedule' => $found['shownSchedule'] === null ? null : [
                        'weekdays' => $found['shownSchedule']->getWeekdayNames(),
                        'from' => $found['shownSchedule']->getEffectiveFrom()->format('Y-m-d'),
                        'source' => $this->getSource($found['shownSchedule'], $authors),
                    ],
                ],
                'next' => [
                    'policy' => $found['nextPolicy'],
                    'schedule' => $found['nextSchedule'] === null ? null : [
                        'weekdays' => $found['nextSchedule']->getWeekdayNames(),
                        'from' => $found['nextSchedule']->getEffectiveFrom()->format('Y-m-d'),
                    ],
                ],
            ];
        }, $employees);
    }

    /**
     * The WFO clock's day is midnight in India but Doctrine dates are midnight in PHP's own zone, so DateTime
     * objects of the two don't compare as the same calendar day: rebuild the day in PHP's zone.
     */
    private function inPhpZone(DateTimeInterface $day): DateTimeImmutable
    {
        return new DateTimeImmutable($day->format('Y-m-d'));
    }

    /**
     * What to show for each employee: the one in force today, or when none is yet, the first upcoming; and the one
     * after it. One query each for schedules, assignments and the versions of the policies involved.
     * @param int[] $empNumbers
     * @return array<int, array{shownSchedule: ?WfoSchedule, nextSchedule: ?WfoSchedule, shownPolicy: ?array, nextPolicy: ?array}> by employee
     */
    public function resolveShownAndNext(array $empNumbers, DateTimeInterface $today): array
    {
        $today = $this->inPhpZone($today);
        $dao = $this->getWfoEmployeeSetupDao();
        $schedules = [];
        foreach ($dao->getSchedulesOf($empNumbers) as $schedule) {
            $schedules[$schedule->getEmployee()->getEmpNumber()][] = $schedule;
        }
        $assignments = [];
        $policyIds = [];
        foreach ($dao->getAssignmentsOf($empNumbers) as $assignment) {
            $assignments[$assignment->getEmployee()->getEmpNumber()][] = $assignment;
            $assignment->getPolicy() === null || $policyIds[$assignment->getPolicy()->getId()] = true;
        }
        $versions = [];
        foreach ($this->getPolicyService()->getWfoPolicyDao()->getPolicyVersionsOf(array_keys($policyIds)) as $version) {
            $versions[$version->getPolicy()->getId()][] = $version;
        }

        $resolved = [];
        foreach ($empNumbers as $empNumber) {
            [$shown, $next] = $this->pickShownAndNext($schedules[$empNumber] ?? [], $today);
            [$shownAssignment, $nextAssignment] = $this->pickShownAndNext($assignments[$empNumber] ?? [], $today);
            $shownPolicy = null;
            $nextPolicy = null;
            if ($shownAssignment !== null) {
                $start = max($today, $shownAssignment->getEffectiveFrom());
                $shownVersion = $this->versionOn($versions, $shownAssignment, $start);
                $shownPolicy = $this->describePolicy($shownAssignment, $shownVersion, $shownAssignment->getEffectiveFrom());
                if ($nextAssignment !== null) {
                    $nextPolicy = $this->describePolicy(
                        $nextAssignment,
                        $this->versionOn($versions, $nextAssignment, $nextAssignment->getEffectiveFrom()),
                        $nextAssignment->getEffectiveFrom()
                    );
                }
                $policyId = $shownAssignment->getPolicy()?->getId();
                // a later version of the same policy, unless a new assignment takes over first
                $after = $shownVersion === null ? $start : max($today, $shownVersion->getEffectiveFrom());
                foreach ($versions[$policyId] ?? [] as $version) {
                    if ($version->getEffectiveFrom() > $after) {
                        if ($nextAssignment === null || $version->getEffectiveFrom() < $nextAssignment->getEffectiveFrom()) {
                            $nextPolicy = $this->describePolicy($shownAssignment, $version, $version->getEffectiveFrom());
                        }
                        break;
                    }
                }
            }
            $resolved[$empNumber] = [
                'shownSchedule' => $shown,
                'nextSchedule' => $next,
                'shownPolicy' => $shownPolicy,
                'nextPolicy' => $nextPolicy,
            ];
        }
        return $resolved;
    }

    /**
     * @param WfoSchedule[]|WfoAssignment[] $rows by effective_from
     * @return array{0: ?object, 1: ?object} the last on or before today (else the first after it), and the one after
     */
    private function pickShownAndNext(array $rows, DateTimeInterface $today): array
    {
        $index = null;
        foreach ($rows as $i => $row) {
            if ($row->getEffectiveFrom() <= $today) {
                $index = $i;
            }
        }
        $index ??= $rows === [] ? null : 0;
        return $index === null ? [null, null] : [$rows[$index], $rows[$index + 1] ?? null];
    }

    /**
     * @param array<int, WfoPolicyVersion[]> $versions by policy, by effective_from
     */
    private function versionOn(array $versions, WfoAssignment $assignment, DateTimeInterface $date): ?WfoPolicyVersion
    {
        $found = null;
        foreach ($versions[$assignment->getPolicy()?->getId()] ?? [] as $version) {
            if ($version->getEffectiveFrom() <= $date) {
                $found = $version;
            }
        }
        return $found;
    }

    private function describePolicy(WfoAssignment $assignment, ?WfoPolicyVersion $version, DateTimeInterface $from): array
    {
        $policy = $assignment->getPolicy();
        $type = $policy === null ? 'EXEMPT' : ($version === null ? 'NONE' : $version->getScheduleType());
        $counted = $type === WfoPolicyVersion::SCHEDULE_TYPE_FIXED || $type === WfoPolicyVersion::SCHEDULE_TYPE_FLEX;
        return [
            'name' => $policy === null ? 'Exempt' : $policy->getName(),
            'period' => $version?->getPeriod(),
            'scheduleType' => $type,
            'requiredDays' => $counted ? $version->getRequiredDays() : null,
            'from' => $from->format('Y-m-d'),
        ];
    }

    private function isNotSet(array $found): bool
    {
        return ($found['shownPolicy']['scheduleType'] ?? null) === WfoPolicyVersion::SCHEDULE_TYPE_FIXED
            && $found['shownSchedule'] === null;
    }

    private function isExempt(array $found): bool
    {
        return ($found['shownPolicy']['scheduleType'] ?? null) === 'EXEMPT';
    }

    private function hasChangesComing(array $found, DateTimeInterface $today): bool
    {
        return $found['nextPolicy'] !== null
            || $found['nextSchedule'] !== null
            || ($found['shownPolicy'] !== null && $found['shownPolicy']['from'] > $today->format('Y-m-d'))
            || ($found['shownSchedule'] !== null && $found['shownSchedule']->getEffectiveFrom() > $today);
    }

    /**
     * Saves the weekdays from the date for each employee, skipping (with the reason) those that can't be saved. A
     * dry run does everything but keep it.
     * @param int[] $empNumbers
     * @param string[] $weekdays
     * @return array{saved: array{empNumber: int, name: string}[], skipped: array{empNumber: int, name: string, reason: string}[]}
     * @throws InvalidParamException the request as a whole is wrong
     */
    public function saveMany(
        array $empNumbers,
        array $weekdays,
        DateTimeInterface $effectiveFrom,
        string $remark,
        bool $dryRun
    ): array {
        $empNumbers = array_values(array_unique($empNumbers));
        if ($empNumbers === [] || count($empNumbers) > self::MAX_EMPLOYEES) {
            throw $this->invalidParam('empNumbers', 'Pick 1 to ' . self::MAX_EMPLOYEES . ' employees');
        }
        if ($weekdays === []) {
            throw $this->invalidParam('weekdays', 'Pick the office days');
        }
        foreach ($weekdays as $name) {
            if (!in_array($name, WfoSchedule::WEEKDAY_NAMES, true)) {
                throw $this->invalidParam('weekdays', 'Unknown weekday');
            }
        }
        $date = new DateTime($effectiveFrom->format('Y-m-d'));
        if ($date->format('N') !== '1') {
            throw $this->invalidParam('effectiveFrom', 'A schedule must start on a Monday');
        }
        $remark = trim($remark);
        if ($remark === '' || mb_strlen($remark) > ScheduleService::REMARK_MAX_LENGTH) {
            throw $this->invalidParam(
                'remark',
                'Remark is required, at most ' . ScheduleService::REMARK_MAX_LENGTH . ' characters'
            );
        }

        $saved = [];
        $skipped = [];
        foreach ($empNumbers as $empNumber) {
            $employee = $this->getWfoEmployeeSetupDao()->getEmployee($empNumber);
            $name = $employee === null ? '' : trim($employee->getFirstName() . ' ' . $employee->getLastName());
            $reason = $employee === null || !$this->isCurrent($employee)
                ? 'Not a current employee'
                : $this->trySave($empNumber, $weekdays, $date, $remark, $dryRun);
            if ($reason === null) {
                $saved[] = ['empNumber' => $empNumber, 'name' => $name];
            } else {
                $skipped[] = ['empNumber' => $empNumber, 'name' => $name, 'reason' => $reason];
            }
        }
        if (!$dryRun) {
            $this->evaluateAfterWrite(array_column($saved, 'empNumber'));
        }
        return ['saved' => $saved, 'skipped' => $skipped];
    }

    /**
     * @return string|null why it was skipped; null when saved (or, in a dry run, savable)
     */
    private function trySave(int $empNumber, array $weekdays, DateTime $date, string $remark, bool $dryRun): ?string
    {
        $this->beginTransaction();
        try {
            $this->getScheduleService()->save($empNumber, $weekdays, $date, $remark);
            $dryRun ? $this->rollBackTransaction() : $this->commitTransaction();
            return null;
        } catch (InvalidParamException $e) {
            $this->rollBackTransaction();
            return implode('; ', array_map(fn (Throwable $error) => $error->getMessage(), $e->getErrorBag()));
        } catch (ForbiddenException|WfoEmployeeLockedException $e) {
            $this->rollBackTransaction();
            return $e->getMessage();
        } catch (Throwable $e) {
            $this->rollBackTransaction();
            throw $e;
        } finally {
            // Entities of a rolled-back employee must not be seen by the next one
            $this->getEntityManager()->clear();
        }
    }

    private function isCurrent(Employee $employee): bool
    {
        return $employee->getEmployeeTerminationRecord() === null && $employee->getPurgedAt() === null;
    }

    /**
     * Current employees matching the location, sub-unit (with the ones below it), job title and employee filters;
     * also used by TodayScheduleService
     * @param array{locationId?: int|null, subunitId?: int|null, jobTitleId?: int|null, empNumber?: int|null} $filters
     * @return int[]|null null: no filter
     */
    /**
     * @param array[] $rows each with employeeId and empNumber
     * @return array[] the rows by Employee Id in natural order (E2 before E10), then employee number
     */
    public static function sortByEmployeeId(array $rows): array
    {
        usort(
            $rows,
            fn (array $a, array $b) => strnatcmp((string)$a['employeeId'], (string)$b['employeeId'])
                ?: $a['empNumber'] <=> $b['empNumber']
        );
        return $rows;
    }

    public function getMatchingEmpNumbers(array $filters): ?array
    {
        $listFilters = [];
        foreach (['locationId' => 'locationIds', 'subunitId' => 'subunitIds', 'jobTitleId' => 'jobTitleIds'] as $key => $listKey) {
            if (!empty($filters[$key])) {
                $listFilters[$listKey] = [(int)$filters[$key]];
            }
        }
        $empNumbers = $listFilters === [] ? null : $this->getWfoLookupDao()->getCurrentEmpNumbersMatching($listFilters);
        if (!empty($filters['empNumber'])) {
            $one = (int)$filters['empNumber'];
            $empNumbers = $empNumbers === null || in_array($one, $empNumbers, true) ? [$one] : [];
        }
        return $empNumbers;
    }

    /**
     * @param int[] $empNumbers
     * @return array<int, WfoSchedule> the schedule row in force on the date, by employee
     */
    public function getSchedulesInForce(array $empNumbers, DateTimeInterface $today): array
    {
        $today = $this->inPhpZone($today);
        $inForce = [];
        // by employee then effective_from: the last one on or before today wins
        foreach ($this->getWfoEmployeeSetupDao()->getSchedulesOf($empNumbers) as $schedule) {
            if ($schedule->getEffectiveFrom() <= $today) {
                $inForce[$schedule->getEmployee()->getEmpNumber()] = $schedule;
            }
        }
        return $inForce;
    }

    /**
     * @param int[] $empNumbers
     * @return array<int, array{name: string|null, type: string, requiredDays: int|null}> by employee; none without an assignment
     */
    public function getPoliciesInForce(array $empNumbers, DateTimeInterface $today): array
    {
        $today = $this->inPhpZone($today);
        $assignments = [];
        foreach ($this->getWfoEmployeeSetupDao()->getAssignmentsOf($empNumbers) as $assignment) {
            if ($assignment->getEffectiveFrom() <= $today) {
                $assignments[$assignment->getEmployee()->getEmpNumber()] = $assignment;
            }
        }
        $versions = [];
        $policies = [];
        foreach ($assignments as $empNumber => $assignment) {
            $policy = $assignment->getPolicy();
            if ($policy === null) {
                $policies[$empNumber] = ['name' => 'Exempt', 'type' => 'EXEMPT', 'requiredDays' => null];
                continue;
            }
            $policyId = $policy->getId();
            if (!array_key_exists($policyId, $versions)) {
                $versions[$policyId] = $this->getPolicyService()->getWfoPolicyDao()->getPolicyVersionOn($policyId, $today);
            }
            $version = $versions[$policyId];
            $type = $version === null ? 'NONE' : $version->getScheduleType();
            $policies[$empNumber] = [
                'name' => $policy->getName(),
                'type' => $type,
                'requiredDays' => $type === WfoPolicyVersion::SCHEDULE_TYPE_FIXED ? $version->getRequiredDays() : null,
            ];
        }
        return $policies;
    }

    private function getAuthorUserId(WfoSchedule $schedule): ?int
    {
        return ($schedule->getUpdatedBy() ?? $schedule->getCreatedBy())?->getId();
    }

    /**
     * @param array<int, string> $authors names by user id
     */
    private function getSource(?WfoSchedule $schedule, array $authors): array
    {
        if ($schedule === null) {
            return ['type' => 'NONE', 'uploadId' => null, 'date' => null, 'by' => null, 'remark' => null];
        }
        $userId = $this->getAuthorUserId($schedule);
        return [
            'type' => WfoScheduleModel::sourceOf($schedule),
            'uploadId' => $schedule->getUpload()?->getId(),
            'date' => $schedule->getEffectiveFrom()->format('Y-m-d'),
            'by' => $userId === null ? null : ($authors[$userId] ?? null),
            'remark' => $schedule->getRemark(),
        ];
    }

    private function invalidParam(string $key, string $message): InvalidParamException
    {
        return new InvalidParamException([$key => new InvalidArgumentException($message)]);
    }
}
