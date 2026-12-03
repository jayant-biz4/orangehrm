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

namespace OrangeHRM\Installer\Migration\Fork\LeaveAudit;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * Fork patch (leave audit): fills empty audit columns of ohrm_leave. Runs in the migration and
 * hourly (`orangehrm:leave:audit-backfill`), which also covers rows written by direct SQL. Only empty
 * columns are filled; values already set are kept.
 *
 * - created_at / created_by: the earliest comment on the leave or its request (its time and author);
 *   otherwise the request's date_applied (upstream stores the leave's from date there) and the user
 *   account of the leave's employee; otherwise the system user.
 * - updated_at / updated_by: the created values.
 *
 * The system user is the active Admin-role user with the lowest id (normally the one created at
 * install). It also stands for console commands and cron.
 */
class Backfill
{
    private const BATCH_SIZE = 500;

    private Connection $connection;

    /** @var array<int, int|null> emp_number => user id */
    private array $employeeUsers = [];

    public function __construct(Connection $connection)
    {
        $this->connection = $connection;
    }

    public static function findSystemUserId(Connection $connection): ?int
    {
        foreach (['u.`deleted` = 0 AND u.`status` = 1', '1 = 1'] as $condition) {
            $id = $connection->fetchOne(
                "SELECT MIN(u.`id`) FROM `ohrm_user` u
                 JOIN `ohrm_user_role` r ON r.`id` = u.`user_role_id`
                 WHERE r.`name` = 'Admin' AND $condition"
            );
            if ($id !== null && $id !== false) {
                return (int)$id;
            }
        }
        return null;
    }

    /**
     * @return int rows updated
     */
    public function run(): int
    {
        $systemUserId = self::findSystemUserId($this->connection);
        $updated = 0;
        $lastId = 0;
        while (true) {
            $rows = $this->connection->fetchAllAssociative(
                'SELECT l.`id`, l.`leave_request_id`, l.`emp_number`, l.`created_at`, l.`created_by`,
                        l.`updated_at`, l.`updated_by`, r.`date_applied`
                 FROM `ohrm_leave` l
                 JOIN `ohrm_leave_request` r ON r.`id` = l.`leave_request_id`
                 WHERE l.`id` > ? AND (l.`created_at` IS NULL OR l.`created_by` IS NULL
                     OR l.`updated_at` IS NULL OR l.`updated_by` IS NULL)
                 ORDER BY l.`id` LIMIT ' . self::BATCH_SIZE,
                [$lastId]
            );
            if (empty($rows)) {
                return $updated;
            }
            $lastId = (int)end($rows)['id'];
            $comments = $this->getEarliestComments($rows);
            $this->loadEmployeeUsers(array_merge(
                array_column($rows, 'emp_number'),
                array_filter(array_column($comments, 'created_by_emp_number'))
            ));

            $this->connection->beginTransaction();
            try {
                foreach ($rows as $row) {
                    $comment = $comments[(int)$row['id']] ?? null;
                    $createdAt = $row['created_at']
                        ?? ($comment['created'] ?? null)
                        ?? $row['date_applied'] . ' 00:00:00';
                    $createdBy = $row['created_by']
                        ?? ($comment['created_by_id'] ?? null)
                        ?? $this->getEmployeeUser($comment['created_by_emp_number'] ?? null)
                        ?? $this->getEmployeeUser($row['emp_number'])
                        ?? $systemUserId;
                    // updated_at is set explicitly, so ON UPDATE CURRENT_TIMESTAMP does not apply
                    $updated += $this->connection->executeStatement(
                        'UPDATE `ohrm_leave` SET `created_at` = ?, `created_by` = ?, `updated_at` = ?,
                             `updated_by` = ? WHERE `id` = ?',
                        [
                            $createdAt,
                            $createdBy,
                            $row['updated_at'] ?? $createdAt,
                            $row['updated_by'] ?? $createdBy,
                            $row['id'],
                        ]
                    );
                }
                $this->connection->commit();
            } catch (\Throwable $e) {
                $this->connection->rollBack();
                throw $e;
            }
        }
    }

    /**
     * Earliest comment (with a time) on each leave or on its request
     *
     * @return array<int, array{created: string, created_by_id: int|null, created_by_emp_number: int|null}>
     */
    private function getEarliestComments(array $rows): array
    {
        $leaveIds = array_map('intval', array_column($rows, 'id'));
        $requestIds = array_values(array_unique(array_map('intval', array_column($rows, 'leave_request_id'))));
        $comments = $this->connection->fetchAllAssociative(
            'SELECT NULL AS `leave_id`, `leave_request_id`, `created`, `created_by_id`, `created_by_emp_number`, `id`
             FROM `ohrm_leave_request_comment`
             WHERE `leave_request_id` IN (?) AND `created` IS NOT NULL
             UNION ALL
             SELECT c.`leave_id`, l.`leave_request_id`, c.`created`, c.`created_by_id`, c.`created_by_emp_number`, c.`id`
             FROM `ohrm_leave_comment` c JOIN `ohrm_leave` l ON l.`id` = c.`leave_id`
             WHERE c.`leave_id` IN (?) AND c.`created` IS NOT NULL
             ORDER BY `created`, `id`',
            [$requestIds, $leaveIds],
            [ArrayParameterType::INTEGER, ArrayParameterType::INTEGER]
        );
        $earliest = [];
        foreach ($rows as $row) {
            foreach ($comments as $comment) {
                $sameLeave = $comment['leave_id'] !== null && (int)$comment['leave_id'] === (int)$row['id'];
                $sameRequest = $comment['leave_id'] === null
                    && (int)$comment['leave_request_id'] === (int)$row['leave_request_id'];
                if ($sameLeave || $sameRequest) {
                    $earliest[(int)$row['id']] = $comment;
                    break;
                }
            }
        }
        return $earliest;
    }

    private function loadEmployeeUsers(array $empNumbers): void
    {
        $empNumbers = array_values(array_diff(
            array_unique(array_map('intval', $empNumbers)),
            array_keys($this->employeeUsers)
        ));
        if (empty($empNumbers)) {
            return;
        }
        foreach ($empNumbers as $empNumber) {
            $this->employeeUsers[$empNumber] = null;
        }
        // Prefer an active account, then any non-deleted one
        $users = $this->connection->fetchAllAssociative(
            'SELECT `emp_number`, `id` FROM `ohrm_user`
             WHERE `emp_number` IN (?) AND `deleted` = 0
             ORDER BY `status` DESC, `id`',
            [$empNumbers],
            [ArrayParameterType::INTEGER]
        );
        foreach ($users as $user) {
            $this->employeeUsers[(int)$user['emp_number']] ??= (int)$user['id'];
        }
    }

    /**
     * @param int|string|null $empNumber
     */
    private function getEmployeeUser($empNumber): ?int
    {
        return $empNumber === null ? null : ($this->employeeUsers[(int)$empNumber] ?? null);
    }
}
