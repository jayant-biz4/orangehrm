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
use DateTimeInterface;
use InvalidArgumentException;
use OrangeHRM\Core\Api\V2\Exception\ForbiddenException;
use OrangeHRM\Core\Api\V2\Exception\InvalidParamException;
use OrangeHRM\Core\Api\V2\Exception\RecordNotFoundException;
use OrangeHRM\Core\Traits\Auth\AuthUserTrait;
use OrangeHRM\Core\Traits\CacheTrait;
use OrangeHRM\Core\Traits\LoggerTrait;
use OrangeHRM\Core\Traits\ORM\EntityManagerHelperTrait;
use OrangeHRM\Entity\Employee;
use OrangeHRM\Entity\Location;
use OrangeHRM\Entity\Subunit;
use OrangeHRM\Entity\User;
use OrangeHRM\Entity\WfoPolicyVersion;
use OrangeHRM\Entity\WfoScheduleUpload;
use OrangeHRM\Wfo\Api\Model\WfoScheduleUploadModel;
use OrangeHRM\Wfo\Dao\WfoEmployeeSetupDao;
use OrangeHRM\Wfo\Dao\WfoLookupDao;
use OrangeHRM\Wfo\Dao\WfoScheduleUploadDao;
use OrangeHRM\Wfo\Exception\WfoEmployeeLockedException;
use OrangeHRM\Wfo\Traits\Service\EvaluateAfterWriteTrait;
use OrangeHRM\Wfo\Traits\Service\ScheduleServiceTrait;
use OrangeHRM\Wfo\Traits\Service\WfoClockTrait;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Style\Protection;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as XlsxWriter;
use Throwable;

/**
 * Fork patch (WFO)
 * Schedule spreadsheet upload. An upload is scoped to a location + sub-unit and starts on one Monday; the file lists
 * Employee Id + Weekdays. Each row is checked by running it through ScheduleService::save() inside a transaction that
 * is rolled back, so the rules can't drift. The checked file waits in the cache for an hour; saving keeps the original
 * file and an upload record, checks every row again and saves each valid row in its own transaction.
 */
class ScheduleUploadService
{
    use AuthUserTrait;
    use CacheTrait;
    use EntityManagerHelperTrait;
    use EvaluateAfterWriteTrait;
    use LoggerTrait;
    use ScheduleServiceTrait;
    use WfoClockTrait;

    public const HISTORY_ENTITY = 'schedule_upload';
    public const HISTORY_ACTION = 'UPLOAD';
    public const STATUS_ACTIVE = 'active';
    public const STATUS_ALL = 'all';
    public const NOW_IN_FORCE = 'IN_FORCE';
    public const NOW_STARTS = 'STARTS';
    public const NOW_CHANGED_BY_EDIT = 'CHANGED_BY_EDIT';
    public const NOW_CHANGED_BY_UPLOAD = 'CHANGED_BY_UPLOAD';
    public const NOW_NOT_SAVED = 'NOT_SAVED';
    private const CACHE_PREFIX = 'wfo_schedule_upload_';
    /** The template's day dropdown (full names, as HR writes them); the reader also takes short names */
    private const TEMPLATE_WEEKDAYS = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
    private const SHORT_WEEKDAYS = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];
    private const CACHE_SECONDS = 3600;
    private const SCOPE_SEPARATOR = ' · ';
    private const DELETED = '(deleted)';

    private ?ScheduleUploadReader $reader = null;
    private ?WfoHistoryService $wfoHistoryService = null;
    private ?ScheduleFileStore $fileStore = null;
    private ?WfoEmployeeSetupDao $wfoEmployeeSetupDao = null;
    private ?WfoLookupDao $wfoLookupDao = null;
    private ?WfoScheduleUploadDao $wfoScheduleUploadDao = null;
    private ?ScheduleUploadStatus $scheduleUploadStatus = null;
    private ?ScheduleBulkService $scheduleBulkService = null;

    public function getReader(): ScheduleUploadReader
    {
        return $this->reader ??= new ScheduleUploadReader();
    }

    public function getWfoHistoryService(): WfoHistoryService
    {
        return $this->wfoHistoryService ??= new WfoHistoryService();
    }

    public function getFileStore(): ScheduleFileStore
    {
        return $this->fileStore ??= new ScheduleFileStore();
    }

    public function setFileStore(ScheduleFileStore $fileStore): void
    {
        $this->fileStore = $fileStore;
    }

    public function getWfoEmployeeSetupDao(): WfoEmployeeSetupDao
    {
        return $this->wfoEmployeeSetupDao ??= new WfoEmployeeSetupDao();
    }

    public function getWfoLookupDao(): WfoLookupDao
    {
        return $this->wfoLookupDao ??= new WfoLookupDao();
    }

    public function getWfoScheduleUploadDao(): WfoScheduleUploadDao
    {
        return $this->wfoScheduleUploadDao ??= new WfoScheduleUploadDao();
    }

    public function getScheduleBulkService(): ScheduleBulkService
    {
        return $this->scheduleBulkService ??= new ScheduleBulkService();
    }

    public function getScheduleUploadStatus(): ScheduleUploadStatus
    {
        return $this->scheduleUploadStatus ??= new ScheduleUploadStatus();
    }

    /**
     * The upload template for a scope: a row per current employee in it, not covered by a narrower upload, with the
     * policy on the date and the office days now. Only Weekdays can be edited.
     * @return string .xlsx content
     * @throws InvalidParamException the location or sub-unit doesn't exist or the date is not a Monday
     */
    public function getTemplate(int $locationId, int $subunitId, DateTimeInterface $effectiveFrom): string
    {
        $scope = $this->getScope($locationId, $subunitId, $effectiveFrom);
        $date = $scope['date'];
        $bulk = $this->getScheduleBulkService();
        $inScope = $this->getWfoLookupDao()->getCurrentEmpNumbersMatching($this->scopeFilters($scope));
        $employees = $this->getWfoEmployeeSetupDao()->getScheduleEmployeeRows($inScope);
        $narrowerScopes = $this->getNarrowerScopes($locationId, $subunitId, $date);
        $employees = array_values(array_filter(
            $employees,
            fn (array $employee) => $this->coveredBy($employee['subunitLft'], $employee['subunitRgt'], $narrowerScopes) === null
        ));
        // Only people on a fixed-weekdays policy on the date take office days
        $policies = $bulk->getPoliciesInForce(array_column($employees, 'empNumber'), $date);
        $employees = array_values(array_filter(
            $employees,
            fn (array $employee) => ($policies[$employee['empNumber']]['type'] ?? null) === WfoPolicyVersion::SCHEDULE_TYPE_FIXED
        ));
        $empNumbers = array_column($employees, 'empNumber');
        // The days in force on the upload's date, so an untouched row doesn't undo a change saved for it
        $schedules = $bulk->getSchedulesInForce($empNumbers, $date);

        WfoLibraries::load();
        // One weekday dropdown per office day: as many columns as anyone in the file needs, at least 3
        $dayCount = max(3, ...array_map(
            fn (array $employee) => (int)($policies[$employee['empNumber']]['requiredDays'] ?? 0),
            $employees ?: [['empNumber' => 0]]
        ));
        $dayCount = min($dayCount, ScheduleUploadReader::MAX_DAY_COLUMNS);
        $headers = ['Employee Id', 'Name', 'Job title', 'Sub-unit', 'Policy', 'Office days needed', 'Current office days'];
        $firstDayIndex = count($headers) + 1;
        for ($day = 1; $day <= $dayCount; $day++) {
            $headers[] = ScheduleUploadReader::DAY_HEADER_PREFIX . $day;
        }
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Schedules');
        $lastColumn = Coordinate::stringFromColumnIndex(count($headers));
        $lastInfoColumn = Coordinate::stringFromColumnIndex($firstDayIndex - 1);
        $lastRow = max(count($employees), 1) + 1;
        // Text, so Excel keeps Employee Ids as typed
        $sheet->getStyle("A1:$lastColumn" . ScheduleUploadReader::MAX_ROWS)->getNumberFormat()
            ->setFormatCode(NumberFormat::FORMAT_TEXT);
        foreach ($headers as $index => $header) {
            $column = Coordinate::stringFromColumnIndex($index + 1);
            $sheet->setCellValueExplicit("{$column}1", $header, DataType::TYPE_STRING);
            $sheet->getColumnDimension($column)->setWidth($index + 1 >= $firstDayIndex ? 14 : 18);
        }
        $dropdown = new DataValidation();
        $dropdown->setType(DataValidation::TYPE_LIST)
            ->setAllowBlank(true)
            ->setShowDropDown(true)
            ->setShowErrorMessage(true)
            ->setErrorTitle('Office day')
            ->setError('Pick a weekday from the list')
            ->setFormula1('"' . implode(',', self::TEMPLATE_WEEKDAYS) . '"');
        $row = 1;
        foreach ($employees as $employee) {
            $row++;
            $empNumber = $employee['empNumber'];
            $policy = $policies[$empNumber];
            $needed = $policy['requiredDays'];
            $policyName = $policy['name'];
            $current = isset($schedules[$empNumber]) ? $schedules[$empNumber]->getWeekdayNames() : [];
            // A schedule that no longer fits the policy is not cut to fit: the day cells stay empty, so HR chooses
            $prefill = $needed !== null && count($current) === (int)$needed ? $current : [];
            $fullNames = array_combine(self::SHORT_WEEKDAYS, self::TEMPLATE_WEEKDAYS);
            $cells = [
                $employee['employeeId'] ?? '',
                trim($employee['firstName'] . ' ' . $employee['lastName']),
                $employee['jobTitle'] ?? '',
                $employee['subunit'] ?? '',
                $policyName,
                $needed === null ? '' : (string)$needed,
                implode(',', $current),
            ];
            foreach ($cells as $index => $value) {
                $sheet->setCellValueExplicit(
                    Coordinate::stringFromColumnIndex($index + 1) . $row,
                    $value,
                    DataType::TYPE_STRING
                );
            }
            for ($day = 1; $day <= $dayCount; $day++) {
                $cell = Coordinate::stringFromColumnIndex($firstDayIndex + $day - 1) . $row;
                if ($needed !== null && $day > (int)$needed) {
                    // Not needed for this policy: greyed and locked
                    $sheet->getStyle($cell)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('DDDDDD');
                    continue;
                }
                $name = $prefill[$day - 1] ?? null;
                if ($name !== null) {
                    $sheet->setCellValueExplicit($cell, $fullNames[$name] ?? $name, DataType::TYPE_STRING);
                }
                $sheet->getStyle($cell)->getProtection()->setLocked(Protection::PROTECTION_UNPROTECTED);
                $sheet->getCell($cell)->setDataValidation(clone $dropdown);
            }
        }
        $sheet->getStyle("A1:{$lastColumn}1")->getFont()->setBold(true);
        $sheet->freezePane('A2');
        // Informational columns are greyed and locked; only the needed Day cells can be edited (no password)
        $sheet->getStyle("A2:$lastInfoColumn$lastRow")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('EEEEEE');
        $sheet->getProtection()->setSheet(true);
        $sheet->getProtection()->setAutoFilter(false);
        $sheet->getProtection()->setSort(false);
        $sheet->getProtection()->setFormatColumns(false);

        $stream = fopen('php://temp', 'r+');
        (new XlsxWriter($spreadsheet))->save($stream);
        rewind($stream);
        $content = stream_get_contents($stream);
        fclose($stream);
        return $content;
    }

    /**
     * Checks the file against the scope and keeps it for save()
     * @return array{uploadId: string|null, fileName: string, fileError: string|null, rows: array<int, array>}
     *     fileError (and no uploadId) when the file can't be read
     * @throws InvalidParamException the location or sub-unit doesn't exist or the date is not a Monday
     */
    public function upload(
        string $fileName,
        string $content,
        int $locationId,
        int $subunitId,
        DateTimeInterface $effectiveFrom
    ): array {
        $scope = $this->getScope($locationId, $subunitId, $effectiveFrom);
        try {
            $rows = $this->getReader()->read($fileName, $content);
        } catch (InvalidParamException $e) {
            return [
                'uploadId' => null,
                'fileName' => $fileName,
                'fileError' => $e->getErrorBag()['file']->getMessage(),
                'rows' => [],
            ];
        }
        $uploadId = bin2hex(random_bytes(16));
        $item = $this->getCache()->getItem(self::CACHE_PREFIX . $uploadId);
        $item->set([
            'userId' => $this->getAuthUser()->getUserId(),
            'fileName' => $fileName,
            'content' => base64_encode($content),
            'locationId' => $locationId,
            'subunitId' => $subunitId,
            'effectiveFrom' => $scope['date']->format('Y-m-d'),
            'rows' => $rows,
        ]);
        $item->expiresAfter(self::CACHE_SECONDS);
        $this->getCache()->save($item);
        return [
            'uploadId' => $uploadId,
            'fileName' => $fileName,
            'fileError' => null,
            'rows' => $this->checkRows($rows, $scope, true, null),
        ];
    }

    /**
     * Stores the file, records the upload, checks every row again and saves the valid ones. With rows in error, saves
     * only when $saveValidRows. The employees of the saved rows are then evaluated once.
     * @return array{id: int, fileName: string, rows: array<int, array>}
     * @throws RecordNotFoundException when the upload expired or is another user's
     * @throws InvalidParamException when rows have errors and $saveValidRows is false
     * @throws \RuntimeException when the file can't be stored (nothing is saved)
     */
    public function save(string $uploadId, bool $saveValidRows): array
    {
        $key = self::CACHE_PREFIX . $uploadId;
        $item = $this->getCache()->getItem($key);
        $cached = $item->isHit() ? $item->get() : null;
        if (!is_array($cached) || $cached['userId'] !== $this->getAuthUser()->getUserId()) {
            throw new RecordNotFoundException('The upload has expired: upload the file again');
        }
        $scope = $this->getScope($cached['locationId'], $cached['subunitId'], new DateTime($cached['effectiveFrom']));
        $checked = $this->checkRows($cached['rows'], $scope, true, null);
        $hasErrors = array_filter($checked, fn (array $row) => $row['errors'] !== []) !== [];
        if ($hasErrors && !$saveValidRows) {
            throw new InvalidParamException([
                'saveValidRows' => new InvalidArgumentException('Some rows have errors'),
            ]);
        }

        $storedName = $this->getFileStore()->store((string)base64_decode($cached['content']));
        $upload = (new WfoScheduleUpload())
            ->setLocation($this->getReference(Location::class, $scope['location']->getId()))
            ->setSubunit($this->getReference(Subunit::class, $scope['subunit']->getId()))
            ->setEffectiveFrom($scope['date'])
            ->setFileName($cached['fileName'])
            ->setStoredName($storedName)
            ->setRowCount(count($checked));
        $upload->setCreatedBy($this->getUserReference());
        $upload->setCreatedAt($this->getWfoClock()->nowUtc());
        $this->getWfoScheduleUploadDao()->saveUpload($upload);
        $id = $upload->getId();

        $results = $this->checkRows($cached['rows'], $scope, false, $id);
        $this->getCache()->deleteItem($key);

        $savedRows = array_filter($results, fn (array $row) => $row['saved']);
        $upload = $this->getWfoScheduleUploadDao()->getUpload($id);
        $upload->setSavedCount(count($savedRows))
            ->setFailedCount(count($results) - count($savedRows))
            ->setRows(array_map(fn (array $row) => $this->storedRow($row), $results));
        $this->getWfoScheduleUploadDao()->saveUpload($upload);
        $this->getWfoHistoryService()->record(self::HISTORY_ENTITY, $id, null, self::HISTORY_ACTION, null, [
            'fileName' => $cached['fileName'],
            'rows' => count($results),
            'saved' => count($savedRows),
            'failed' => count($results) - count($savedRows),
        ]);
        $this->evaluateAfterWrite(array_column($savedRows, 'empNumber'));
        return [
            'id' => $id,
            'fileName' => $cached['fileName'],
            'rows' => $this->withoutInternals($results),
        ];
    }

    /**
     * Uploads with their derived status, newest first. 'active' = Current + Upcoming.
     * @return array{items: array<int, array{upload: WfoScheduleUpload, status: string, replacedOn: string|null,
     *     uploadedBy: array{empNumber: int|null, name: string}}>, total: int}
     */
    public function getUploads(string $status, int $limit, int $offset): array
    {
        $dao = $this->getWfoScheduleUploadDao();
        $summaries = $dao->getUploadSummaries();
        $statuses = $this->getScheduleUploadStatus()->statusesOfRows($summaries, $this->getWfoClock()->today());
        $ids = array_column($summaries, 'id');
        if ($status === self::STATUS_ACTIVE) {
            $ids = array_values(array_filter(
                $ids,
                fn (int $id) => $statuses[$id]['status'] !== ScheduleUploadStatus::REPLACED
            ));
        }
        $total = count($ids);
        $uploads = $dao->getUploadsByIds(array_slice($ids, $offset, $limit));
        $pageIds = array_slice($ids, $offset, $limit);
        $users = $dao->getUserDetails($this->creatorIds($uploads));
        $items = [];
        foreach ($pageIds as $id) {
            $items[] = $this->getItem($uploads[$id], $statuses, $users);
        }
        return ['items' => $items, 'total' => $total];
    }

    /**
     * The upload's header, its rows with what each employee has now, and the number of rows per "now"
     * @throws RecordNotFoundException
     */
    public function getUploadDetail(int $id): array
    {
        $dao = $this->getWfoScheduleUploadDao();
        $upload = $dao->getUpload($id);
        if ($upload === null) {
            throw new RecordNotFoundException('No such upload');
        }
        $today = $this->getWfoClock()->today()->format('Y-m-d');
        $statuses = $this->getScheduleUploadStatus()
            ->statusesOfRows($dao->getUploadSummaries(), $this->getWfoClock()->today());

        $rows = $upload->getRows();
        $empNumbers = array_values(array_filter(array_column($rows, 'empNumber')));
        $latest = [];
        // Oldest first, so the last of each employee is the one in force the longest from now on
        foreach ($this->getWfoEmployeeSetupDao()->getSchedulesOf($empNumbers) as $schedule) {
            $latest[$schedule->getEmployee()->getEmpNumber()] = $schedule;
        }
        $userIds = [];
        foreach ($latest as $schedule) {
            $author = $schedule->getUpdatedBy() ?? $schedule->getCreatedBy();
            $author === null || $userIds[$author->getId()] = $author->getId();
        }
        $names = $this->getWfoEmployeeSetupDao()->getUserEmployeeNames(array_values($userIds));

        $counts = array_fill_keys([
            self::NOW_IN_FORCE, self::NOW_STARTS, self::NOW_CHANGED_BY_EDIT,
            self::NOW_CHANGED_BY_UPLOAD, self::NOW_NOT_SAVED,
        ], 0);
        $scopes = [];
        foreach ($rows as $index => $row) {
            $now = [
                'status' => self::NOW_NOT_SAVED,
                'effectiveFrom' => null,
                'by' => null,
                'uploadId' => null,
                'scope' => null,
                'error' => $row['error'],
            ];
            $schedule = $row['error'] === null && $row['empNumber'] !== null ? ($latest[$row['empNumber']] ?? null) : null;
            if ($schedule !== null) {
                $now['error'] = null;
                $now['effectiveFrom'] = $schedule->getEffectiveFrom()->format('Y-m-d');
                $scheduleUpload = $schedule->getUpload();
                if ($scheduleUpload !== null && $scheduleUpload->getId() === $id) {
                    $now['status'] = $now['effectiveFrom'] <= $today ? self::NOW_IN_FORCE : self::NOW_STARTS;
                } elseif ($scheduleUpload === null) {
                    $author = $schedule->getUpdatedBy() ?? $schedule->getCreatedBy();
                    $now['status'] = self::NOW_CHANGED_BY_EDIT;
                    $now['by'] = $author === null ? null : ($names[$author->getId()] ?? $author->getUserName());
                } else {
                    $now['status'] = self::NOW_CHANGED_BY_UPLOAD;
                    $now['uploadId'] = $scheduleUpload->getId();
                    $scopes[$now['uploadId']] ??= $this->scopeName($scheduleUpload->getLocation(), $scheduleUpload->getSubunit());
                    $now['scope'] = $scopes[$now['uploadId']];
                }
            }
            $counts[$now['status']]++;
            $rows[$index]['now'] = $now;
        }
        return WfoScheduleUploadModel::headerOf($this->getItem(
            $upload,
            $statuses,
            $dao->getUserDetails($this->creatorIds([$upload]))
        )) + ['rows' => $rows, 'counts' => $counts];
    }

    /**
     * The scopes of the uploads inside this scope's sub-unit tree, in the same location, effective on or before the
     * date (ruling 6), newest last
     * @return array<int, array{lft: int, rgt: int, name: string}>
     */
    private function getNarrowerScopes(int $locationId, int $subunitId, DateTimeInterface $on): array
    {
        $narrower = $this->getWfoScheduleUploadDao()->getNarrowerUploads($locationId, $subunitId, $on);
        return array_map(fn (WfoScheduleUpload $upload) => [
            'lft' => $upload->getSubunit()->getLft(),
            'rgt' => $upload->getSubunit()->getRgt(),
            'name' => $this->scopeName($upload->getLocation(), $upload->getSubunit()),
        ], array_reverse($narrower));
    }

    /**
     * @param array<int, array{lft: int, rgt: int, name: string}> $narrowerScopes
     * @return string|null the name of the narrower scope that holds the sub-unit
     */
    private function coveredBy(?int $lft, ?int $rgt, array $narrowerScopes): ?string
    {
        if ($lft === null || $rgt === null) {
            return null;
        }
        foreach ($narrowerScopes as $narrowerScope) {
            if ($narrowerScope['lft'] <= $lft && $rgt <= $narrowerScope['rgt']) {
                return $narrowerScope['name'];
            }
        }
        return null;
    }

    /**
     * @return array{location: Location, subunit: Subunit, date: DateTime}
     * @throws InvalidParamException
     */
    private function getScope(int $locationId, int $subunitId, DateTimeInterface $effectiveFrom): array
    {
        $location = $this->getRepository(Location::class)->find($locationId);
        if ($location === null) {
            throw $this->invalidParam('locationId', 'No such location');
        }
        $subunit = $this->getRepository(Subunit::class)->find($subunitId);
        if ($subunit === null) {
            throw $this->invalidParam('subunitId', 'No such sub-unit');
        }
        $date = new DateTime($effectiveFrom->format('Y-m-d'));
        if ($date->format('N') !== '1') {
            throw $this->invalidParam('effectiveFrom', 'A schedule must start on a Monday');
        }
        return ['location' => $location, 'subunit' => $subunit, 'date' => $date];
    }

    /**
     * @param array<int, array<string, string>> $rows by line
     * @param array{location: Location, subunit: Subunit, date: DateTime} $scope
     * @param int|null $uploadId the saved upload the rows belong to; null for a check
     * @return array<int, array> the row's cells plus line, employeeName, errors, saved and empNumber
     */
    private function checkRows(array $rows, array $scope, bool $dryRun, ?int $uploadId): array
    {
        $reader = $this->getReader();
        $employees = $this->getEmployees(array_column($rows, ScheduleUploadReader::COLUMN_EMPLOYEE_ID));
        $locationId = $scope['location']->getId();
        $subunitId = $scope['subunit']->getId();
        $inScope = array_flip($this->getWfoLookupDao()->getCurrentEmpNumbersMatching($this->scopeFilters($scope)));
        $narrowerScopes = $this->getNarrowerScopes($locationId, $subunitId, $scope['date']);
        $scopeName = $this->scopeName($scope['location'], $scope['subunit']);
        $duplicates = array_flip($reader->duplicateLines($rows));
        $date = $scope['date'];

        // Everything that needs no save first: running a row clears the entity manager
        $checked = [];
        foreach ($rows as $line => $row) {
            $employee = $employees[$row[ScheduleUploadReader::COLUMN_EMPLOYEE_ID]] ?? null;
            $errors = [];
            if ($row[ScheduleUploadReader::COLUMN_EMPLOYEE_ID] === '') {
                $errors[] = 'Employee Id is required';
            } elseif ($employee === null) {
                $errors[] = 'No current employee has this Employee Id';
            }
            if (isset($duplicates[$line])) {
                $errors[] = 'Employee Id appears more than once in the file';
            }
            $weekdays = null;
            if ($row[ScheduleUploadReader::COLUMN_WEEKDAYS] === '') {
                $errors[] = 'Office days are required (Day 1, Day 2 ... or Weekdays)';
            } else {
                $weekdays = $reader->parseWeekdays($row[ScheduleUploadReader::COLUMN_WEEKDAYS]);
                if ($weekdays === null || $weekdays === []) {
                    $weekdays = null;
                    $errors[] = 'Office days: use day names such as Tuesday or Tue';
                }
            }
            if ($employee !== null) {
                if (!isset($inScope[$employee->getEmpNumber()])) {
                    $errors[] = "Not in $scopeName";
                } else {
                    $covered = $this->coveredBy($employee->getSubDivision()?->getLft(), $employee->getSubDivision()?->getRgt(), $narrowerScopes);
                    $covered === null || $errors[] = 'Covered by the ' . $covered . ' upload';
                }
            }
            $checked[$line] = [
                'row' => $row,
                'empNumber' => $employee?->getEmpNumber(),
                'name' => $employee === null ? null : trim($employee->getFirstName() . ' ' . $employee->getLastName()),
                'weekdays' => $weekdays,
                'errors' => $errors,
            ];
        }

        $results = [];
        foreach ($checked as $line => $item) {
            $errors = $item['errors'];
            $saved = false;
            if ($errors === []) {
                $error = $this->runRow($item['empNumber'], $item['weekdays'], $date, $uploadId, $dryRun);
                if ($error === null) {
                    $saved = !$dryRun;
                } else {
                    $errors[] = $error;
                }
            }
            $results[] = array_merge($item['row'], [
                'line' => $line,
                'employeeName' => $item['name'],
                'errors' => $errors,
                'saved' => $saved,
                'empNumber' => $item['empNumber'],
                'weekdayNames' => $item['weekdays'],
            ]);
        }
        return $dryRun ? $this->withoutInternals($results) : $results;
    }

    /**
     * @return array<int, array> the rows without the keys only save() needs
     */
    private function withoutInternals(array $results): array
    {
        return array_map(function (array $row) {
            unset($row['empNumber'], $row['weekdayNames']);
            return $row;
        }, $results);
    }

    /**
     * What is kept of a row in the upload record
     * @return array{line: int, employeeId: string, empNumber: int|null, name: string|null, weekdays: string[]|null,
     *     error: string|null}
     */
    private function storedRow(array $row): array
    {
        return [
            'line' => $row['line'],
            'employeeId' => $row[ScheduleUploadReader::COLUMN_EMPLOYEE_ID],
            'empNumber' => $row['empNumber'],
            'name' => $row['employeeName'],
            'weekdays' => $row['weekdayNames'],
            'error' => $row['errors'] === [] ? null : implode('; ', $row['errors']),
        ];
    }

    /**
     * Saves the row's schedule from the upload's date, all or nothing
     * @param string[] $weekdays
     * @return string|null the reason it can't be saved
     */
    private function runRow(int $empNumber, array $weekdays, DateTime $date, ?int $uploadId, bool $dryRun): ?string
    {
        $this->beginTransaction();
        try {
            $upload = $uploadId === null ? null : $this->getReference(WfoScheduleUpload::class, $uploadId);
            $this->getScheduleService()->save($empNumber, $weekdays, $date, null, $upload);
            if ($dryRun) {
                $this->rollBackTransaction();
            } else {
                $this->commitTransaction();
            }
            return null;
        } catch (InvalidParamException $e) {
            $this->rollBackTransaction();
            return implode('; ', array_map(fn (Throwable $error) => $error->getMessage(), $e->getErrorBag()));
        } catch (ForbiddenException|WfoEmployeeLockedException $e) {
            $this->rollBackTransaction();
            return $e->getMessage();
        } catch (Throwable $e) {
            $this->rollBackTransaction();
            if ($dryRun) {
                throw $e;
            }
            // Finish the upload: the row is reported as failed and can be uploaded again
            $this->getLogger()->warning('WFO schedule upload row failed', [
                'empNumber' => $empNumber,
                'error' => $e->getMessage(),
            ]);
            return "Couldn't save this row: try again";
        } finally {
            // Entities of a rolled-back row must not be seen by the next one
            $this->getEntityManager()->clear();
        }
    }

    /**
     * @param string[] $employeeIds
     * @return array<string, Employee> current (not past) employees by Employee Id
     */
    private function getEmployees(array $employeeIds): array
    {
        $employees = [];
        foreach ($this->getWfoEmployeeSetupDao()->getCurrentEmployeesByEmployeeIds($employeeIds) as $employee) {
            $employees[$employee->getEmployeeId()] = $employee;
        }
        return $employees;
    }

    /**
     * @param array<int, array{status: string, replacedOn: string|null}> $statuses by upload id
     * @param array<int, array{empNumber: int|null, name: string}> $users by user id
     * @return array{upload: WfoScheduleUpload, status: string, replacedOn: string|null, uploadedBy: array}
     */
    private function getItem(WfoScheduleUpload $upload, array $statuses, array $users): array
    {
        $userId = $upload->getCreatedBy()?->getId();
        return [
            'upload' => $upload,
            'status' => $statuses[$upload->getId()]['status'],
            'replacedOn' => $statuses[$upload->getId()]['replacedOn'],
            'uploadedBy' => $users[$userId] ?? ['empNumber' => null, 'name' => ''],
        ];
    }

    /**
     * @param WfoScheduleUpload[] $uploads
     * @return int[] (the proxy's id needs no query)
     */
    private function creatorIds(array $uploads): array
    {
        $ids = [];
        foreach ($uploads as $upload) {
            $id = $upload->getCreatedBy()?->getId();
            $id === null || $ids[$id] = $id;
        }
        return array_values($ids);
    }

    /**
     * The root sub-unit means all sub-units, including employees that have none
     * @param array{location: Location, subunit: Subunit} $scope
     */
    private function scopeFilters(array $scope): array
    {
        return [
            'locationIds' => [$scope['location']->getId()],
            'subunitIds' => [$scope['subunit']->getId()],
            'withoutSubunit' => $scope['subunit']->getLevel() === 0,
        ];
    }

    private function scopeName(?Location $location, ?Subunit $subunit): string
    {
        return ($location?->getName() ?? self::DELETED) . self::SCOPE_SEPARATOR . ($subunit?->getName() ?? self::DELETED);
    }

    private function getUserReference(): ?User
    {
        $userId = $this->getAuthUser()->getUserId();
        return $userId === null ? null : $this->getReference(User::class, $userId);
    }

    private function invalidParam(string $key, string $message): InvalidParamException
    {
        return new InvalidParamException([$key => new InvalidArgumentException($message)]);
    }
}
