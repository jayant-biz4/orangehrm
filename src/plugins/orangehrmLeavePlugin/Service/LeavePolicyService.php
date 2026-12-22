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

namespace OrangeHRM\Leave\Service;

use DateInterval;
use DateTime;
use OrangeHRM\Core\Traits\Service\ConfigServiceTrait;
use OrangeHRM\Core\Traits\Service\DateTimeHelperTrait;
use OrangeHRM\Entity\Employee;
use OrangeHRM\Entity\Leave;
use OrangeHRM\Entity\LeaveEntitlement;
use OrangeHRM\Leave\Dao\LeavePolicyDao;
use OrangeHRM\Leave\Dto\LeaveParameterObject;
use OrangeHRM\Leave\Exception\LeaveAllocationServiceException;
use OrangeHRM\Leave\Traits\Service\LeavePeriodServiceTrait;
use OrangeHRM\Leave\Traits\Service\LeaveTypeServiceTrait;
use OrangeHRM\Leave\Traits\Service\OptionalHolidayServiceTrait;
use OrangeHRM\Leave\Traits\Service\WorkScheduleServiceTrait;
use OrangeHRM\Leave\WorkSchedule\WorkScheduleInterface;
use OrangeHRM\Pim\Traits\Service\EmployeeServiceTrait;

/**
 * Fork patch (leave policy rules): casual leave limits, dated leave (birthday, marriage and work
 * anniversary) windows and lapse, optional holiday leave. Rules for a leave type are off while its
 * `leave.policy.*_leave_type_id` setting is empty. See docs/fork-leave-policy.md
 */
class LeavePolicyService
{
    use ConfigServiceTrait;
    use DateTimeHelperTrait;
    use WorkScheduleServiceTrait;
    use OptionalHolidayServiceTrait;
    use LeaveTypeServiceTrait;
    use LeavePeriodServiceTrait;
    use EmployeeServiceTrait;

    public const SERVICE_ID = 'leave.leave_policy_service';

    public const KEY_CASUAL_LEAVE_TYPE_ID = 'leave.policy.casual_leave_type_id';
    public const KEY_CASUAL_MAX_DAYS_PER_MONTH = 'leave.policy.casual_max_days_per_month';
    public const KEY_CASUAL_MAX_CONSECUTIVE_DAYS = 'leave.policy.casual_max_consecutive_days';
    public const KEY_OPTIONAL_LEAVE_TYPE_ID = 'leave.policy.optional_leave_type_id';
    public const KEY_BIRTHDAY_LEAVE_TYPE_ID = 'leave.policy.birthday_leave_type_id';
    public const KEY_MARRIAGE_ANNIVERSARY_LEAVE_TYPE_ID = 'leave.policy.marriage_anniversary_leave_type_id';
    public const KEY_WORK_ANNIVERSARY_LEAVE_TYPE_ID = 'leave.policy.work_anniversary_leave_type_id';
    public const KEY_WORK_ANNIVERSARY_MILESTONE_YEARS = 'leave.policy.work_anniversary_milestone_years';

    public const DATED_BIRTHDAY = 'birthday';
    public const DATED_MARRIAGE_ANNIVERSARY = 'marriageAnniversary';

    private const DATED_KEYS = [
        self::DATED_BIRTHDAY => self::KEY_BIRTHDAY_LEAVE_TYPE_ID,
        self::DATED_MARRIAGE_ANNIVERSARY => self::KEY_MARRIAGE_ANNIVERSARY_LEAVE_TYPE_ID,
    ];

    private const DATED_SOURCE_NAMES = [
        self::DATED_BIRTHDAY => 'date of birth',
        self::DATED_MARRIAGE_ANNIVERSARY => 'marriage anniversary',
    ];

    /**
     * Existing casual leave further than this from the request cannot be linked to it
     * (a run of non-working days longer than this is not expected).
     */
    private const CASUAL_LOOKAROUND_DAYS = 31;

    /** Guard when moving to the next working day */
    private const MAX_NON_WORKING_RUN = 60;

    private ?LeavePolicyDao $leavePolicyDao = null;

    /** @var array<string, string|null> */
    private array $config = [];

    /**
     * @return LeavePolicyDao
     */
    public function getLeavePolicyDao(): LeavePolicyDao
    {
        return $this->leavePolicyDao ??= new LeavePolicyDao();
    }

    /**
     * @param string $key
     * @return int|null null when the setting is missing or empty (rule off)
     */
    public function getIntSetting(string $key): ?int
    {
        $value = $this->getSetting($key);
        return $value === null ? null : (int)$value;
    }

    /**
     * @param string $key
     * @return string|null null when the setting is missing or empty
     */
    public function getSetting(string $key): ?string
    {
        if (!array_key_exists($key, $this->config)) {
            $this->config[$key] = $this->getConfigService()->getConfigDao()->getValue($key);
        }
        $value = $this->config[$key];
        return ($value === null || trim($value) === '') ? null : trim($value);
    }

    /**
     * Checks a leave request (apply or assign) against the policy rules.
     *
     * @param LeaveParameterObject $leaveParameterObject
     * @param Leave[] $leaves from AbstractLeaveAllocationService::createLeaveObjectListForAppliedRange
     * @throws LeaveAllocationServiceException
     */
    public function validate(LeaveParameterObject $leaveParameterObject, array $leaves): void
    {
        $leaveDays = array_values(array_filter(
            $leaves,
            static fn (Leave $leave) => !in_array(
                $leave->getStatus(),
                [Leave::LEAVE_STATUS_LEAVE_WEEKEND, Leave::LEAVE_STATUS_LEAVE_HOLIDAY]
            )
        ));
        if (empty($leaveDays)) {
            return;
        }
        $leaveTypeId = $leaveParameterObject->getLeaveType();
        $empNumber = $leaveParameterObject->getEmployeeNumber();

        if ($leaveTypeId === $this->getIntSetting(self::KEY_CASUAL_LEAVE_TYPE_ID)) {
            $this->validateCasualLeave($empNumber, $leaveTypeId, $leaveDays);
            return;
        }
        if ($leaveTypeId === $this->getIntSetting(self::KEY_OPTIONAL_LEAVE_TYPE_ID)) {
            $this->validateOptionalLeave($empNumber, $leaveDays);
            return;
        }
        foreach (self::DATED_KEYS as $kind => $key) {
            if ($leaveTypeId === $this->getIntSetting($key)) {
                $this->validateDatedLeave($empNumber, $leaveTypeId, $kind, $leaveDays);
                return;
            }
        }
        if ($leaveTypeId === $this->getIntSetting(self::KEY_WORK_ANNIVERSARY_LEAVE_TYPE_ID)) {
            $this->validateWorkAnniversaryLeave($empNumber, $leaveTypeId, $leaveDays);
        }
    }

    /**
     * W1: work anniversary leave is credited at milestone anniversaries (e.g. 5, 10, 15 years) and
     * can be taken on any day from that anniversary until the day before the next one.
     *
     * @param int $empNumber
     * @param int $leaveTypeId
     * @param Leave[] $leaveDays
     */
    private function validateWorkAnniversaryLeave(int $empNumber, int $leaveTypeId, array $leaveDays): void
    {
        $milestones = $this->getMilestoneYears();
        if (empty($milestones)) {
            return;
        }
        $leaveTypeName = $this->getLeaveTypeName($leaveTypeId);
        $employee = $this->getEmployeeService()->getEmployeeByEmpNumber($empNumber);
        $joinedDate = $employee === null ? null : $employee->getJoinedDate();
        if ($joinedDate === null) {
            throw LeaveAllocationServiceException::datedLeaveSourceDateMissing($leaveTypeName, 'joined date');
        }
        $joinedYear = (int)$joinedDate->format('Y');
        foreach ($leaveDays as $leave) {
            $date = $leave->getDate();
            // Year of the latest anniversary on or before the leave date
            $year = (int)$date->format('Y');
            if ($this->getNominalDay($joinedDate, $year) > $date) {
                $year--;
            }
            if (in_array($year - $joinedYear, $milestones, true)) {
                continue;
            }
            // Show the milestone year nearest the leave date
            $nearest = null;
            foreach ($milestones as $milestone) {
                if ($nearest === null || abs($joinedYear + $milestone - $year) < abs($joinedYear + $nearest - $year)) {
                    $nearest = $milestone;
                }
            }
            $from = $this->getNominalDay($joinedDate, $joinedYear + $nearest);
            $to = $this->getNominalDay($joinedDate, $joinedYear + $nearest + 1)->sub(new DateInterval('P1D'));
            throw LeaveAllocationServiceException::workAnniversaryLeaveOutsideYear(
                $leaveTypeName,
                $from->format('Y-m-d'),
                $to->format('Y-m-d')
            );
        }
    }

    /**
     * @param int $leaveTypeId
     * @return string generic name when the configured id is not a leave type (the rule still applies)
     */
    private function getLeaveTypeName(int $leaveTypeId): string
    {
        $leaveType = $this->getLeaveTypeService()->getLeaveTypeDao()->getLeaveTypeById($leaveTypeId);
        return $leaveType === null ? 'This leave' : $leaveType->getName();
    }

    /**
     * @return int[] years of service at which work anniversary leave is credited
     */
    private function getMilestoneYears(): array
    {
        $value = $this->getSetting(self::KEY_WORK_ANNIVERSARY_MILESTONE_YEARS);
        if ($value === null) {
            return [];
        }
        return array_values(array_filter(
            array_map('intval', explode(',', $value)),
            static fn (int $years) => $years > 0
        ));
    }

    /**
     * C1 monthly limit, C2 chain length, C3 no non-working days inside a chain.
     *
     * @param int $empNumber
     * @param int $leaveTypeId
     * @param Leave[] $leaveDays
     */
    private function validateCasualLeave(int $empNumber, int $leaveTypeId, array $leaveDays): void
    {
        $requested = [];
        foreach ($leaveDays as $leave) {
            $requested[$leave->getDate()->format('Y-m-d')] = (float)$leave->getLengthDays();
        }
        ksort($requested);
        $dates = array_keys($requested);
        $first = new DateTime(reset($dates));
        $last = new DateTime(end($dates));

        $maxPerMonth = $this->getIntSetting(self::KEY_CASUAL_MAX_DAYS_PER_MONTH);
        if ($maxPerMonth !== null) {
            $existing = $this->getLeavePolicyDao()->getActiveLeaveDays(
                $empNumber,
                $leaveTypeId,
                new DateTime($first->format('Y-m-01')),
                new DateTime($last->format('Y-m-t'))
            );
            $perMonth = [];
            foreach ($existing as $row) {
                $month = $row['date']->format('Y-m');
                $perMonth[$month] = ($perMonth[$month] ?? 0) + $row['lengthDays'];
            }
            foreach ($requested as $date => $length) {
                $month = substr($date, 0, 7);
                $perMonth[$month] = ($perMonth[$month] ?? 0) + $length;
            }
            foreach ($perMonth as $total) {
                if ($total > $maxPerMonth + 0.0001) {
                    throw LeaveAllocationServiceException::casualLeaveMonthlyLimitExceeded($maxPerMonth);
                }
            }
        }

        $existing = $this->getLeavePolicyDao()->getActiveLeaveDays(
            $empNumber,
            $leaveTypeId,
            (clone $first)->sub(new DateInterval('P' . self::CASUAL_LOOKAROUND_DAYS . 'D')),
            (clone $last)->add(new DateInterval('P' . self::CASUAL_LOOKAROUND_DAYS . 'D'))
        );
        $allDates = $requested;
        foreach ($existing as $row) {
            $allDates[$row['date']->format('Y-m-d')] ??= 0.0;
        }
        ksort($allDates);
        $this->checkCasualChains(
            array_keys($allDates),
            $dates,
            $this->getWorkScheduleService()->getWorkSchedule($empNumber),
            $this->getIntSetting(self::KEY_CASUAL_MAX_CONSECUTIVE_DAYS)
        );
    }

    /**
     * @param string[] $allDates sorted Y-m-d, existing and requested
     * @param string[] $requestedDates Y-m-d
     * @param WorkScheduleInterface $workSchedule
     * @param int|null $maxConsecutive
     */
    private function checkCasualChains(
        array $allDates,
        array $requestedDates,
        WorkScheduleInterface $workSchedule,
        ?int $maxConsecutive
    ): void {
        $requested = array_flip($requestedDates);
        $chain = [$allDates[0]];
        $count = count($allDates);
        for ($i = 1; $i <= $count; $i++) {
            $linked = false;
            if ($i < $count) {
                $previous = new DateTime($allDates[$i - 1]);
                $current = new DateTime($allDates[$i]);
                $linked = !$this->hasWorkingDayBetween($previous, $current, $workSchedule);
                if ($linked && $previous->diff($current)->days > 1
                    && (isset($requested[$allDates[$i - 1]]) || isset($requested[$allDates[$i]]))) {
                    // C3: casual leave on both sides of a weekend or holiday
                    throw LeaveAllocationServiceException::casualLeaveNotForVacation();
                }
            }
            if ($linked) {
                $chain[] = $allDates[$i];
                continue;
            }
            // C2: only chains touching this request are checked, so old data does not block it
            if ($maxConsecutive !== null && count($chain) > $maxConsecutive
                && !empty(array_intersect_key(array_flip($chain), $requested))) {
                throw LeaveAllocationServiceException::casualLeaveNotForVacation();
            }
            if ($i < $count) {
                $chain = [$allDates[$i]];
            }
        }
    }

    /**
     * @param DateTime $from exclusive
     * @param DateTime $to exclusive
     * @param WorkScheduleInterface $workSchedule
     * @return bool
     */
    private function hasWorkingDayBetween(DateTime $from, DateTime $to, WorkScheduleInterface $workSchedule): bool
    {
        $day = (clone $from)->add(new DateInterval('P1D'));
        while ($day < $to) {
            if ($this->isWorkingDay($day, $workSchedule)) {
                return true;
            }
            $day->add(new DateInterval('P1D'));
        }
        return false;
    }

    /**
     * Not a weekend day and not a full-day holiday; half days count as working days.
     *
     * @param DateTime $day
     * @param WorkScheduleInterface $workSchedule
     * @return bool
     */
    public function isWorkingDay(DateTime $day, WorkScheduleInterface $workSchedule): bool
    {
        return !$workSchedule->isNonWorkingDay($day, true) && !$workSchedule->isHoliday($day);
    }

    /**
     * O2: every leave day must be a declared optional holiday for the employee.
     *
     * @param int $empNumber
     * @param Leave[] $leaveDays
     */
    private function validateOptionalLeave(int $empNumber, array $leaveDays): void
    {
        $from = $leaveDays[0]->getDate();
        $to = $leaveDays[count($leaveDays) - 1]->getDate();
        $optionalDates = array_flip(
            $this->getOptionalHolidayService()->getOptionalHolidayDatesForEmployee($empNumber, $from, $to)
        );
        foreach ($leaveDays as $leave) {
            if (!isset($optionalDates[$leave->getDate()->format('Y-m-d')])) {
                throw LeaveAllocationServiceException::optionalLeaveNotOnOptionalHoliday();
            }
        }
    }

    /**
     * D1/D2: every leave day must fall in the window of this year's or last year's occurrence.
     *
     * @param int $empNumber
     * @param int $leaveTypeId
     * @param string $kind one of self::DATED_*
     * @param Leave[] $leaveDays
     */
    private function validateDatedLeave(int $empNumber, int $leaveTypeId, string $kind, array $leaveDays): void
    {
        $leaveTypeName = $this->getLeaveTypeName($leaveTypeId);
        $employee = $this->getEmployeeService()->getEmployeeByEmpNumber($empNumber);
        $sourceDate = $employee === null ? null : $this->getSourceDate($employee, $kind);
        if ($sourceDate === null) {
            throw LeaveAllocationServiceException::datedLeaveSourceDateMissing(
                $leaveTypeName,
                self::DATED_SOURCE_NAMES[$kind]
            );
        }
        $workSchedule = $this->getWorkScheduleService()->getWorkSchedule($empNumber);
        $windows = [];
        foreach ($leaveDays as $leave) {
            $year = (int)$leave->getDate()->format('Y');
            $allowed = false;
            foreach ([$year, $year - 1, $year + 1] as $occurrenceYear) {
                $windows[$occurrenceYear] ??= $this->getWindow($sourceDate, $occurrenceYear, $workSchedule);
                if (in_array($leave->getDate()->format('Y-m-d'), $windows[$occurrenceYear], true)) {
                    $allowed = true;
                    break;
                }
            }
            if (!$allowed) {
                $window = $this->getNearestWindow($windows, $leave->getDate());
                throw LeaveAllocationServiceException::datedLeaveOutsideWindow(
                    $leaveTypeName,
                    empty($window) ? 'the ' . self::DATED_SOURCE_NAMES[$kind] : implode(', ', $window)
                );
            }
        }
    }

    /**
     * @param array<int, string[]> $windows
     * @param DateTime $date
     * @return string[] the non-empty window whose first day is nearest the date
     */
    private function getNearestWindow(array $windows, DateTime $date): array
    {
        $nearest = [];
        $nearestDistance = PHP_INT_MAX;
        foreach ($windows as $window) {
            if (empty($window)) {
                continue;
            }
            $distance = abs((new DateTime($window[0]))->getTimestamp() - $date->getTimestamp());
            if ($distance < $nearestDistance) {
                $nearest = $window;
                $nearestDistance = $distance;
            }
        }
        return $nearest;
    }

    /**
     * @param Employee $employee
     * @param string $kind
     * @return DateTime|null
     */
    public function getSourceDate(Employee $employee, string $kind): ?DateTime
    {
        return $kind === self::DATED_BIRTHDAY ? $employee->getBirthday() : $employee->getMarriageAnniversary();
    }

    /**
     * Leave dates (Y-m-d) allowed for the occurrence in the given year; empty when there is no
     * occurrence that year (the year of the source date itself, or earlier).
     *
     * @param DateTime $sourceDate
     * @param int $year
     * @param WorkScheduleInterface $workSchedule
     * @return string[]
     */
    public function getWindow(DateTime $sourceDate, int $year, WorkScheduleInterface $workSchedule): array
    {
        if ($year <= (int)$sourceDate->format('Y')) {
            return [];
        }
        $day = $this->getEligibleDay($sourceDate, $year, $workSchedule);
        $size = 1;
        $window = [];
        // The day itself is not a working day: the working day before it is allowed too, unless it
        // falls in the previous leave period (it would draw on, and be lapsed with, the other
        // period's entitlement)
        $nominal = $this->getNominalDay($sourceDate, $year);
        if ($nominal->format('Y-m-d') !== $day->format('Y-m-d')) {
            $previous = (clone $nominal)->sub(new DateInterval('P1D'));
            for ($i = 0; $i < self::MAX_NON_WORKING_RUN && !$this->isWorkingDay($previous, $workSchedule); $i++) {
                $previous->sub(new DateInterval('P1D'));
            }
            if ($this->isInSameLeavePeriod($previous, $nominal)) {
                $window[] = $previous->format('Y-m-d');
                $size++;
            }
        }
        $guard = 0;
        while (count($window) < $size && $guard++ < self::MAX_NON_WORKING_RUN + $size) {
            if ($this->isWorkingDay($day, $workSchedule)) {
                $window[] = $day->format('Y-m-d');
            }
            $day = (clone $day)->add(new DateInterval('P1D'));
        }
        return $window;
    }

    /**
     * @param DateTime $date
     * @param DateTime $reference
     * @return bool true also when no leave period is defined
     */
    private function isInSameLeavePeriod(DateTime $date, DateTime $reference): bool
    {
        $period = $this->getLeavePeriodService()->getCurrentLeavePeriodByDate($reference);
        if ($period === null || $period->getStartDate() === null) {
            return true;
        }
        return $date >= $period->getStartDate();
    }

    /**
     * Month/day of the source date in the year (29 Feb -> 28 Feb in a non-leap year).
     *
     * @param DateTime $sourceDate
     * @param int $year
     * @return DateTime
     */
    public function getNominalDay(DateTime $sourceDate, int $year): DateTime
    {
        $month = (int)$sourceDate->format('n');
        $dayOfMonth = (int)$sourceDate->format('j');
        if ($month === 2 && $dayOfMonth === 29 && !checkdate(2, 29, $year)) {
            $dayOfMonth = 28;
        }
        return (new DateTime())->setDate($year, $month, $dayOfMonth)->setTime(0, 0);
    }

    /**
     * Nominal day moved forward to the next working day.
     *
     * @param DateTime $sourceDate
     * @param int $year
     * @param WorkScheduleInterface $workSchedule
     * @return DateTime
     */
    public function getEligibleDay(DateTime $sourceDate, int $year, WorkScheduleInterface $workSchedule): DateTime
    {
        $day = $this->getNominalDay($sourceDate, $year);
        for ($i = 0; $i < self::MAX_NON_WORKING_RUN && !$this->isWorkingDay($day, $workSchedule); $i++) {
            $day->add(new DateInterval('P1D'));
        }
        return $day;
    }

    /**
     * D3: zero the unused days of dated leave entitlements whose occurrences have all passed.
     *
     * @param DateTime $today
     * @param bool $dryRun
     * @return array<array{entitlementId: int, empNumber: int, employee: string, leaveTypeId: int, lapsedDays: float}>
     */
    public function lapseDatedLeave(DateTime $today, bool $dryRun): array
    {
        $kindsByType = [];
        foreach (self::DATED_KEYS as $kind => $key) {
            $leaveTypeId = $this->getIntSetting($key);
            if ($leaveTypeId !== null) {
                $kindsByType[$leaveTypeId] = $kind;
            }
        }
        if (empty($kindsByType)) {
            return [];
        }
        $todayYmd = $today->format('Y-m-d');
        $lapsed = [];
        $dao = $this->getLeavePolicyDao();
        // Older periods ended long ago and cannot be used any more; skip them to keep the run short
        $endingFrom = (clone $today)->sub(new DateInterval('P1Y'));
        foreach ($dao->getEntitlementsWithDaysLeft(array_keys($kindsByType), $endingFrom) as $entitlement) {
            $leaveTypeId = $entitlement->getLeaveType()->getId();
            $kind = $kindsByType[$leaveTypeId];
            $employee = $entitlement->getEmployee();
            $sourceDate = $this->getSourceDate($employee, $kind);
            if ($sourceDate === null) {
                continue;
            }
            $lastWindowDay = $this->getLastWindowDayInPeriod($entitlement, $sourceDate);
            if ($lastWindowDay === null || $lastWindowDay >= $todayYmd) {
                continue;
            }
            $used = max($entitlement->getDaysUsed(), $dao->getLinkedActiveDays($entitlement->getId()));
            $lapsedDays = round($entitlement->getNoOfDays() - $used, 4);
            if ($lapsedDays <= 0) {
                continue;
            }
            $lapsed[] = [
                'entitlementId' => $entitlement->getId(),
                'empNumber' => $employee->getEmpNumber(),
                'employee' => $employee->getFirstName() . ' ' . $employee->getLastName(),
                'leaveTypeId' => $leaveTypeId,
                'lapsedDays' => $lapsedDays,
            ];
            if (!$dryRun) {
                $entitlement->setNoOfDays($used);
                $note = trim($entitlement->getNote() ?? '');
                $entitlement->setNote(
                    ($note === '' ? '' : $note . "\n") . "Lapsed $todayYmd: $lapsedDays day(s)"
                );
                $dao->saveEntitlement($entitlement);
            }
        }
        return $lapsed;
    }

    /**
     * Last window day (Y-m-d) over the occurrences whose eligible day falls in the entitlement period;
     * null when the period holds no occurrence.
     *
     * @param LeaveEntitlement $entitlement
     * @param DateTime $sourceDate
     * @return string|null
     */
    private function getLastWindowDayInPeriod(LeaveEntitlement $entitlement, DateTime $sourceDate): ?string
    {
        $empNumber = $entitlement->getEmployee()->getEmpNumber();
        $workSchedule = $this->getWorkScheduleService()->getWorkSchedule($empNumber);
        $from = $entitlement->getFromDate()->format('Y-m-d');
        $to = $entitlement->getToDate()->format('Y-m-d');
        $last = null;
        $fromYear = (int)substr($from, 0, 4);
        $toYear = (int)substr($to, 0, 4);
        for ($year = $fromYear - 1; $year <= $toYear; $year++) {
            if ($year <= (int)$sourceDate->format('Y')) {
                continue;
            }
            // The occurrence is the month/day itself; moved-forward days may leave the period
            $occurrence = $this->getEligibleDay($sourceDate, $year, $workSchedule);
            $nominal = sprintf('%04d-%s', $year, $sourceDate->format('m-d'));
            if (($nominal < $from || $nominal > $to) && ($occurrence->format('Y-m-d') < $from
                || $occurrence->format('Y-m-d') > $to)) {
                continue;
            }
            $window = $this->getWindow($sourceDate, $year, $workSchedule);
            if (!empty($window)) {
                $last = max($last ?? '', end($window));
            }
        }
        return $last;
    }
}
