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

use OrangeHRM\Entity\WfoDayResult;
use OrangeHRM\Wfo\Dao\WfoInputDao;
use OrangeHRM\Wfo\Dao\WfoReportDao;
use OrangeHRM\Wfo\Dto\WfoDailyReportSearchFilterParams;
use OrangeHRM\Wfo\Traits\Service\EvaluationServiceTrait;
use OrangeHRM\Wfo\Traits\Service\WfoSettingsServiceTrait;

/**
 * Fork patch (WFO): the stored day results with the live overlay (technical spec §5.3, plan ruling 1), for the
 * daily report and My WFO. Rows are read in bulk; the overlay makes one presence query per call.
 */
class ReportService
{
    use EvaluationServiceTrait;
    use WfoSettingsServiceTrait;

    private ?WfoReportDao $wfoReportDao = null;
    private ?WfoInputDao $wfoInputDao = null;
    /**
     * @var array<string, array> overlaid rows by filters other than status and paging
     */
    private array $overlaidRows = [];

    public function getWfoReportDao(): WfoReportDao
    {
        return $this->wfoReportDao ??= new WfoReportDao();
    }

    public function getWfoInputDao(): WfoInputDao
    {
        return $this->wfoInputDao ??= new WfoInputDao();
    }

    /**
     * The last evaluated date ('Y-m-d')
     */
    public function getAsOf(): string
    {
        return $this->getEvaluationService()->getAsOf();
    }

    /**
     * Whether the date's results may still change: after asOf, or with a non-final stored row
     */
    public function isProvisional(string $date): bool
    {
        return $date > $this->getAsOf() || $this->getWfoReportDao()->hasNonFinalRows($date);
    }

    /**
     * Plan ruling 1, for rows read by WfoReportDao (with their correction). Rows expected that day and either
     * after asOf or not final get: a correction if there is one, else live presence from a presence source →
     * ATTENDED_MANUAL / ATTENDED (no status reason); otherwise NOT_YET after asOf, the stored status up to it.
     * Their punch times and web-only flag are the live ones. Leave and holidays are not read live. Other rows
     * are returned unchanged.
     * @param array[] $rows each with empNumber, date, reason (expected), status, statusReason, webPunchOnly,
     *     deviceIn, deviceOut, final, correction
     * @return array[] in the same order
     */
    public function overlay(array $rows, string $asOf): array
    {
        $live = array_filter(
            $rows,
            fn (array $row) => $row['reason'] !== WfoDayResult::EXPECTED_NONE
                && ($row['date'] > $asOf || !$row['final'])
        );
        if ($live === []) {
            return $rows;
        }
        $dates = array_column($live, 'date');
        $presence = $this->getWfoInputDao()->getPresence(
            array_values(array_unique(array_column($live, 'empNumber'))),
            min($dates),
            max($dates),
            $this->getWfoSettingsService()->getPresenceSources()
        );

        foreach (array_keys($live) as $i) {
            $row = &$rows[$i];
            $day = $presence[$row['empNumber']][$row['date']] ?? null;
            $row['webPunchOnly'] = (bool)($day['webOnly'] ?? false);
            $row['deviceIn'] = WfoReportDao::toMinutes($day['in'] ?? null);
            $row['deviceOut'] = WfoReportDao::toMinutes($day['out'] ?? null);

            if ($row['correction'] !== null) {
                $status = $row['correction']['present'] ? WfoDayResult::STATUS_ATTENDED_MANUAL : null;
            } else {
                $status = $day !== null && !$day['webOnly'] ? WfoDayResult::STATUS_ATTENDED : null;
            }
            if ($status === null && $row['date'] > $asOf) {
                $status = WfoDayResult::STATUS_NOT_YET;
            }
            if ($status !== null) {
                $row['status'] = $status;
                $row['statusReason'] = null;
            }
        }
        unset($row);
        return $rows;
    }

    /**
     * My WFO: one employee's rows in the date range after the overlay, newest first, paged (a limit of 0: every
     * row from the offset). The overlay changes no row's membership, so the DAO pages.
     * @return array[] see WfoReportDao::getEmployeeDayRows
     */
    public function getMyDays(int $empNumber, ?string $fromDate, ?string $toDate, int $limit, int $offset): array
    {
        return $this->overlay(
            $this->getWfoReportDao()->getEmployeeDayRows($empNumber, $fromDate, $toDate, null, $limit, $offset),
            $this->getAsOf()
        );
    }

    public function countMyDays(int $empNumber, ?string $fromDate, ?string $toDate): int
    {
        return $this->getWfoReportDao()->countEmployeeDays($empNumber, $fromDate, $toDate);
    }

    /**
     * My WFO: the employee's misses still open after the overlay, oldest first
     * @return list<array{date: string, windowEnd: ?string}>
     */
    public function getOpenMakeUps(int $empNumber): array
    {
        $rows = $this->overlay(
            $this->getWfoReportDao()->getEmployeeDayRows($empNumber, null, null, WfoDayResult::STATUS_MISSED_OPEN),
            $this->getAsOf()
        );
        $open = array_filter($rows, fn (array $row) => $row['status'] === WfoDayResult::STATUS_MISSED_OPEN);
        return array_map(
            fn (array $row) => ['date' => $row['date'], 'windowEnd' => $row['windowEnd']],
            array_reverse(array_values($open))
        );
    }

    /**
     * Rows after the overlay, filtered (status included), sorted by last name, first name, and paged
     * (a limit of 0: every row from the offset)
     * @return array[] see WfoReportDao::getDayRows
     */
    public function getDailyRows(WfoDailyReportSearchFilterParams $filterParams): array
    {
        $rows = $this->getFilteredRows($filterParams);
        return $filterParams->getLimit() > 0
            ? array_slice($rows, $filterParams->getOffset(), $filterParams->getLimit())
            : array_slice($rows, $filterParams->getOffset());
    }

    public function getDailyCount(WfoDailyReportSearchFilterParams $filterParams): int
    {
        return count($this->getFilteredRows($filterParams));
    }

    /**
     * Ruling 3: the Expected tab's rows under the filters other than status and paging. Attended includes manual,
     * excused includes pending, missed is MISSED_OPEN + VIOLATION + MADE_UP (made up still missed that day).
     * @return array{expected: int, attended: int, excused: int, missed: int}
     */
    public function getDailyTotals(WfoDailyReportSearchFilterParams $filterParams): array
    {
        $groups = [
            'attended' => [WfoDayResult::STATUS_ATTENDED, WfoDayResult::STATUS_ATTENDED_MANUAL],
            'excused' => [WfoDayResult::STATUS_EXCUSED, WfoDayResult::STATUS_EXCUSED_PENDING],
            'missed' => [WfoDayResult::STATUS_MISSED_OPEN, WfoDayResult::STATUS_VIOLATION, WfoDayResult::STATUS_MADE_UP],
        ];
        $expected = clone $filterParams;
        $expected->setTab(WfoDailyReportSearchFilterParams::TAB_EXPECTED);
        $statuses = array_count_values(array_column($this->getOverlaidRows($expected), 'status'));

        $totals = ['expected' => array_sum($statuses)];
        foreach ($groups as $name => $group) {
            $totals[$name] = array_sum(array_intersect_key($statuses, array_flip($group)));
        }
        return $totals;
    }

    private function getFilteredRows(WfoDailyReportSearchFilterParams $filterParams): array
    {
        $rows = $this->getOverlaidRows($filterParams);
        $status = $filterParams->getStatus();
        if ($status === null) {
            return $rows;
        }
        return array_values(array_filter($rows, fn (array $row) => $row['status'] === $status));
    }

    /**
     * One read and one overlay per date, tab and filters (the API asks for rows, count and totals)
     */
    private function getOverlaidRows(WfoDailyReportSearchFilterParams $filterParams): array
    {
        $key = implode('|', [
            $filterParams->getDate(),
            $filterParams->getTab(),
            $filterParams->getLocationId(),
            $filterParams->getSubunitId(),
            $filterParams->getJobTitleId(),
            $filterParams->getPolicyId(),
        ]);
        if (!isset($this->overlaidRows[$key])) {
            // The DAO reads the Expected rows for the Not in tab; attendance is known only after the overlay
            $rows = $this->overlay($this->getWfoReportDao()->getDayRows($filterParams), $this->getAsOf());
            if ($filterParams->getTab() === WfoDailyReportSearchFilterParams::TAB_NOT_IN) {
                $attended = [WfoDayResult::STATUS_ATTENDED, WfoDayResult::STATUS_ATTENDED_MANUAL];
                $rows = array_values(
                    array_filter($rows, fn (array $row) => !in_array($row['status'], $attended, true))
                );
            }
            $this->overlaidRows[$key] = $rows;
        }
        return $this->overlaidRows[$key];
    }
}
