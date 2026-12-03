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

use DateTime;
use OrangeHRM\Authentication\Auth\User as AuthUser;
use OrangeHRM\Config\Config;
use OrangeHRM\Core\Service\DateTimeHelperService;
use OrangeHRM\Entity\Leave;
use OrangeHRM\Entity\LeaveRequest;
use OrangeHRM\Framework\Services;
use OrangeHRM\Leave\Dao\LeaveRequestDao;
use OrangeHRM\Leave\Subscriber\LeaveAuditListener;
use OrangeHRM\Tests\Util\KernelTestCase;
use OrangeHRM\Tests\Util\TestDataService;

/**
 * Fork patch (leave audit)
 *
 * @group Leave
 * @group LeaveAudit
 */
class LeaveAuditListenerTest extends KernelTestCase
{
    private const USER_ID = 5;
    public const SYSTEM_USER_ID = 10;
    public const ESS_USER_ID = 11;

    private ?int $authUserId = self::USER_ID;

    /**
     * Admin user 10 (the system user) and ESS user 11 for employee 1; employees 2+ have no user
     */
    public static function insertUsers($connection): void
    {
        $roleId = static function (string $name) use ($connection): int {
            $id = $connection->fetchOne('SELECT id FROM ohrm_user_role WHERE name = ?', [$name]);
            if ($id === false) {
                $connection->insert('ohrm_user_role', ['name' => $name, 'display_name' => $name, 'is_assignable' => 1, 'is_predefined' => 1]);
                $id = $connection->lastInsertId();
            }
            return (int)$id;
        };
        $adminRole = $roleId('Admin');
        $essRole = $roleId('ESS');
        $connection->executeStatement('SET FOREIGN_KEY_CHECKS = 0');
        $connection->executeStatement('DELETE FROM ohrm_user');
        $connection->executeStatement('SET FOREIGN_KEY_CHECKS = 1');
        $connection->insert('ohrm_user', ['id' => self::SYSTEM_USER_ID, 'user_role_id' => $adminRole, 'emp_number' => null, 'user_name' => 'sysadmin', 'user_password' => 'x', 'deleted' => 0, 'status' => 1]);
        $connection->insert('ohrm_user', ['id' => self::ESS_USER_ID, 'user_role_id' => $essRole, 'emp_number' => 1, 'user_name' => 'kayla', 'user_password' => 'x', 'deleted' => 0, 'status' => 1]);
        // Inactive admin with a lower id is not the system user
        $connection->insert('ohrm_user', ['id' => 3, 'user_role_id' => $adminRole, 'emp_number' => null, 'user_name' => 'oldadmin', 'user_password' => 'x', 'deleted' => 0, 'status' => 0]);
    }

    protected function setUp(): void
    {
        TestDataService::populate(
            Config::get(Config::PLUGINS_DIR) . '/orangehrmLeavePlugin/test/fixtures/LeaveRequestDao.yml'
        );
        $this->getConnection()->executeStatement('DELETE FROM ohrm_leave_status_history');
        self::insertUsers($this->getConnection());
        $authUser = $this->getMockBuilder(AuthUser::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getUserId'])
            ->getMock();
        $authUser->method('getUserId')->willReturnCallback(fn () => $this->authUserId);
        $this->createKernelWithMockServices([
            Services::AUTH_USER => $authUser,
            Services::DATETIME_HELPER_SERVICE => new DateTimeHelperService(),
        ]);
        LeaveAuditListener::register($this->getEntityManager());
        $this->getEntityManager()->clear();
    }

    private function getConnection()
    {
        return $this->getEntityManager()->getConnection();
    }

    private function history(): array
    {
        return $this->getConnection()->fetchAllAssociative(
            'SELECT leave_id, leave_request_id, old_status, new_status, changed_by
             FROM ohrm_leave_status_history ORDER BY id'
        );
    }

    private function leaveRow(int $id): array
    {
        return $this->getConnection()->fetchAssociative(
            'SELECT status, created_by, updated_by, updated_at FROM ohrm_leave WHERE id = ?',
            [$id]
        );
    }

    public function testStatusChangeSetsUpdatedByAndHistory(): void
    {
        $leave = $this->getEntityManager()->find(Leave::class, 1);
        $leave->setStatus(Leave::LEAVE_STATUS_LEAVE_APPROVED);
        $this->getEntityManager()->flush();

        $row = $this->leaveRow(1);
        $this->assertSame(self::USER_ID, (int)$row['updated_by']);
        $this->assertNotNull($row['updated_at']);
        $this->assertEquals(
            [['leave_id' => 1, 'leave_request_id' => 1, 'old_status' => 1, 'new_status' => 2, 'changed_by' => self::USER_ID]],
            $this->history()
        );
    }

    public function testNoLoggedInUserMeansSystemUser(): void
    {
        $this->authUserId = null;
        $leave = $this->getEntityManager()->find(Leave::class, 1);
        $leave->setStatus(Leave::LEAVE_STATUS_LEAVE_CANCELLED);
        $this->getEntityManager()->flush();

        $this->assertSame(self::SYSTEM_USER_ID, (int)$this->leaveRow(1)['updated_by']);
        $this->assertSame(self::SYSTEM_USER_ID, (int)$this->history()[0]['changed_by']);
    }

    public function testOtherChangeSetsUpdatedByWithoutHistory(): void
    {
        $leave = $this->getEntityManager()->find(Leave::class, 2);
        $leave->setLengthHours(4);
        $this->getEntityManager()->flush();

        $this->assertSame(self::USER_ID, (int)$this->leaveRow(2)['updated_by']);
        $this->assertSame([], $this->history());
    }

    public function testUnchangedLeaveIsNotTouched(): void
    {
        $this->getEntityManager()->find(Leave::class, 2);
        $this->getEntityManager()->flush();

        $this->assertNull($this->leaveRow(2)['updated_by']);
        $this->assertSame([], $this->history());
    }

    public function testNewLeaveSetsCreatedByAndHistory(): void
    {
        $request = $this->getEntityManager()->find(LeaveRequest::class, 1);
        $leave = new Leave();
        $leave->setLeaveRequest($request);
        $leave->setLeaveType($request->getLeaveType());
        $leave->setEmployee($request->getEmployee());
        $leave->setDate(new DateTime('2010-09-03'));
        $leave->setLengthHours(8);
        $leave->setLengthDays(1);
        $leave->setStatus(Leave::LEAVE_STATUS_LEAVE_PENDING_APPROVAL);
        $this->getEntityManager()->persist($leave);
        $this->getEntityManager()->flush();

        $row = $this->leaveRow($leave->getId());
        $this->assertSame(self::USER_ID, (int)$row['created_by']);
        $this->assertSame(self::USER_ID, (int)$row['updated_by']);
        $this->assertEquals(
            [['leave_id' => $leave->getId(), 'leave_request_id' => 1, 'old_status' => null, 'new_status' => 1, 'changed_by' => self::USER_ID]],
            $this->history()
        );
    }

    public function testMarkApprovedLeaveAsTakenIsRecordedAsSystem(): void
    {
        $approvedIds = array_map('intval', $this->getConnection()->fetchFirstColumn(
            'SELECT id FROM ohrm_leave WHERE status = 2 AND date < NOW() ORDER BY id'
        ));
        $this->assertNotEmpty($approvedIds);
        $this->getConnection()->executeStatement(
            'UPDATE ohrm_leave SET updated_by = 9 WHERE id IN (' . implode(',', $approvedIds) . ')'
        );

        (new LeaveRequestDao())->markApprovedLeaveAsTaken();

        foreach ($approvedIds as $id) {
            $row = $this->leaveRow($id);
            $this->assertSame(Leave::LEAVE_STATUS_LEAVE_TAKEN, (int)$row['status']);
            $this->assertSame(self::SYSTEM_USER_ID, (int)$row['updated_by']);
        }
        $history = $this->history();
        $this->assertSame($approvedIds, array_map('intval', array_column($history, 'leave_id')));
        foreach ($history as $entry) {
            $this->assertSame(
                [2, 3, self::SYSTEM_USER_ID],
                [(int)$entry['old_status'], (int)$entry['new_status'], (int)$entry['changed_by']]
            );
        }

        // A second run finds nothing to mark
        (new LeaveRequestDao())->markApprovedLeaveAsTaken();
        $this->assertCount(count($approvedIds), $this->history());
    }
}
