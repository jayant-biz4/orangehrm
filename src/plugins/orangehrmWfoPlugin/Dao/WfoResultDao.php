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

namespace OrangeHRM\Wfo\Dao;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use OrangeHRM\Core\Dao\BaseDao;
use OrangeHRM\Entity\WfoDayResult;

/**
 * Fork patch (WFO): the stored evaluation results (ohrm_wfo_day_result, ohrm_wfo_period_result), through DBAL
 * for speed. Dates are 'Y-m-d' strings.
 */
class WfoResultDao extends BaseDao
{
    public const DAY_TABLE = 'ohrm_wfo_day_result';
    public const PERIOD_TABLE = 'ohrm_wfo_period_result';
    public const REMINDER_TABLE = 'ohrm_wfo_reminder';
    public const INSERT_CHUNK = 500;

    /**
     * @return int[] employees with any assignment or any stored result, ascending
     */
    public function getEmpNumbersToEvaluate(): array
    {
        return array_map('intval', $this->getConnection()->fetchFirstColumn(
            'SELECT emp_number FROM ohrm_wfo_assignment
            UNION SELECT emp_number FROM ' . self::DAY_TABLE . '
            UNION SELECT emp_number FROM ' . self::PERIOD_TABLE . '
            ORDER BY emp_number'
        ));
    }

    /**
     * @return string|null UTC 'Y-m-d H:i:s' of the employee's latest stored row, null when none
     */
    public function getLastEvaluatedAt(int $empNumber): ?string
    {
        $last = $this->getConnection()->fetchOne(
            'SELECT MAX(evaluated_at) FROM (
                SELECT evaluated_at FROM ' . self::DAY_TABLE . ' WHERE emp_number = :emp
                UNION ALL SELECT evaluated_at FROM ' . self::PERIOD_TABLE . ' WHERE emp_number = :emp
            ) evaluations',
            ['emp' => $empNumber]
        );
        return $last === null || $last === false ? null : (string)$last;
    }

    /**
     * Snapshots of the employee's stored final rows (plan ruling 10)
     * @return array{days: array<string, array>, periods: array<string, array>} by date / period start, each
     *     ['location_id' => ?int, 'subunit_id' => ?int, 'job_title_id' => ?int]
     */
    public function getFinalSnapshots(int $empNumber): array
    {
        return [
            'days' => $this->getSnapshots(self::DAY_TABLE, 'date', $empNumber),
            'periods' => $this->getSnapshots(self::PERIOD_TABLE, 'period_start', $empNumber),
        ];
    }

    private function getSnapshots(string $table, string $keyColumn, int $empNumber): array
    {
        $rows = $this->getConnection()->fetchAllAssociative(
            "SELECT $keyColumn AS k, location_id, subunit_id, job_title_id FROM $table
            WHERE emp_number = ? AND is_final = 1",
            [$empNumber]
        );
        $snapshots = [];
        foreach ($rows as $row) {
            $snapshots[$row['k']] = [
                'location_id' => $row['location_id'] === null ? null : (int)$row['location_id'],
                'subunit_id' => $row['subunit_id'] === null ? null : (int)$row['subunit_id'],
                'job_title_id' => $row['job_title_id'] === null ? null : (int)$row['job_title_id'],
            ];
        }
        return $snapshots;
    }

    /**
     * Deletes the employee's rows and inserts these, in multi-row INSERTs of at most INSERT_CHUNK rows.
     * The caller holds the employee lock and the transaction.
     * @param list<array<string, mixed>> $dayRows column => value, the same columns in every row
     * @param list<array<string, mixed>> $periodRows
     */
    public function replaceResults(int $empNumber, array $dayRows, array $periodRows): void
    {
        $connection = $this->getConnection();
        $connection->delete(self::DAY_TABLE, ['emp_number' => $empNumber]);
        $connection->delete(self::PERIOD_TABLE, ['emp_number' => $empNumber]);
        $this->insertRows(self::DAY_TABLE, $dayRows);
        $this->insertRows(self::PERIOD_TABLE, $periodRows);
    }

    /**
     * @param list<array<string, mixed>> $rows
     */
    private function insertRows(string $table, array $rows): void
    {
        if ($rows === []) {
            return;
        }
        $columns = array_keys($rows[0]);
        $placeholders = '(' . implode(', ', array_fill(0, count($columns), '?')) . ')';
        foreach (array_chunk($rows, self::INSERT_CHUNK) as $chunk) {
            $params = [];
            foreach ($chunk as $row) {
                foreach ($columns as $column) {
                    $value = $row[$column];
                    $params[] = is_bool($value) ? (int)$value : $value;
                }
            }
            $this->getConnection()->executeStatement(
                "INSERT INTO $table (" . implode(', ', $columns) . ') VALUES '
                . implode(', ', array_fill(0, count($chunk), $placeholders)),
                $params
            );
        }
    }

    /**
     * Final MISSED_OPEN days whose make-up window ends between $from and $to (inclusive) and that have no reminder
     * yet (FR-10.3), of employees not terminated
     * @return array<int, array{emp_number: int, date: string, window_end: string}> by employee, then date
     */
    public function getMissesDueForReminder(string $from, string $to): array
    {
        $rows = $this->getConnection()->fetchAllAssociative(
            'SELECT day.emp_number, day.date, day.window_end FROM ' . self::DAY_TABLE . ' day
            INNER JOIN hs_hr_employee employee
                ON employee.emp_number = day.emp_number AND employee.termination_id IS NULL
            LEFT JOIN ' . self::REMINDER_TABLE . ' reminder
                ON reminder.emp_number = day.emp_number AND reminder.miss_date = day.date
            WHERE day.status = :status AND day.is_final = 1 AND day.window_end BETWEEN :from AND :to
                AND reminder.id IS NULL
            ORDER BY day.emp_number, day.date',
            ['status' => WfoDayResult::STATUS_MISSED_OPEN, 'from' => $from, 'to' => $to]
        );
        return array_map(fn (array $row) => ['emp_number' => (int)$row['emp_number']] + $row, $rows);
    }

    /**
     * Records the reminder of the miss; false when one was already recorded (unique on employee and miss date)
     */
    public function addReminder(int $empNumber, string $missDate, string $sentAtUtc): bool
    {
        try {
            $this->getConnection()->insert(self::REMINDER_TABLE, [
                'emp_number' => $empNumber,
                'miss_date' => $missDate,
                'sent_at' => $sentAtUtc,
            ]);
            return true;
        } catch (UniqueConstraintViolationException $e) {
            return false;
        }
    }

    private function getConnection(): Connection
    {
        return $this->getEntityManager()->getConnection();
    }
}
