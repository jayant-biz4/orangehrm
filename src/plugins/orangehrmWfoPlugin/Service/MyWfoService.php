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
use OrangeHRM\Core\Traits\ServiceContainerTrait;
use OrangeHRM\Entity\WfoDayResult;
use OrangeHRM\Entity\WfoException;
use OrangeHRM\Entity\WorkWeek;
use OrangeHRM\Leave\Service\OptionalHolidayService;
use OrangeHRM\Wfo\Dao\WfoExceptionDao;
use OrangeHRM\Wfo\Dao\WfoReportDao;
use OrangeHRM\Wfo\Evaluation\EmployeeInputs;
use OrangeHRM\Wfo\Traits\Service\ExceptionServiceTrait;
use OrangeHRM\Wfo\Traits\Service\WfoClockTrait;
use OrangeHRM\Wfo\Traits\Service\WfoSettingsServiceTrait;

/**
 * Fork patch (WFO): the My WFO dashboard's blocks for one employee (plan "My WFO redesign", rulings 1-4). Status
 * is always the overlaid one (ReportService::overlay), so a punch made today shows at once.
 */
class MyWfoService
{
    use ExceptionServiceTrait;
    use ServiceContainerTrait;
    use WfoClockTrait;
    use WfoSettingsServiceTrait;

    public const KIND_OFFICE = 'OFFICE';
    public const KIND_MAKEUP = 'MAKEUP';
    /**
     * How far ahead stored NOT_YET rows are looked for
     */
    private const UPCOMING_HORIZON_DAYS = 180;

    private ?ReportService $reportService = null;
    private ?WfoExceptionDao $wfoExceptionDao = null;

    public function getReportService(): ReportService
    {
        return $this->reportService ??= new ReportService();
    }

    public function getWfoExceptionDao(): WfoExceptionDao
    {
        return $this->wfoExceptionDao ??= new WfoExceptionDao();
    }

    /**
     * Ruling 1: the current Monday to Sunday, work-week days only
     * @return list<array{date: string, officeDay: bool, status: ?string, statusReason: ?string, isToday: bool,
     *     holiday: array{name: string, half: bool}|null, leave: ?string, exception: array{id: int, status: string}|null}>
     */
    public function getThisWeek(int $empNumber): array
    {
        $today = $this->getWfoClock()->today();
        $monday = $today->modify('-' . ((int)$today->format('N') - 1) . ' days');
        $rows = $this->getRowsByDate($empNumber, $monday->format('Y-m-d'), $monday->modify('+6 days')->format('Y-m-d'));
        $workWeek = $this->getReportService()->getWfoInputDao()->getWorkWeek();
        $flags = $this->getDayFlags($empNumber, $monday->format('Y-m-d'), $monday->modify('+6 days')->format('Y-m-d'));

        $week = [];
        for ($i = 0; $i < 7; $i++) {
            $day = $monday->modify("+$i days");
            if ($workWeek[(int)$day->format('N')] === WorkWeek::WORKWEEK_LENGTH_NON_WORKING_DAY) {
                continue;
            }
            $date = $day->format('Y-m-d');
            $row = $rows[$date] ?? null;
            $week[] = [
                'date' => $date,
                'officeDay' => $this->isOfficeDay($row),
                'status' => $row['status'] ?? null,
                'statusReason' => $row['statusReason'] ?? null,
                'isToday' => $day == $today,
                'holiday' => $flags['holidays'][$date] ?? null,
                'leave' => $flags['leave'][$date] ?? null,
                'exception' => $flags['exceptions'][$date] ?? null,
            ];
        }
        return $week;
    }

    /**
     * Ruling 2. 'punchIn' is the earliest punch-in of the presence sources today, as the overlay reads it
     * @return array{date: string, officeDay: bool, status: ?string, punchIn: ?string,
     *     holiday: array{name: string, half: bool}|null, leave: ?string,
     *     exception: array{id: int, status: string}|null,
     *     nextOfficeDay: array{date: string, holidayName: ?string}|null}
     */
    public function getToday(int $empNumber): array
    {
        $date = $this->getWfoClock()->today()->format('Y-m-d');
        $row = $this->getRowsByDate($empNumber, $date, $date)[$date] ?? null;
        $presence = $this->getReportService()->getWfoInputDao()->getPresence(
            [$empNumber],
            $date,
            $date,
            $this->getWfoSettingsService()->getPresenceSources()
        );
        $flags = $this->getDayFlags($empNumber, $date, $date);
        $next = $this->getNextOfficeDay($empNumber);

        return [
            'date' => $date,
            'officeDay' => $this->isOfficeDay($row),
            'status' => $row['status'] ?? null,
            'punchIn' => WfoReportDao::toMinutes($presence[$empNumber][$date]['in'] ?? null),
            'holiday' => $flags['holidays'][$date] ?? null,
            'leave' => $flags['leave'][$date] ?? null,
            'exception' => $flags['exceptions'][$date] ?? null,
            'nextOfficeDay' => $next,
        ];
    }

    /**
     * Ruling 3: the next expected days after today (stored NOT_YET rows) and named make-up dates in the same span,
     * ascending, cut to the limit. A make-up date is one with a stored `makeup_named` row or named by an approved
     * make-up exception (a future date has no row yet)
     * @return list<array{date: string, kind: string, holiday: array{name: string, half: bool}|null,
     *     optionalHoliday: array{name: string}|null, exception: array{id: int, status: string}|null}>
     */
    public function getUpcomingOfficeDays(int $empNumber, int $limit = 8): array
    {
        $today = $this->getWfoClock()->today()->format('Y-m-d');
        $horizon = (new DateTimeImmutable($today))->modify('+' . self::UPCOMING_HORIZON_DAYS . ' days')->format('Y-m-d');
        $reportDao = $this->getReportService()->getWfoReportDao();

        $office = array_slice($reportDao->getNotYetDates($empNumber, $today, $horizon), 0, $limit);
        $until = count($office) >= $limit ? end($office) : $horizon;
        $makeups = array_merge(
            $reportDao->getNamedMakeupDates($empNumber, $today, $until),
            $this->getWfoExceptionDao()->getApprovedMakeupDates($empNumber, $today, $until)
        );

        $kinds = array_fill_keys($office, self::KIND_OFFICE);
        foreach ($makeups as $date) {
            $kinds[$date] = self::KIND_MAKEUP;
        }
        ksort($kinds);
        $kinds = array_slice($kinds, 0, $limit, true);
        if ($kinds === []) {
            return [];
        }

        $dates = array_keys($kinds);
        [$from, $to] = [$dates[0], end($dates)];
        $locationId = $this->getReportService()->getWfoInputDao()->getEmployeeFacts([$empNumber])[$empNumber]['locationId'] ?? null;
        $holidays = $this->getReportService()->getWfoInputDao()->getHolidaysWithNames($locationId, $from, $to);
        $optionalNames = $this->getOptionalHolidayNames($empNumber, $locationId, $from, $to);
        $exceptions = $this->getWfoExceptionDao()->getActiveExceptionsByDate($empNumber, $from, $to);

        $upcoming = [];
        foreach ($kinds as $date => $kind) {
            $holiday = $holidays[$date] ?? null;
            $upcoming[] = [
                'date' => $date,
                'kind' => $kind,
                'holiday' => $holiday === null ? null : [
                    'name' => $holiday['name'],
                    'half' => $holiday['length'] !== 0,
                ],
                'optionalHoliday' => isset($optionalNames[$date]) ? ['name' => $optionalNames[$date]] : null,
                'exception' => isset($exceptions[$date])
                    ? ['id' => $exceptions[$date]['id'], 'status' => $exceptions[$date]['status']]
                    : null,
            ];
        }
        return $upcoming;
    }

    /**
     * Ruling 4: the last expected days up to asOf that are still missed (open, made up, a violation) or waived,
     * newest first. The overlay can clear a non-final miss (a correction, a punch), so the rows are overlaid
     * before the cut.
     * @return list<array{date: string, status: string, windowEnd: ?string, makeupDay: ?string,
     *     flagNoApproval: bool, exception: array{id: int, status: string, category: string}|null,
     *     canApply: bool, canEdit: bool}>
     */
    public function getMissedDays(int $empNumber, int $limit = 6): array
    {
        $reportService = $this->getReportService();
        $asOf = $reportService->getAsOf();
        $rows = array_filter(
            $reportService->overlay($reportService->getWfoReportDao()->getMissedDayRows($empNumber, $asOf), $asOf),
            fn (array $row) => in_array($row['status'], [
                WfoDayResult::STATUS_MISSED_OPEN,
                WfoDayResult::STATUS_MADE_UP,
                WfoDayResult::STATUS_VIOLATION,
            ], true) || ($row['status'] === WfoDayResult::STATUS_EXCUSED
                && $row['statusReason'] === WfoDayResult::REASON_WAIVED)
        );
        $rows = array_slice(array_values($rows), 0, $limit);
        if ($rows === []) {
            return [];
        }

        $exceptions = $this->getWfoExceptionDao()->getActiveExceptionsByDate(
            $empNumber,
            end($rows)['date'],
            $rows[0]['date']
        );
        $earliestApplicable = $this->getWfoClock()->today()
            ->modify('-' . $this->getExceptionService()->getBackdateDays() . ' days')
            ->format('Y-m-d');

        return array_map(function (array $row) use ($exceptions, $earliestApplicable) {
            $exception = $exceptions[$row['date']] ?? null;
            return [
                'date' => $row['date'],
                'status' => $row['status'],
                'windowEnd' => $row['windowEnd'],
                'makeupDay' => $row['makeupDay'],
                'flagNoApproval' => $row['flagNoApproval'],
                'exception' => $exception === null
                    ? null
                    : ['id' => $exception['id'], 'status' => $exception['status'], 'category' => $exception['category']],
                'canApply' => $exception === null && $row['date'] >= $earliestApplicable,
                'canEdit' => $exception !== null && $exception['status'] === WfoException::STATUS_PENDING
                    && !$exception['raisedByHr'],
            ];
        }, $rows);
    }

    /**
     * The first of the next expected days that is not a full holiday or a full-day leave
     * @return array{date: string, holidayName: ?string}|null
     */
    private function getNextOfficeDay(int $empNumber): ?array
    {
        $upcoming = $this->getUpcomingOfficeDays($empNumber);
        if ($upcoming === []) {
            return null;
        }
        $leave = $this->getReportService()->getWfoInputDao()->getLeave(
            [$empNumber],
            $upcoming[0]['date'],
            end($upcoming)['date']
        )[$empNumber] ?? [];
        foreach ($upcoming as $day) {
            $fullHoliday = $day['holiday'] !== null && !$day['holiday']['half'];
            if ($fullHoliday || ($leave[$day['date']] ?? null) === EmployeeInputs::LEAVE_FULL) {
                continue;
            }
            return ['date' => $day['date'], 'holidayName' => $day['holiday']['name'] ?? null];
        }
        return null;
    }

    /**
     * Holiday (name, half), leave (EmployeeInputs::LEAVE_*) and active exception per date of the range
     * @return array{holidays: array<string, array{name: string, half: bool}>, leave: array<string, string>,
     *     exceptions: array<string, array{id: int, status: string}>}
     */
    private function getDayFlags(int $empNumber, string $from, string $to): array
    {
        $inputDao = $this->getReportService()->getWfoInputDao();
        $locationId = $inputDao->getEmployeeFacts([$empNumber])[$empNumber]['locationId'] ?? null;
        $holidays = array_map(
            fn (array $holiday) => ['name' => $holiday['name'], 'half' => $holiday['length'] !== 0],
            $inputDao->getHolidaysWithNames($locationId, $from, $to)
        );
        $exceptions = array_map(
            fn (array $exception) => ['id' => $exception['id'], 'status' => $exception['status']],
            $this->getWfoExceptionDao()->getActiveExceptionsByDate($empNumber, $from, $to)
        );
        return [
            'holidays' => $holidays,
            'leave' => $inputDao->getLeave([$empNumber], $from, $to)[$empNumber] ?? [],
            'exceptions' => $exceptions,
        ];
    }

    /**
     * @return array<string, array> the employee's overlaid day rows in the range by date
     */
    private function getRowsByDate(int $empNumber, string $from, string $to): array
    {
        $reportService = $this->getReportService();
        $rows = $reportService->overlay(
            $reportService->getWfoReportDao()->getEmployeeDayRows($empNumber, $from, $to),
            $reportService->getAsOf()
        );
        return array_column($rows, null, 'date');
    }

    private function isOfficeDay(?array $row): bool
    {
        return $row !== null && $row['reason'] !== WfoDayResult::EXPECTED_NONE;
    }

    /**
     * Dates come from the Leave plugin's OptionalHolidayService (the rule for what is effective for the
     * employee); the names from the same table
     * @return array<string, string> date => name
     */
    private function getOptionalHolidayNames(int $empNumber, ?int $locationId, string $from, string $to): array
    {
        $dates = $this->getContainer()->get(OptionalHolidayService::SERVICE_ID)
            ->getOptionalHolidayDatesForEmployee($empNumber, new DateTime($from), new DateTime($to));
        if ($dates === []) {
            return [];
        }
        $names = $this->getReportService()->getWfoInputDao()->getOptionalHolidayNames($locationId, $from, $to);
        return array_intersect_key($names, array_flip($dates));
    }
}
