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
use OrangeHRM\Core\Traits\LoggerTrait;
use OrangeHRM\Core\Traits\ORM\EntityManagerHelperTrait;
use OrangeHRM\Entity\Employee;
use OrangeHRM\Wfo\Dao\WfoEmployeeSetupDao;
use OrangeHRM\Wfo\Exception\WfoEmployeeLockedException;
use OrangeHRM\Wfo\Traits\Service\EvaluateAfterWriteTrait;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as XlsxWriter;
use Throwable;

/**
 * Fork patch (WFO)
 *
 * Client postings by file: check() reads and checks every row and keeps the rows in the cache for an hour, for the
 * uploader only; save() checks them again against the data as it is then and saves every valid row (an overlapped
 * existing posting is trimmed, see ClientPostingService::planOverwrites()). Each row is saved on its own, under the
 * employee lock; the affected employees are evaluated once at the end.
 */
class PostingUploadService
{
    use AuthUserTrait;
    use CacheTrait;
    use EntityManagerHelperTrait;
    use EvaluateAfterWriteTrait;
    use LoggerTrait;

    public const STATUS_OK = 'OK';
    public const STATUS_WARNING = 'WARNING';
    public const STATUS_ERROR = 'ERROR';
    public const SAVE_FAILED_MESSAGE = "Couldn't save this row: try again";
    public const NOT_ATTEMPTED_MESSAGE = 'Not saved after an earlier row failed: save again';
    private const CACHE_PREFIX = 'wfo_posting_upload_';
    private const CACHE_SECONDS = 3600;
    private const TEMPLATE_HEADERS = ['Employee Id', 'Name', 'Client', 'From', 'To', 'Note'];

    private ?PostingUploadReader $reader = null;
    private ?ClientPostingService $clientPostingService = null;
    private ?WfoEmployeeSetupDao $wfoEmployeeSetupDao = null;

    public function getReader(): PostingUploadReader
    {
        return $this->reader ??= new PostingUploadReader();
    }

    public function getClientPostingService(): ClientPostingService
    {
        return $this->clientPostingService ??= new ClientPostingService();
    }

    public function getWfoEmployeeSetupDao(): WfoEmployeeSetupDao
    {
        return $this->wfoEmployeeSetupDao ??= new WfoEmployeeSetupDao();
    }

    /**
     * @return array{uploadId: ?string, fileName: string, fileError: ?string, counts: array, rows: array[]}
     *     rows: see checkRows(); a file that can't be read gives fileError and no rows
     */
    public function check(string $fileName, string $content): array
    {
        try {
            $rows = $this->getReader()->read($fileName, $content);
        } catch (InvalidParamException $e) {
            return [
                'uploadId' => null,
                'fileName' => $fileName,
                'fileError' => $e->getErrorBag()['file']->getMessage(),
                'counts' => ['total' => 0, 'valid' => 0, 'warnings' => 0, 'errors' => 0],
                'rows' => [],
            ];
        }
        $uploadId = bin2hex(random_bytes(16));
        $item = $this->getCache()->getItem(self::CACHE_PREFIX . $uploadId);
        $item->set(['userId' => $this->getAuthUser()->getUserId(), 'fileName' => $fileName, 'rows' => $rows]);
        $item->expiresAfter(self::CACHE_SECONDS);
        $this->getCache()->save($item);
        $checked = $this->checkRows($rows);
        return [
            'uploadId' => $uploadId,
            'fileName' => $fileName,
            'fileError' => null,
            'counts' => $this->countRows($checked),
            'rows' => $this->withoutInternals($checked),
        ];
    }

    /**
     * @return array{counts: array{total: int, saved: int, failed: int}, rows: array[], retry: bool} rows: each as
     *     checked, with saved (bool); a row that failed while saving is an ERROR with the reason. retry: a database
     *     failure stopped the run; the rows not saved can be saved again with the same uploadId
     * @throws RecordNotFoundException when the upload is unknown, expired, used or someone else's
     * @throws InvalidParamException when rows have errors and saveValidRows is false
     */
    public function save(string $uploadId, bool $saveValidRows): array
    {
        $key = self::CACHE_PREFIX . $uploadId;
        $item = $this->getCache()->getItem($key);
        $cached = $item->isHit() ? $item->get() : null;
        if (!is_array($cached) || $cached['userId'] !== $this->getAuthUser()->getUserId()) {
            throw new RecordNotFoundException('The upload has expired: upload the file again');
        }
        $checked = $this->checkRows($cached['rows']);
        if (!$saveValidRows && array_filter($checked, fn (array $row) => $row['errors'] !== []) !== []) {
            throw new InvalidParamException([
                'saveValidRows' => new InvalidArgumentException('Some rows have errors'),
            ]);
        }
        $this->getCache()->deleteItem($key);

        $service = $this->getClientPostingService();
        $changed = [];
        $stopped = false;
        foreach ($checked as &$row) {
            $row['saved'] = false;
            if ($row['errors'] !== []) {
                continue;
            }
            if ($stopped) {
                $this->failRow($row, self::NOT_ATTEMPTED_MESSAGE);
                continue;
            }
            try {
                $row['overwrites'] = $service->saveUploadedPosting(
                    $row['empNumber'],
                    $row['fromDate'],
                    $row['toDate'],
                    $row['clientName'],
                    $row['note']
                );
                $row['saved'] = true;
                $changed[$row['empNumber']] = $row['empNumber'];
            } catch (InvalidParamException $e) {
                $this->failRow($row, ...array_values(array_map(
                    fn (InvalidArgumentException $error) => $error->getMessage(),
                    $e->getErrorBag()
                )));
            } catch (ForbiddenException | WfoEmployeeLockedException $e) {
                $this->failRow($row, $e->getMessage());
            } catch (Throwable $e) {
                $this->getLogger()->error('WFO posting upload: ' . $e->getMessage());
                $this->failRow($row, self::SAVE_FAILED_MESSAGE);
                // A failed flush closes the EntityManager, and after any unexpected error the entities in memory
                // may not match the database: stop, and let the rest be saved again
                $stopped = true;
                if ($this->isEntityManagerOpen()) {
                    $this->getEntityManager()->clear();
                }
            }
        }
        unset($row);
        $this->evaluateSaved(array_values($changed));
        if ($stopped) {
            // The rows not saved can be saved again with the same uploadId (checked again then)
            $item = $this->getCache()->getItem($key);
            $item->set([
                'userId' => $cached['userId'],
                'fileName' => $cached['fileName'],
                'rows' => array_filter(
                    $cached['rows'],
                    fn (int $line) => !in_array($line, array_column(array_filter($checked, fn ($row) => $row['saved']), 'line'), true),
                    ARRAY_FILTER_USE_KEY
                ),
            ]);
            $item->expiresAfter(self::CACHE_SECONDS);
            $this->getCache()->save($item);
        }
        $saved = count(array_filter($checked, fn (array $row) => $row['saved']));
        return [
            'counts' => ['total' => count($checked), 'saved' => $saved, 'failed' => count($checked) - $saved],
            'rows' => $this->withoutInternals($checked),
            'retry' => $stopped,
        ];
    }

    /**
     * Evaluates the employees whose postings changed. When the EntityManager was closed by a failed flush this
     * can't run: the nightly evaluation catches them up.
     * @param int[] $empNumbers
     */
    public function evaluateSaved(array $empNumbers): void
    {
        if ($empNumbers === []) {
            return;
        }
        if (!$this->isEntityManagerOpen()) {
            $this->getLogger()->warning(
                'WFO posting upload: not evaluated (the nightly run will): ' . implode(', ', $empNumbers)
            );
            return;
        }
        $this->evaluateAfterWrite($empNumbers);
    }

    public function isEntityManagerOpen(): bool
    {
        return $this->getEntityManager()->isOpen();
    }

    private function failRow(array &$row, string ...$messages): void
    {
        $row['errors'] = $messages;
        $row['overwrites'] = [];
        $row['status'] = self::STATUS_ERROR;
    }

    /**
     * The upload template: the columns, as text, and a second sheet listing the current employees to look up Ids
     */
    public function getTemplate(): string
    {
        WfoLibraries::load();
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Postings');
        $sheet->getStyle('A1:F' . (ScheduleUploadReader::MAX_ROWS + 1))->getNumberFormat()
            ->setFormatCode(NumberFormat::FORMAT_TEXT);
        foreach (self::TEMPLATE_HEADERS as $index => $header) {
            $column = chr(ord('A') + $index);
            $sheet->setCellValueExplicit("{$column}1", $header, DataType::TYPE_STRING);
            $sheet->getColumnDimension($column)->setWidth($header === 'Note' ? 30 : 18);
        }
        $sheet->getStyle('A1:F1')->getFont()->setBold(true);
        $sheet->freezePane('A2');
        $sheet->getComment('D1')->getText()->createText('yyyy-mm-dd or dd-mm-yyyy');
        $sheet->getComment('E1')->getText()->createText('yyyy-mm-dd or dd-mm-yyyy; required');

        $employees = $spreadsheet->createSheet();
        $employees->setTitle('Employees');
        foreach (['Employee Id', 'Name', 'Sub-unit', 'Job title'] as $index => $header) {
            $employees->setCellValueExplicit(chr(ord('A') + $index) . '1', $header, DataType::TYPE_STRING);
        }
        $employees->getStyle('A1:D1')->getFont()->setBold(true);
        $row = 1;
        foreach ($this->getWfoEmployeeSetupDao()->getScheduleEmployeeRows(null) as $employee) {
            $row++;
            $cells = [
                $employee['employeeId'] ?? '',
                trim($employee['firstName'] . ' ' . $employee['lastName']),
                $employee['subunit'] ?? '',
                $employee['jobTitle'] ?? '',
            ];
            foreach ($cells as $index => $value) {
                $employees->setCellValueExplicit(chr(ord('A') + $index) . $row, $value, DataType::TYPE_STRING);
            }
        }
        foreach (['A', 'B', 'C', 'D'] as $column) {
            $employees->getColumnDimension($column)->setWidth(24);
        }
        $spreadsheet->setActiveSheetIndex(0);

        $stream = fopen('php://temp', 'r+');
        (new XlsxWriter($spreadsheet))->save($stream);
        rewind($stream);
        $content = stream_get_contents($stream);
        fclose($stream);
        return $content;
    }

    /**
     * @param array<int, array<string, string>> $rows as read, by line
     * @return array{line: int, employeeId: string, empNumber: ?int, name: ?string, clientName: string,
     *     fromDate: string, toDate: string, note: ?string, errors: string[], overwrites: array[], status: string}[]
     */
    private function checkRows(array $rows): array
    {
        $reader = $this->getReader();
        $employees = [];
        $ambiguous = [];
        foreach ($this->getWfoEmployeeSetupDao()->getCurrentEmployeesByEmployeeIds(
            array_column($rows, PostingUploadReader::COLUMN_EMPLOYEE_ID)
        ) as $employee) {
            $key = strtolower((string)$employee->getEmployeeId());
            if (isset($employees[$key])) {
                $ambiguous[$key] = true;
            }
            $employees[$key] = $employee;
        }
        $postings = [];
        foreach ($this->getWfoEmployeeSetupDao()->getPostingsOf(array_map(
            fn (Employee $employee) => $employee->getEmpNumber(),
            array_values($employees)
        )) as $posting) {
            $postings[$posting->getEmployee()->getEmpNumber()][] = $posting;
        }
        $ownEmpNumber = $this->getAuthUser()->getEmpNumber();

        $checked = [];
        foreach ($rows as $line => $row) {
            $errors = [];
            $key = strtolower($row[PostingUploadReader::COLUMN_EMPLOYEE_ID]);
            $employee = isset($ambiguous[$key]) ? null : $employees[$key] ?? null;
            if ($row[PostingUploadReader::COLUMN_EMPLOYEE_ID] === '') {
                $errors[] = 'Employee Id is required';
            } elseif (isset($ambiguous[$key])) {
                $errors[] = 'This Employee Id matches more than one employee';
            } elseif ($employee === null) {
                $errors[] = 'No current employee with this Employee Id';
            } elseif ($employee->getEmpNumber() === $ownEmpNumber) {
                $errors[] = AssignmentService::SELF_CHANGE_MESSAGE;
            }
            $client = $row[PostingUploadReader::COLUMN_CLIENT];
            if ($client === '' || mb_strlen($client) > ClientPostingService::CLIENT_NAME_MAX_LENGTH) {
                $errors[] = 'The client name is required (at most 100 characters)';
            }
            $from = $reader->parseDate($row[PostingUploadReader::COLUMN_FROM]);
            $to = $reader->parseDate($row[PostingUploadReader::COLUMN_TO]);
            if ($from === null) {
                $errors[] = 'From must be a date from 2000 to 2100 (yyyy-mm-dd or dd-mm-yyyy)';
            }
            if ($to === null) {
                $errors[] = 'To must be a date from 2000 to 2100 (yyyy-mm-dd or dd-mm-yyyy)';
            }
            if ($from !== null && $to !== null && $to < $from) {
                $errors[] = 'The to date can not be before the from date';
            }
            $note = $row[PostingUploadReader::COLUMN_NOTE];
            if (mb_strlen($note) > ClientPostingService::NOTE_MAX_LENGTH) {
                $errors[] = 'The note can have at most 255 characters';
            }
            // The postings table can't store characters outside the Basic Multilingual Plane (emoji)
            if (preg_match('/[\x{10000}-\x{10FFFF}]/u', $client . $note) === 1) {
                $errors[] = 'Client and Note can not contain emoji';
            }
            $checked[] = [
                'line' => $line,
                'employeeId' => $row[PostingUploadReader::COLUMN_EMPLOYEE_ID],
                'empNumber' => $employee?->getEmpNumber(),
                'name' => $employee === null ? null : trim($employee->getFirstName() . ' ' . $employee->getLastName()),
                'clientName' => $client,
                'fromDate' => $from ?? $row[PostingUploadReader::COLUMN_FROM],
                'toDate' => $to ?? $row[PostingUploadReader::COLUMN_TO],
                'note' => $note === '' ? null : $note,
                'errors' => $errors,
                'overwrites' => [],
                'dated' => $from !== null && $to !== null && $to >= $from,
            ];
        }

        // Two rows of one employee must not overlap (touching is fine)
        foreach ($checked as $i => $a) {
            foreach ($checked as $j => $b) {
                if ($i === $j || !$a['dated'] || !$b['dated'] || $a['empNumber'] === null
                    || $a['empNumber'] !== $b['empNumber']) {
                    continue;
                }
                if ($a['fromDate'] <= $b['toDate'] && $b['fromDate'] <= $a['toDate']) {
                    $checked[$i]['errors'][] = 'Overlaps line ' . $b['line'] . ' of this file';
                }
            }
        }

        $service = $this->getClientPostingService();
        foreach ($checked as &$row) {
            if ($row['errors'] === []) {
                $row['overwrites'] = array_map(
                    fn (array $step) => [
                        'clientName' => $step['posting']->getClientName(),
                        'fromDate' => $step['posting']->getFromDate()->format('Y-m-d'),
                        'toDate' => $step['posting']->getToDate()?->format('Y-m-d'),
                        'action' => $step['action'],
                        'endDate' => $step['endDate'],
                        'startDate' => $step['startDate'],
                    ],
                    $service->planOverwrites($postings[$row['empNumber']] ?? [], $row['fromDate'], $row['toDate'])
                );
            }
            $row['status'] = $row['errors'] !== []
                ? self::STATUS_ERROR
                : ($row['overwrites'] !== [] ? self::STATUS_WARNING : self::STATUS_OK);
        }
        unset($row);
        return $checked;
    }

    private function countRows(array $checked): array
    {
        $statuses = array_count_values(array_column($checked, 'status'));
        return [
            'total' => count($checked),
            'valid' => ($statuses[self::STATUS_OK] ?? 0) + ($statuses[self::STATUS_WARNING] ?? 0),
            'warnings' => $statuses[self::STATUS_WARNING] ?? 0,
            'errors' => $statuses[self::STATUS_ERROR] ?? 0,
        ];
    }

    private function withoutInternals(array $rows): array
    {
        return array_map(function (array $row) {
            unset($row['dated']);
            return $row;
        }, $rows);
    }
}
