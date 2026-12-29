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

use OrangeHRM\Entity\WfoSchedule;
use OrangeHRM\Wfo\Api\Model\WfoScheduleModel;
use OrangeHRM\Wfo\Dao\WfoEmployeeSetupDao;
use OrangeHRM\Wfo\Dao\WfoScheduleUploadDao;
use OrangeHRM\Wfo\Traits\Service\WfoClockTrait;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as XlsxWriter;

/**
 * Fork patch (WFO)
 * The "current schedule" Excel: a row per current employee with the office days in force today, where they came from
 * and the next change. Built from a fixed number of queries however many employees there are.
 */
class CurrentScheduleExport
{
    use WfoClockTrait;

    public const HEADERS = [
        'Employee Id', 'Name', 'Location(s)', 'Sub-unit', 'Job title', 'Policy', 'Type', 'Office days', 'Effective from',
        'Set by', 'Upload', 'Remark', 'Next change', 'Next office days',
    ];

    private const PERIODS = ['W' => 'week', 'M' => 'month', 'Q' => 'quarter'];
    private const PERIOD_ADJECTIVES = ['W' => 'Weekly', 'M' => 'Monthly', 'Q' => 'Quarterly'];
    private const TYPES = ['FIXED' => 'Fixed', 'FLEX' => 'Flexible', 'BLOCK' => 'Block'];

    private ?WfoEmployeeSetupDao $wfoEmployeeSetupDao = null;
    private ?WfoScheduleUploadDao $wfoScheduleUploadDao = null;
    private ?ScheduleBulkService $scheduleBulkService = null;

    public function getWfoEmployeeSetupDao(): WfoEmployeeSetupDao
    {
        return $this->wfoEmployeeSetupDao ??= new WfoEmployeeSetupDao();
    }

    public function getWfoScheduleUploadDao(): WfoScheduleUploadDao
    {
        return $this->wfoScheduleUploadDao ??= new WfoScheduleUploadDao();
    }

    public function getScheduleBulkService(): ScheduleBulkService
    {
        return $this->scheduleBulkService ??= new ScheduleBulkService();
    }

    public function getFileName(): string
    {
        return 'wfo-current-schedule-' . $this->getWfoClock()->today()->format('Y-m-d') . '.xlsx';
    }

    /**
     * @return string .xlsx content
     */
    public function getContent(): string
    {
        return self::toXlsx('Current schedule', self::HEADERS, $this->getRows());
    }

    /**
     * One sheet of text cells with a bold, frozen, filtered header row; also used by TodayScheduleExport
     * @param string[] $headers
     * @param array<int, array<int, string>> $rows
     * @return string .xlsx content
     */
    public static function toXlsx(string $title, array $headers, array $rows): string
    {
        WfoLibraries::load();
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle($title);
        $lastColumn = Coordinate::stringFromColumnIndex(count($headers));
        foreach (array_merge([$headers], $rows) as $index => $cells) {
            foreach (array_values($cells) as $column => $value) {
                // Text, so Excel keeps Employee Ids and dates as written
                $sheet->setCellValueExplicit(
                    Coordinate::stringFromColumnIndex($column + 1) . ($index + 1),
                    (string)$value,
                    DataType::TYPE_STRING
                );
            }
        }
        foreach (range(1, count($headers)) as $column) {
            $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($column))->setWidth(18);
        }
        $sheet->getStyle("A1:{$lastColumn}1")->getFont()->setBold(true);
        $sheet->freezePane('A2');
        $sheet->setAutoFilter("A1:{$lastColumn}" . (count($rows) + 1));

        $stream = fopen('php://temp', 'r+');
        (new XlsxWriter($spreadsheet))->save($stream);
        rewind($stream);
        $content = stream_get_contents($stream);
        fclose($stream);
        return $content;
    }

    /**
     * @return array<int, array<int, string>> the cells of each employee, in HEADERS order
     */
    private function getRows(): array
    {
        $dao = $this->getWfoEmployeeSetupDao();
        $today = $this->getWfoClock()->today();
        $employees = ScheduleBulkService::sortByEmployeeId($dao->getScheduleEmployeeRows(null));
        $empNumbers = array_column($employees, 'empNumber');
        $locations = $dao->getLocationNamesOf($empNumbers);
        $resolved = $this->getScheduleBulkService()->resolveShownAndNext($empNumbers, $today);
        $inForce = array_filter(array_column($resolved, 'shownSchedule'));

        $userIds = [];
        $uploadIds = [];
        foreach ($inForce as $schedule) {
            $userId = ($schedule->getUpdatedBy() ?? $schedule->getCreatedBy())?->getId();
            $userId === null || $userIds[$userId] = $userId;
            $uploadId = $schedule->getUpload()?->getId();
            $uploadId === null || $uploadIds[$uploadId] = $uploadId;
        }
        $authors = $dao->getUserEmployeeNames(array_values($userIds));
        $uploads = $this->getWfoScheduleUploadDao()->getUploadsByIds(array_values($uploadIds));

        $rows = [];
        foreach ($employees as $employee) {
            $empNumber = $employee['empNumber'];
            $schedule = $resolved[$empNumber]['shownSchedule'];
            $policy = $resolved[$empNumber]['shownPolicy'];
            $setBy = 'Not set';
            $upload = '';
            if ($schedule !== null) {
                $source = WfoScheduleModel::sourceOf($schedule);
                if ($source === 'UPLOAD') {
                    $setBy = 'Upload';
                    $uploadEntity = $uploads[$schedule->getUpload()->getId()];
                    $upload = ($uploadEntity->getLocation()?->getName() ?? '(deleted)') . ' · '
                        . ($uploadEntity->getSubunit()?->getName() ?? '(deleted)')
                        . ' from ' . $uploadEntity->getEffectiveFrom()->format('Y-m-d');
                } elseif ($source === 'EDIT') {
                    $userId = ($schedule->getUpdatedBy() ?? $schedule->getCreatedBy())->getId();
                    $setBy = 'Edit by ' . ($authors[$userId] ?? 'HR');
                } else {
                    $setBy = 'Earlier setup';
                }
            }
            $following = $resolved[$empNumber]['nextSchedule'];
            $rows[] = [
                $employee['employeeId'] ?? '',
                trim($employee['firstName'] . ' ' . $employee['lastName']),
                implode(', ', $locations[$empNumber] ?? []),
                $employee['subunit'] ?? '',
                $employee['jobTitle'] === null ? '' : $employee['jobTitle'],
                $policy['name'] ?? '',
                $this->type($policy),
                $this->officeDays($policy, $schedule),
                $this->effectiveFrom($policy, $schedule),
                $setBy,
                $upload,
                $schedule?->getRemark() ?? '',
                $following?->getEffectiveFrom()->format('Y-m-d') ?? '',
                $this->days($following),
            ];
        }
        return $rows;
    }

    private function days(?WfoSchedule $schedule): string
    {
        return $schedule === null ? '' : implode(',', $schedule->getWeekdayNames());
    }

    /**
     * Fixed rows: when the shown schedule starts. Flexible, block and exempt ones have no days: when the policy starts.
     */
    private function effectiveFrom(?array $policy, ?WfoSchedule $schedule): string
    {
        if (in_array($policy['scheduleType'] ?? 'NONE', ['FLEX', 'BLOCK', 'EXEMPT'], true)) {
            return $policy['from'];
        }
        return $schedule?->getEffectiveFrom()->format('Y-m-d') ?? '';
    }

    private function type(?array $policy): string
    {
        $type = $policy['scheduleType'] ?? 'NONE';
        if ($type === 'EXEMPT') {
            return 'Exempt';
        }
        $period = self::PERIOD_ADJECTIVES[$policy['period'] ?? ''] ?? null;
        $label = self::TYPES[$type] ?? null;
        return $period === null || $label === null ? '' : $period . ' · ' . $label;
    }

    private function officeDays(?array $policy, ?WfoSchedule $schedule): string
    {
        switch ($policy['scheduleType'] ?? 'NONE') {
            case 'FLEX':
                return $policy['requiredDays'] . ' days a ' . self::PERIODS[$policy['period']] . ', any days';
            case 'BLOCK':
                return 'Block';
            case 'EXEMPT':
                return '—';
            default:
                return $this->days($schedule);
        }
    }
}
