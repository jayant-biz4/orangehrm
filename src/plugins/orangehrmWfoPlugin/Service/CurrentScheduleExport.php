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
        'Employee Id', 'Name', 'Location(s)', 'Sub-unit', 'Job title', 'Policy', 'Office days', 'Effective from',
        'Set by', 'Upload', 'Remark', 'Next change', 'Next office days',
    ];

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
        $rows = $this->getRows();
        WfoLibraries::load();
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Current schedule');
        $lastColumn = Coordinate::stringFromColumnIndex(count(self::HEADERS));
        foreach (array_merge([self::HEADERS], $rows) as $index => $cells) {
            foreach (array_values($cells) as $column => $value) {
                // Text, so Excel keeps Employee Ids and dates as written
                $sheet->setCellValueExplicit(
                    Coordinate::stringFromColumnIndex($column + 1) . ($index + 1),
                    (string)$value,
                    DataType::TYPE_STRING
                );
            }
        }
        foreach (range(1, count(self::HEADERS)) as $column) {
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
        $employees = $dao->getScheduleEmployeeRows(null);
        $empNumbers = array_column($employees, 'empNumber');
        $locations = $dao->getLocationNamesOf($empNumbers);
        $policies = $this->getScheduleBulkService()->getPoliciesInForce($empNumbers, $today);

        // by employee then date: the last one on or before today is in force, the first after it is next
        $inForce = [];
        $next = [];
        foreach ($dao->getSchedulesOf($empNumbers) as $schedule) {
            $empNumber = $schedule->getEmployee()->getEmpNumber();
            if ($schedule->getEffectiveFrom() <= $today) {
                $inForce[$empNumber] = $schedule;
            } else {
                $next[$empNumber] ??= $schedule;
            }
        }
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
            $schedule = $inForce[$empNumber] ?? null;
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
            $following = $next[$empNumber] ?? null;
            $rows[] = [
                $employee['employeeId'] ?? '',
                trim($employee['firstName'] . ' ' . $employee['lastName']),
                implode(', ', $locations[$empNumber] ?? []),
                $employee['subunit'] ?? '',
                $employee['jobTitle'] === null ? '' : $employee['jobTitle'],
                $policies[$empNumber]['name'] ?? '',
                $this->days($schedule),
                $schedule?->getEffectiveFrom()->format('Y-m-d') ?? '',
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
}
