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

use InvalidArgumentException;
use OrangeHRM\Core\Api\V2\Exception\ForbiddenException;
use OrangeHRM\Core\Api\V2\Exception\InvalidParamException;
use OrangeHRM\Core\Api\V2\Exception\RecordNotFoundException;
use OrangeHRM\Core\Traits\Auth\AuthUserTrait;
use OrangeHRM\Core\Traits\CacheTrait;
use OrangeHRM\Core\Traits\ORM\EntityManagerHelperTrait;
use OrangeHRM\Entity\Employee;
use OrangeHRM\Entity\WfoPolicy;
use OrangeHRM\Wfo\Exception\WfoEmployeeLockedException;
use OrangeHRM\Wfo\Traits\Service\AssignmentServiceTrait;
use OrangeHRM\Wfo\Traits\Service\ClientPostingServiceTrait;
use OrangeHRM\Wfo\Traits\Service\EvaluateAfterWriteTrait;
use OrangeHRM\Wfo\Traits\Service\PolicyServiceTrait;
use OrangeHRM\Wfo\Traits\Service\ScheduleServiceTrait;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as XlsxWriter;
use Throwable;

/**
 * Fork patch (WFO)
 * Schedule spreadsheet upload (FR-3.4). Each row is checked by running it through the same service methods as a
 * single save, inside a transaction that is rolled back, so the rules can't drift. The checked file waits in the
 * cache for an hour; saving checks every row again and saves each valid row in its own transaction.
 */
class ScheduleUploadService
{
    use AuthUserTrait;
    use CacheTrait;
    use EntityManagerHelperTrait;
    use EvaluateAfterWriteTrait;
    use AssignmentServiceTrait;
    use ScheduleServiceTrait;
    use ClientPostingServiceTrait;
    use PolicyServiceTrait;

    public const HISTORY_ENTITY = 'schedule_upload';
    public const HISTORY_ACTION = 'UPLOAD';
    public const EXEMPT = 'exempt';
    private const CACHE_PREFIX = 'wfo_schedule_upload_';
    private const CACHE_SECONDS = 3600;

    private ?ScheduleUploadReader $reader = null;
    private ?WfoHistoryService $wfoHistoryService = null;

    public function getReader(): ScheduleUploadReader
    {
        return $this->reader ??= new ScheduleUploadReader();
    }

    public function getWfoHistoryService(): WfoHistoryService
    {
        return $this->wfoHistoryService ??= new WfoHistoryService();
    }

    /**
     * The upload template: the columns, with a Policy dropdown of the active policies and Exempt
     * @return string .xlsx content
     */
    public function getTemplate(): string
    {
        WfoLibraries::load();
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Schedules');
        $lastColumn = Coordinate::stringFromColumnIndex(count(ScheduleUploadReader::HEADERS));
        $lastRow = ScheduleUploadReader::MAX_ROWS + 1;
        // Text, so Excel keeps Employee Ids and dates as typed
        $sheet->getStyle("A1:$lastColumn$lastRow")->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_TEXT);
        foreach (array_keys(ScheduleUploadReader::HEADERS) as $index => $header) {
            $column = Coordinate::stringFromColumnIndex($index + 1);
            $sheet->setCellValueExplicit("{$column}1", $header, DataType::TYPE_STRING);
            $sheet->getColumnDimension($column)->setWidth(18);
        }
        $sheet->getStyle("A1:{$lastColumn}1")->getFont()->setBold(true);
        $sheet->freezePane('A2');

        $policies = $spreadsheet->createSheet()->setTitle('Policies');
        $policies->setCellValueExplicit('A1', 'Policy', DataType::TYPE_STRING);
        $names = array_map(
            fn (WfoPolicy $policy) => $policy->getName(),
            $this->getPolicyService()->getWfoPolicyDao()->getPolicies(true)
        );
        $names[] = 'Exempt';
        foreach ($names as $i => $name) {
            // Explicit strings: a name is never read as a formula
            $policies->setCellValueExplicit('A' . ($i + 2), $name, DataType::TYPE_STRING);
        }
        $policies->getColumnDimension('A')->setWidth(30);
        $policyColumn = Coordinate::stringFromColumnIndex(
            array_search(ScheduleUploadReader::COLUMN_POLICY, array_values(ScheduleUploadReader::HEADERS)) + 1
        );
        $validation = $sheet->getCell("{$policyColumn}2")->getDataValidation();
        $validation->setType(DataValidation::TYPE_LIST);
        $validation->setAllowBlank(true);
        $validation->setShowDropDown(true);
        $validation->setShowErrorMessage(true);
        $validation->setError('Choose a policy from the list, or leave it blank');
        $validation->setFormula1('Policies!$A$2:$A$' . (count($names) + 1));
        $validation->setSqref("{$policyColumn}2:$policyColumn$lastRow");
        $spreadsheet->setActiveSheetIndex(0);

        $stream = fopen('php://temp', 'r+');
        (new XlsxWriter($spreadsheet))->save($stream);
        rewind($stream);
        $content = stream_get_contents($stream);
        fclose($stream);
        return $content;
    }

    /**
     * Checks the file and keeps it for save()
     * @return array{uploadId: string|null, fileName: string, fileError: string|null, rows: array<int, array>}
     *     fileError (and no uploadId) when the file can't be read
     */
    public function upload(string $fileName, string $content): array
    {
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
        $item->set(['userId' => $this->getAuthUser()->getUserId(), 'fileName' => $fileName, 'rows' => $rows]);
        $item->expiresAfter(self::CACHE_SECONDS);
        $this->getCache()->save($item);
        return [
            'uploadId' => $uploadId,
            'fileName' => $fileName,
            'fileError' => null,
            'rows' => $this->checkRows($rows, true),
        ];
    }

    /**
     * Checks every row again and saves the valid ones. With rows in error, saves only when $saveValidRows. The
     * employees of the saved rows are then evaluated once (the check before it evaluates nobody).
     * @return array{fileName: string, rows: array<int, array>}
     * @throws RecordNotFoundException when the upload expired or is another user's
     * @throws InvalidParamException when rows have errors and $saveValidRows is false
     */
    public function save(string $uploadId, bool $saveValidRows): array
    {
        $key = self::CACHE_PREFIX . $uploadId;
        $item = $this->getCache()->getItem($key);
        $upload = $item->isHit() ? $item->get() : null;
        if (!is_array($upload) || $upload['userId'] !== $this->getAuthUser()->getUserId()) {
            throw new RecordNotFoundException('The upload has expired: upload the file again');
        }
        $checked = $this->checkRows($upload['rows'], true);
        $hasErrors = array_filter($checked, fn (array $row) => $row['errors'] !== []) !== [];
        if ($hasErrors && !$saveValidRows) {
            throw new InvalidParamException([
                'saveValidRows' => new InvalidArgumentException('Some rows have errors'),
            ]);
        }
        $results = $this->checkRows($upload['rows'], false);
        $this->getCache()->deleteItem($key);

        $saved = count(array_filter($results, fn (array $row) => $row['saved']));
        $this->getWfoHistoryService()->record(self::HISTORY_ENTITY, 0, null, self::HISTORY_ACTION, null, [
            'fileName' => $upload['fileName'],
            'rows' => count($results),
            'saved' => $saved,
            'failed' => count($results) - $saved,
        ]);
        $savedEmployeeIds = array_column(
            array_filter($results, fn (array $row) => $row['saved']),
            ScheduleUploadReader::COLUMN_EMPLOYEE_ID
        );
        $this->evaluateAfterWrite(array_map(
            fn (Employee $employee) => $employee->getEmpNumber(),
            array_values($this->getEmployees($savedEmployeeIds))
        ));
        return ['fileName' => $upload['fileName'], 'rows' => $results];
    }

    /**
     * @param array<int, array<string, string>> $rows by line
     * @return array<int, array> the row's cells plus line, employeeName, errors and saved
     */
    private function checkRows(array $rows, bool $dryRun): array
    {
        $employees = $this->getEmployees(array_column($rows, ScheduleUploadReader::COLUMN_EMPLOYEE_ID));
        $policies = [];
        foreach ($this->getPolicyService()->getWfoPolicyDao()->getPolicies(true) as $policy) {
            $policies[mb_strtolower($policy->getName())] = $policy;
        }

        $results = [];
        foreach ($rows as $line => $row) {
            $employee = $employees[$row[ScheduleUploadReader::COLUMN_EMPLOYEE_ID]] ?? null;
            $errors = [];
            $changes = $this->getChanges($row, $employee, $policies, $errors);
            $saved = false;
            if ($errors === []) {
                $error = $this->runRow($employee->getEmpNumber(), $changes, $dryRun);
                if ($error === null) {
                    $saved = !$dryRun;
                } else {
                    $errors[] = $error;
                }
            }
            $results[] = array_merge($row, [
                'line' => $line,
                'employeeName' => $employee === null ? null : $this->getName($employee),
                'errors' => $errors,
                'saved' => $saved,
            ]);
        }
        return $results;
    }

    /**
     * The row's checks that need no service: what to save, as far as the cells can say
     * @param array<string, WfoPolicy> $policies active ones by lower-case name
     * @param string[] $errors
     * @return array{policy: bool, policyId: int|null, weekdays: string[]|null, effectiveFrom: \DateTime|null,
     *     client: string|null, clientFrom: \DateTime|null, clientTo: \DateTime|null}
     */
    private function getChanges(array $row, ?Employee $employee, array $policies, array &$errors): array
    {
        $reader = $this->getReader();
        $changes = [
            'policy' => false, 'policyId' => null, 'weekdays' => null, 'effectiveFrom' => null,
            'client' => null, 'clientFrom' => null, 'clientTo' => null,
        ];
        if ($row[ScheduleUploadReader::COLUMN_EMPLOYEE_ID] === '') {
            $errors[] = 'Employee Id is required';
        } elseif ($employee === null) {
            $errors[] = 'No current employee has this Employee Id';
        }

        $policyName = $row[ScheduleUploadReader::COLUMN_POLICY];
        if ($policyName !== '') {
            $changes['policy'] = true;
            if (mb_strtolower($policyName) === self::EXEMPT) {
                $changes['policyId'] = null;
            } elseif (isset($policies[mb_strtolower($policyName)])) {
                $changes['policyId'] = $policies[mb_strtolower($policyName)]->getId();
            } else {
                $errors[] = "No active policy is called '$policyName'";
            }
        }
        if ($row[ScheduleUploadReader::COLUMN_WEEKDAYS] !== '') {
            $changes['weekdays'] = $reader->parseWeekdays($row[ScheduleUploadReader::COLUMN_WEEKDAYS]);
            if ($changes['weekdays'] === null) {
                $errors[] = 'Weekdays: use day names such as Tue,Thu';
            }
        }
        if ($changes['policy'] || $row[ScheduleUploadReader::COLUMN_WEEKDAYS] !== '') {
            $changes['effectiveFrom'] = $this->getDate($row, ScheduleUploadReader::COLUMN_EFFECTIVE_FROM, 'Effective from', true, $errors);
        }

        $client = $row[ScheduleUploadReader::COLUMN_CLIENT];
        if ($client !== '') {
            $changes['client'] = $client;
            $changes['clientFrom'] = $this->getDate($row, ScheduleUploadReader::COLUMN_CLIENT_FROM, 'Client from', true, $errors);
            $changes['clientTo'] = $this->getDate($row, ScheduleUploadReader::COLUMN_CLIENT_TO, 'Client to', false, $errors);
        } elseif ($row[ScheduleUploadReader::COLUMN_CLIENT_FROM] !== '' || $row[ScheduleUploadReader::COLUMN_CLIENT_TO] !== '') {
            $errors[] = 'Client dates need a client name';
        }

        if (!$changes['policy'] && $row[ScheduleUploadReader::COLUMN_WEEKDAYS] === '' && $client === '') {
            $errors[] = 'Nothing to save: fill in Policy, Weekdays or Client';
        }
        return $changes;
    }

    /**
     * @param string[] $errors
     */
    private function getDate(array $row, string $column, string $label, bool $required, array &$errors): ?\DateTime
    {
        $text = $row[$column];
        if ($text === '') {
            if ($required) {
                $errors[] = "$label is required";
            }
            return null;
        }
        $date = $this->getReader()->parseDate($text);
        if ($date === null) {
            $errors[] = "$label: use YYYY-MM-DD or DD-MM-YYYY";
        }
        return $date;
    }

    /**
     * Saves the row's policy, then schedule, then client posting, all or nothing
     * @return string|null the reason it can't be saved
     */
    private function runRow(int $empNumber, array $changes, bool $dryRun): ?string
    {
        $this->beginTransaction();
        try {
            if ($changes['policy']) {
                $this->getAssignmentService()->assign($empNumber, $changes['policyId'], $changes['effectiveFrom']);
            }
            if ($changes['weekdays'] !== null) {
                $this->getScheduleService()->save($empNumber, $changes['weekdays'], $changes['effectiveFrom']);
            }
            if ($changes['client'] !== null) {
                $this->getClientPostingService()
                    ->create($empNumber, $changes['clientFrom'], $changes['clientTo'], $changes['client'], null);
            }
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
            throw $e;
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
        foreach ($this->getAssignmentService()->getWfoEmployeeSetupDao()->getCurrentEmployeesByEmployeeIds($employeeIds) as $employee) {
            $employees[$employee->getEmployeeId()] = $employee;
        }
        return $employees;
    }

    private function getName(Employee $employee): string
    {
        return trim($employee->getFirstName() . ' ' . $employee->getLastName());
    }
}
