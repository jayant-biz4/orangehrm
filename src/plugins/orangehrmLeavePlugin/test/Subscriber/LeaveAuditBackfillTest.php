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

namespace OrangeHRM\Tests\Leave\Subscriber;

use OrangeHRM\Config\Config;
use OrangeHRM\Installer\Migration\Fork\LeaveAudit\Backfill;
use OrangeHRM\Tests\Util\KernelTestCase;
use OrangeHRM\Tests\Util\TestDataService;

/**
 * Fork patch (leave audit)
 *
 * @group Leave
 * @group LeaveAudit
 */
class LeaveAuditBackfillTest extends KernelTestCase
{
    protected function setUp(): void
    {
        TestDataService::populate(
            Config::get(Config::PLUGINS_DIR) . '/orangehrmLeavePlugin/test/fixtures/LeaveRequestDao.yml'
        );
        $connection = $this->getEntityManager()->getConnection();
        LeaveAuditListenerTest::insertUsers($connection);
        $connection->executeStatement('DELETE FROM ohrm_leave_comment');
        $connection->executeStatement('DELETE FROM ohrm_leave_request_comment');
        // Leave 3 (request 2): employee 2 has no user
        $connection->executeStatement('UPDATE ohrm_leave SET emp_number = 2 WHERE id = 3');
        $connection->executeStatement(
            'UPDATE ohrm_leave SET created_at = NULL, created_by = NULL, updated_at = NULL, updated_by = NULL'
        );
        // Request 1 (leaves 1, 2): a later request comment by the ESS user and an earlier leave
        // comment on leave 2 by employee 1 without user id
        $connection->insert('ohrm_leave_request_comment', [
            'leave_request_id' => 1, 'created' => '2010-08-25 09:00:00', 'created_by_id' => 3, 'comments' => 'applied',
        ]);
        $connection->insert('ohrm_leave_comment', [
            'leave_id' => 2, 'created' => '2010-08-24 08:00:00', 'created_by_id' => null,
            'created_by_emp_number' => 1, 'comments' => 'note',
        ]);
        // Leave 5 already audited
        $connection->executeStatement(
            "UPDATE ohrm_leave SET created_at = '2020-01-01 10:00:00', created_by = 3,
             updated_at = '2020-01-02 10:00:00', updated_by = 3 WHERE id = 5"
        );
    }

    private function row(int $id): array
    {
        return $this->getEntityManager()->getConnection()->fetchAssociative(
            'SELECT created_at, created_by, updated_at, updated_by FROM ohrm_leave WHERE id = ?',
            [$id]
        );
    }

    public function testFillsFromCommentsDateAppliedAndUsers(): void
    {
        $connection = $this->getEntityManager()->getConnection();
        $total = (int)$connection->fetchOne('SELECT COUNT(*) FROM ohrm_leave');
        $this->assertSame($total - 1, (new Backfill($connection))->run());

        // Earliest comment on the request
        $this->assertEquals(
            ['created_at' => '2010-08-25 09:00:00', 'created_by' => 3, 'updated_at' => '2010-08-25 09:00:00', 'updated_by' => 3],
            $this->row(1)
        );
        // Earlier leave comment wins; its employee's user stands in for the missing user id
        $this->assertEquals(
            ['created_at' => '2010-08-24 08:00:00', 'created_by' => LeaveAuditListenerTest::ESS_USER_ID,
             'updated_at' => '2010-08-24 08:00:00', 'updated_by' => LeaveAuditListenerTest::ESS_USER_ID],
            $this->row(2)
        );
        // No comment, employee without user: date_applied and the system user
        $this->assertEquals(
            ['created_at' => '2010-08-02 00:00:00', 'created_by' => LeaveAuditListenerTest::SYSTEM_USER_ID,
             'updated_at' => '2010-08-02 00:00:00', 'updated_by' => LeaveAuditListenerTest::SYSTEM_USER_ID],
            $this->row(3)
        );
        // No comment: date_applied and the employee's user
        $this->assertEquals(
            ['created_at' => '2010-08-02 00:00:00', 'created_by' => LeaveAuditListenerTest::ESS_USER_ID,
             'updated_at' => '2010-08-02 00:00:00', 'updated_by' => LeaveAuditListenerTest::ESS_USER_ID],
            $this->row(4)
        );
        // Existing values kept
        $this->assertEquals(
            ['created_at' => '2020-01-01 10:00:00', 'created_by' => 3, 'updated_at' => '2020-01-02 10:00:00', 'updated_by' => 3],
            $this->row(5)
        );
        // Nothing left
        $this->assertSame(0, (int)$connection->fetchOne(
            'SELECT COUNT(*) FROM ohrm_leave WHERE created_at IS NULL OR created_by IS NULL
             OR updated_at IS NULL OR updated_by IS NULL'
        ));
        $this->assertSame(0, (new Backfill($connection))->run());
    }

    public function testRowWrittenByDirectSqlGetsUsers(): void
    {
        $connection = $this->getEntityManager()->getConnection();
        (new Backfill($connection))->run();
        // A direct-SQL insert gets the database timestamps but no users
        $connection->executeStatement(
            "INSERT INTO ohrm_leave (date, length_hours, length_days, status, leave_request_id, leave_type_id, emp_number, duration_type)
             VALUES ('2010-09-20', 8, 1, 1, 6, 2, 1, 0)"
        );
        $id = (int)$connection->lastInsertId();
        $before = $this->row($id);
        $this->assertNotNull($before['created_at']);
        $this->assertNull($before['created_by']);

        $this->assertSame(1, (new Backfill($connection))->run());
        $after = $this->row($id);
        $this->assertSame($before['created_at'], $after['created_at']);
        $this->assertSame($before['updated_at'], $after['updated_at']);
        $this->assertSame(LeaveAuditListenerTest::ESS_USER_ID, (int)$after['created_by']);
        $this->assertSame(LeaveAuditListenerTest::ESS_USER_ID, (int)$after['updated_by']);
    }
}
