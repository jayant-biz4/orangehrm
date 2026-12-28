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

namespace OrangeHRM\Attendance\Dao;

use DateTime;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use OrangeHRM\Core\Dao\BaseDao;

/**
 * Fork patch (attendance sources): reads and writes ohrm_attendance_record_source. Only AttendanceService writes
 * through it (one write path). See docs/fork-attendance-sources.md
 */
class AttendanceRecordSourceDao extends BaseDao
{
    public const UNKNOWN = 'unknown';

    /**
     * Creates the record's row or changes the given columns only. A new row's punch in is $unknownSourceId when no
     * punch-in source is given (e.g. a record inserted outside OrangeHRM, punched out on the web).
     */
    public function apply(
        int $recordId,
        ?int $inSourceId,
        ?int $outSourceId,
        ?int $inClientId,
        ?int $outClientId,
        bool $inEdited,
        bool $outEdited,
        int $unknownSourceId
    ): void {
        $updates = [];
        if ($inSourceId !== null) {
            $updates[] = 'punch_in_source_id = VALUES(punch_in_source_id)';
            $updates[] = 'punch_in_client_id = VALUES(punch_in_client_id)';
        }
        if ($outSourceId !== null) {
            $updates[] = 'punch_out_source_id = VALUES(punch_out_source_id)';
            $updates[] = 'punch_out_client_id = VALUES(punch_out_client_id)';
        }
        if ($inEdited) {
            $updates[] = 'punch_in_edited_at = VALUES(punch_in_edited_at)';
        }
        if ($outEdited) {
            $updates[] = 'punch_out_edited_at = VALUES(punch_out_edited_at)';
        }
        if ($updates === []) {
            return;
        }

        $this->getConnection()->executeStatement(
            'INSERT INTO ohrm_attendance_record_source (attendance_record_id, punch_in_source_id,
                punch_out_source_id, punch_in_client_id, punch_out_client_id, punch_in_edited_at, punch_out_edited_at)
             VALUES (:recordId, :inSourceId, :outSourceId, :inClientId, :outClientId, '
            . ($inEdited ? 'UTC_TIMESTAMP()' : 'NULL') . ', ' . ($outEdited ? 'UTC_TIMESTAMP()' : 'NULL') . ')
             ON DUPLICATE KEY UPDATE ' . implode(', ', $updates),
            [
                'recordId' => $recordId,
                'inSourceId' => $inSourceId ?? $unknownSourceId,
                'outSourceId' => $outSourceId,
                'inClientId' => $inSourceId !== null ? $inClientId : null,
                'outClientId' => $outSourceId !== null ? $outClientId : null,
            ]
        );
    }

    /**
     * Employees with a record whose punch in or punch out came from one of the sources, whatever the
     * sources' module status
     * @param string[] $sourceKeys
     * @return int[]
     */
    public function getEmpNumbersWithSources(array $sourceKeys): array
    {
        if ($sourceKeys === []) {
            return [];
        }
        $sourceIds = $this->getConnection()->fetchFirstColumn(
            'SELECT id FROM ohrm_attendance_source WHERE source_key IN (:keys)',
            ['keys' => array_values($sourceKeys)],
            ['keys' => Connection::PARAM_STR_ARRAY]
        );
        if ($sourceIds === []) {
            return [];
        }
        $empNumbers = $this->getConnection()->fetchFirstColumn(
            'SELECT DISTINCT record.employee_id
             FROM ohrm_attendance_record_source recordSource
             JOIN ohrm_attendance_record record ON record.id = recordSource.attendance_record_id
             WHERE recordSource.punch_in_source_id IN (:ids) OR recordSource.punch_out_source_id IN (:ids)',
            ['ids' => array_map('intval', $sourceIds)],
            ['ids' => Connection::PARAM_INT_ARRAY]
        );
        return array_map('intval', $empNumbers);
    }

    /**
     * No row: both punches `unknown`. A punch-out without a source: `unknown`. No punch-out: null.
     * @param int[] $recordIds
     * @return array<int, array{punchIn: string, punchOut: string|null}>
     */
    public function getSourceKeys(array $recordIds): array
    {
        if ($recordIds === []) {
            return [];
        }
        $rows = $this->getConnection()->fetchAllAssociative(
            'SELECT record.id, record.punch_out_utc_time, inSource.source_key AS in_key, outSource.source_key AS out_key
             FROM ohrm_attendance_record record
             LEFT JOIN ohrm_attendance_record_source recordSource ON recordSource.attendance_record_id = record.id
             LEFT JOIN ohrm_attendance_source inSource ON inSource.id = recordSource.punch_in_source_id
             LEFT JOIN ohrm_attendance_source outSource ON outSource.id = recordSource.punch_out_source_id
             WHERE record.id IN (:ids)',
            ['ids' => array_map('intval', $recordIds)],
            ['ids' => Connection::PARAM_INT_ARRAY]
        );
        $keys = [];
        foreach ($rows as $row) {
            $keys[(int)$row['id']] = [
                'punchIn' => $row['in_key'] ?? self::UNKNOWN,
                'punchOut' => $row['punch_out_utc_time'] === null ? null : ($row['out_key'] ?? self::UNKNOWN),
            ];
        }
        return $keys;
    }

    /**
     * @param int[] $recordIds
     * @return array<int, array{punchIn: DateTime|null, punchOut: DateTime|null}> UTC; records with a row only
     */
    public function getEditedAt(array $recordIds): array
    {
        if ($recordIds === []) {
            return [];
        }
        $rows = $this->getConnection()->fetchAllAssociative(
            'SELECT attendance_record_id, punch_in_edited_at, punch_out_edited_at
             FROM ohrm_attendance_record_source WHERE attendance_record_id IN (:ids)',
            ['ids' => array_map('intval', $recordIds)],
            ['ids' => Connection::PARAM_INT_ARRAY]
        );
        $utc = new DateTimeZone('UTC');
        $editedAt = [];
        foreach ($rows as $row) {
            $editedAt[(int)$row['attendance_record_id']] = [
                'punchIn' => $row['punch_in_edited_at'] === null ? null : new DateTime($row['punch_in_edited_at'], $utc),
                'punchOut' => $row['punch_out_edited_at'] === null ? null : new DateTime($row['punch_out_edited_at'], $utc),
            ];
        }
        return $editedAt;
    }

    private function getConnection(): Connection
    {
        return $this->getEntityManager()->getConnection();
    }
}
