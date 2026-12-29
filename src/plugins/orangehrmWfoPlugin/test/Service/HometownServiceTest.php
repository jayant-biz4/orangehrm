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

namespace OrangeHRM\Tests\Wfo\Service;

use DateTime;
use OrangeHRM\Core\Api\V2\Exception\ForbiddenException;
use OrangeHRM\Core\Api\V2\Exception\InvalidParamException;
use OrangeHRM\Core\Api\V2\Exception\RecordNotFoundException;
use OrangeHRM\Entity\Mail;
use OrangeHRM\Entity\User;
use OrangeHRM\Entity\WfoDayResult;
use OrangeHRM\Entity\WfoException;
use OrangeHRM\Entity\WfoHistory;
use OrangeHRM\Entity\WfoHometownNote;
use OrangeHRM\Entity\WfoHometownRequest;
use OrangeHRM\Entity\WfoRoleRule;
use OrangeHRM\Tests\Util\KernelTestCase;
use OrangeHRM\Tests\Util\TestDataService;
use OrangeHRM\Tests\Wfo\Mail\WfoExceptionMailTest;
use OrangeHRM\Wfo\Service\EvaluationService;
use OrangeHRM\Wfo\Service\ExceptionService;
use OrangeHRM\Wfo\Service\HometownService;

/**
 * Fork patch (WFO)
 * Home-town requests (FR-8). Fixture WfoEvaluation.yaml (see ExceptionServiceTest): employee 3 (Cid) is expected
 * Tue and Thu and never present; today is Tue 2027-01-12; go-live Mon 2027-01-04. Employee 6 (Fay, no assignment)
 * acts as WFO HR.
 * @group Wfo
 * @group Service
 */
class HometownServiceTest extends KernelTestCase
{
    private const HR = 6;
    private const EMPLOYEE = 3;

    private ?int $createdRoleId = null;

    protected function setUp(): void
    {
        $connection = $this->getEntityManager()->getConnection();
        EvaluationServiceTest::populate($connection);
        TestDataService::truncateSpecificTables([WfoHometownNote::class, WfoHometownRequest::class, WfoException::class, WfoHistory::class]);
        $this->actAs(self::EMPLOYEE);
        (new EvaluationService())->evaluate([self::EMPLOYEE]);
    }

    protected function tearDown(): void
    {
        $connection = $this->getEntityManager()->getConnection();
        EvaluationServiceTest::cleanUp($connection);
        $connection->executeStatement(
            "DELETE FROM hs_hr_config WHERE name IN ('wfo.hometown_visibility', 'wfo.hometown_warn_days', 'wfo.exception_backdate_days', 'instance.base_url')"
        );
        $connection->executeStatement('DELETE FROM ohrm_wfo_assignment WHERE id = 30');
        $connection->executeStatement('DELETE FROM ohrm_wfo_policy_version WHERE id = 20');
        $connection->executeStatement('DELETE FROM ohrm_wfo_policy WHERE id = 2');
        WfoExceptionMailTest::unconfigureMail($connection);
        TestDataService::truncateSpecificTables([
            WfoHometownNote::class,
            WfoHometownRequest::class,
            WfoException::class,
            WfoHistory::class,
            WfoRoleRule::class,
            User::class,
            Mail::class,
        ]);
        if ($this->createdRoleId !== null) {
            $connection->delete('ohrm_user_role', ['id' => $this->createdRoleId]);
        }
        parent::tearDown();
    }

    private function actAs(int $empNumber): void
    {
        CorrectionServiceTest::actAs($this, $empNumber, ExceptionServiceTest::NOW_UTC);
    }

    private function data(string $from, string $to, string $homeTown = 'Nagpur', string $reason = 'Father unwell'): array
    {
        return ['fromDate' => $from, 'toDate' => $to, 'homeTown' => $homeTown, 'reason' => $reason];
    }

    private function apply(string $from, string $to, int $empNumber = self::EMPLOYEE): WfoHometownRequest
    {
        return (new HometownService())->apply($empNumber, $this->data($from, $to));
    }

    private function record(string $from, string $to, int $empNumber = self::EMPLOYEE): WfoHometownRequest
    {
        return (new HometownService())->record($empNumber, $this->data($from, $to), null);
    }

    private function approve(int $id, ?string $from = null, ?string $to = null): WfoHometownRequest
    {
        return (new HometownService())->decide($id, WfoHometownRequest::STATUS_APPROVED, null, $from, $to, null);
    }

    private function setConfig(string $name, string $value): void
    {
        $connection = $this->getEntityManager()->getConnection();
        $connection->executeStatement('DELETE FROM hs_hr_config WHERE name = ?', [$name]);
        $connection->insert('hs_hr_config', ['name' => $name, 'value' => $value]);
    }

    private function assertInvalid(callable $fn, string $param, ?string $message = null): void
    {
        try {
            $fn();
            $this->fail('InvalidParamException expected');
        } catch (InvalidParamException $e) {
            $bag = $e->getErrorBag();
            $this->assertArrayHasKey($param, $bag);
            if ($message !== null) {
                $this->assertSame($message, $bag[$param]->getMessage());
            }
        }
    }

    private function assertForbidden(callable $fn): void
    {
        try {
            $fn();
            $this->fail('ForbiddenException expected');
        } catch (ForbiddenException $e) {
            $this->assertInstanceOf(ForbiddenException::class, $e);
        }
    }

    private function stored(int $id): WfoHometownRequest
    {
        $this->getEntityManager()->clear();
        return $this->getEntityManager()->find(WfoHometownRequest::class, $id);
    }

    private function dayRow(string $date): array|false
    {
        return $this->getEntityManager()->getConnection()->fetchAssociative(
            'SELECT status, reason FROM ohrm_wfo_day_result WHERE emp_number = ? AND date = ?',
            [self::EMPLOYEE, $date]
        );
    }

    private function historyCount(string $entity, int $id): int
    {
        return (int)$this->getEntityManager()->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM ohrm_wfo_history WHERE entity = ? AND entity_id = ?',
            [$entity, $id]
        );
    }

    /**
     * Mail configured; WFO HR resolves to Fay (6) through a user rule; Cid (3) and Fay have work emails
     */
    private function configureMail(): void
    {
        $connection = $this->getEntityManager()->getConnection();
        TestDataService::truncateSpecificTables([User::class, WfoRoleRule::class, Mail::class]);
        foreach ([3 => 'cid@example.com', 6 => 'fay@example.com'] as $emp => $email) {
            $connection->update('hs_hr_employee', ['emp_work_email' => $email], ['emp_number' => $emp]);
        }
        $essRoleId = $connection->fetchOne("SELECT id FROM ohrm_user_role WHERE name = 'ESS'");
        if ($essRoleId === false) {
            $connection->insert('ohrm_user_role', ['name' => 'ESS', 'display_name' => 'ESS', 'is_assignable' => 1, 'is_predefined' => 1]);
            $essRoleId = $this->createdRoleId = (int)$connection->lastInsertId();
        }
        $connection->insert('ohrm_user', [
            'id' => 6,
            'user_role_id' => $essRoleId,
            'emp_number' => 6,
            'user_name' => 'user6',
            'user_password' => 'x',
            'status' => 1,
            'deleted' => 0,
        ]);
        $connection->insert('ohrm_wfo_role_rule', [
            'role' => 'HR',
            'rule_type' => 'USER',
            'ref_id' => 6,
            'created_at' => '2026-12-01 00:00:00',
        ]);
        WfoExceptionMailTest::configureMail($connection);
    }

    private function clearQueue(): void
    {
        $this->getEntityManager()->getConnection()->executeStatement('DELETE FROM ohrm_mail_queue');
    }

    public function testSubmittedMailLinksToTheHomeTownTab(): void
    {
        $this->configureMail();
        $connection = $this->getEntityManager()->getConnection();
        $connection->insert('hs_hr_config', ['name' => 'instance.base_url', 'value' => 'https://hr.example.com']);
        $this->apply('2027-01-18', '2027-01-22');

        $mails = WfoExceptionMailTest::queued($this);
        $this->assertCount(1, $mails);
        $this->assertStringContainsString('https://hr.example.com/wfo/viewRequests?tab=hometown', $mails[0]['body']);
    }

    public function testApplyCreatesPendingAndMailsHr(): void
    {
        $this->configureMail();
        $request = $this->apply('2027-01-18', '2027-01-22');

        $stored = $this->stored($request->getId());
        $this->assertSame(WfoHometownRequest::STATUS_PENDING, $stored->getStatus());
        $this->assertSame(WfoHometownRequest::SOURCE_EMPLOYEE, $stored->getSource());
        $this->assertSame('2027-01-18', $stored->getRequestedFrom()->format('Y-m-d'));
        $this->assertSame('2027-01-22', $stored->getRequestedTo()->format('Y-m-d'));
        $this->assertSame('2027-01-18', $stored->getFromDate()->format('Y-m-d'));
        $this->assertSame('2027-01-22', $stored->getToDate()->format('Y-m-d'));
        $this->assertSame('Nagpur', $stored->getHomeTown());
        $this->assertSame('Father unwell', $stored->getReason());
        $this->assertNull($stored->getDecidedAt());
        $this->assertSame(1, $this->historyCount(HometownService::HISTORY_ENTITY, $request->getId()));

        // a pending request never excuses
        $this->assertSame(WfoDayResult::STATUS_NOT_YET, $this->dayRow('2027-01-19')['status']);

        $mails = WfoExceptionMailTest::queued($this);
        $this->assertCount(1, $mails);
        $this->assertSame(['fay@example.com'], $mails[0]['to']);
        $this->assertStringContainsString('Cid Absent', $mails[0]['subject']);
        $this->assertStringContainsString('18 Jan 2027', $mails[0]['body']);
        $this->assertStringContainsString('Nagpur', $mails[0]['body']);
    }

    public function testApplyRefusedWhenSettingApproversOnly(): void
    {
        // only for oneself
        $this->assertForbidden(fn () => $this->apply('2027-01-18', '2027-01-22', 4));

        $this->setConfig('wfo.hometown_visibility', 'approvers_only');
        $this->assertForbidden(fn () => $this->apply('2027-01-18', '2027-01-22'));

        // HR can always record
        $this->actAs(self::HR);
        $this->assertSame(WfoHometownRequest::STATUS_APPROVED, $this->record('2027-01-18', '2027-01-22')->getStatus());
    }

    public function testApplyBackdateLimit(): void
    {
        $this->assertInvalid(fn () => $this->apply('2027-01-04', '2027-01-08'), 'fromDate');
        $this->assertSame(WfoHometownRequest::STATUS_PENDING, $this->apply('2027-01-05', '2027-01-08')->getStatus());

        $this->setConfig('wfo.exception_backdate_days', '2');
        $this->getEntityManager()->clear();
        $this->assertInvalid(fn () => $this->apply('2027-01-09', '2027-01-09'), 'fromDate');
    }

    public function testRecordBeforeGoLiveRefused(): void
    {
        $this->actAs(self::HR);
        $this->assertInvalid(fn () => $this->record('2027-01-01', '2027-01-08'), 'fromDate');
        // HR may go back to go-live, past the employee's back-date limit
        $request = $this->record('2027-01-04', '2027-01-08');

        $stored = $this->stored($request->getId());
        $this->assertSame(WfoHometownRequest::STATUS_APPROVED, $stored->getStatus());
        $this->assertSame(WfoHometownRequest::SOURCE_HR, $stored->getSource());
        $this->assertNotNull($stored->getDecidedAt());

        // never on their own record
        $this->assertForbidden(fn () => $this->record('2027-01-18', '2027-01-22', self::HR));
    }

    public function testOverlapRefusedForPendingAndApproved(): void
    {
        $first = $this->apply('2027-01-18', '2027-01-22');
        $this->assertInvalid(fn () => $this->apply('2027-01-22', '2027-01-25'), 'fromDate', HometownService::OVERLAP_MESSAGE);

        $this->actAs(self::HR);
        $this->assertInvalid(fn () => $this->record('2027-01-15', '2027-01-18'), 'fromDate', HometownService::OVERLAP_MESSAGE);
        $this->approve($first->getId());

        $this->actAs(self::EMPLOYEE);
        $this->assertInvalid(fn () => $this->apply('2027-01-20', '2027-01-20'), 'fromDate', HometownService::OVERLAP_MESSAGE);
        // touching ranges don't overlap
        $this->assertSame(WfoHometownRequest::STATUS_PENDING, $this->apply('2027-01-23', '2027-01-25')->getStatus());
    }

    public function testBlockPolicyRefused(): void
    {
        $connection = $this->getEntityManager()->getConnection();
        $connection->insert('ohrm_wfo_policy', ['id' => 2, 'name' => 'Block', 'is_active' => 1, 'created_at' => '2026-12-01 00:00:00']);
        $connection->insert('ohrm_wfo_policy_version', [
            'id' => 20,
            'policy_id' => 2,
            'effective_from' => '2027-01-04',
            'period' => 'Q',
            'schedule_type' => 'BLOCK',
            'required_days' => 10,
            'created_at' => '2026-12-01 00:00:00',
        ]);
        $connection->insert('ohrm_wfo_assignment', [
            'id' => 30,
            'emp_number' => self::EMPLOYEE,
            'policy_id' => 2,
            'effective_from' => '2027-01-25',
            'created_at' => '2026-12-01 00:00:00',
        ]);

        $this->assertInvalid(fn () => $this->apply('2027-01-20', '2027-01-26'), 'fromDate', HometownService::BLOCK_MESSAGE);
        $this->actAs(self::HR);
        $this->assertInvalid(fn () => $this->record('2027-01-25', '2027-01-25'), 'fromDate', HometownService::BLOCK_MESSAGE);
        // before the BLOCK assignment: FIXED
        $this->assertSame(WfoHometownRequest::STATUS_APPROVED, $this->record('2027-01-18', '2027-01-22')->getStatus());
    }

    public function testApproveCanShortenButNotExtend(): void
    {
        $request = $this->apply('2027-01-18', '2027-01-29');
        $this->actAs(self::HR);
        $id = $request->getId();
        $this->assertInvalid(fn () => $this->approve($id, '2027-01-17', '2027-01-29'), 'fromDate');
        $this->assertInvalid(fn () => $this->approve($id, '2027-01-18', '2027-01-30'), 'toDate');
        $this->assertInvalid(fn () => $this->approve($id, '2027-01-25', '2027-01-20'), 'toDate');

        $this->approve($id, '2027-01-19', '2027-01-22');

        $stored = $this->stored($id);
        $this->assertSame(WfoHometownRequest::STATUS_APPROVED, $stored->getStatus());
        $this->assertSame('2027-01-19', $stored->getFromDate()->format('Y-m-d'));
        $this->assertSame('2027-01-22', $stored->getToDate()->format('Y-m-d'));
        $this->assertSame('2027-01-18', $stored->getRequestedFrom()->format('Y-m-d'));
        $this->assertSame('2027-01-29', $stored->getRequestedTo()->format('Y-m-d'));
        // approved future days are excused at once
        $this->assertSame(
            ['status' => WfoDayResult::STATUS_EXCUSED, 'reason' => WfoDayResult::REASON_HOMETOWN],
            $this->dayRow('2027-01-19')
        );
        // the released days are free again
        $this->actAs(self::EMPLOYEE);
        $this->assertSame(WfoHometownRequest::STATUS_PENDING, $this->apply('2027-01-25', '2027-01-29')->getStatus());
    }

    public function testRejectNeedsComment(): void
    {
        $request = $this->apply('2027-01-18', '2027-01-22');
        $this->actAs(self::HR);
        $service = new HometownService();
        $this->assertInvalid(
            fn () => $service->decide($request->getId(), WfoHometownRequest::STATUS_REJECTED, '  ', null, null, null),
            'comment',
            HometownService::REJECT_COMMENT_MESSAGE
        );
        $this->assertInvalid(
            fn () => $service->decide($request->getId(), 'MAYBE', null, null, null, null),
            'decision'
        );
        $this->assertInvalid(
            fn () => $service->decide($request->getId(), WfoHometownRequest::STATUS_REJECTED, str_repeat('x', 1001), null, null, null),
            'comment'
        );
        $service->decide($request->getId(), WfoHometownRequest::STATUS_REJECTED, 'Not needed', null, null, null);

        $stored = $this->stored($request->getId());
        $this->assertSame(WfoHometownRequest::STATUS_REJECTED, $stored->getStatus());
        $this->assertSame('Not needed', $stored->getDecisionComment());
        // decided once
        $this->assertForbidden(fn () => $this->approve($request->getId()));
    }

    public function testHrCannotDecideOwn(): void
    {
        $this->actAs(self::HR);
        $request = $this->apply('2027-01-18', '2027-01-22', self::HR);
        $service = new HometownService();
        $this->assertForbidden(fn () => $this->approve($request->getId()));
        $this->assertForbidden(fn () => $service->cancel($request->getId(), 'x', true));

        // another HR records one for Fay: she can't end or cancel it as HR either
        $this->actAs(4);
        $recorded = $this->record('2027-01-25', '2027-01-29', self::HR);
        $this->actAs(self::HR);
        $this->assertForbidden(fn () => (new HometownService())->endEarly($recorded->getId(), '2027-01-26', null));
        $this->assertForbidden(fn () => (new HometownService())->cancel($recorded->getId(), 'x', true));
    }

    public function testApproveCancelsExceptionsAndReleasesMakeups(): void
    {
        $exceptions = new ExceptionService();
        // Thu 14 (outside) names Wed 20 (inside) as its make-up; Tue 19 and Thu 21 (inside) are pending / approved
        $outside = $exceptions->apply(self::EMPLOYEE, [
            'date' => new DateTime('2027-01-14'),
            'category' => WfoException::CATEGORY_PERSONAL,
            'reason' => 'Doctor',
            'makeupDate' => new DateTime('2027-01-20'),
        ], false);
        $pending = $exceptions->apply(self::EMPLOYEE, [
            'date' => new DateTime('2027-01-19'),
            'category' => WfoException::CATEGORY_PERSONAL,
            'reason' => 'Doctor',
        ], false);
        $approved = $exceptions->apply(self::EMPLOYEE, [
            'date' => new DateTime('2027-01-21'),
            'category' => WfoException::CATEGORY_PERSONAL,
            'reason' => 'Doctor',
        ], false);
        $request = $this->apply('2027-01-18', '2027-01-22');

        $this->actAs(self::HR);
        (new ExceptionService())->decide($outside->getId(), WfoException::STATUS_APPROVED_MAKEUP, null, null);
        (new ExceptionService())->decide($approved->getId(), WfoException::STATUS_APPROVED_WAIVED, null, null);

        $preview = (new HometownService())->preview(self::EMPLOYEE, '2027-01-18', '2027-01-22', $request->getId());
        $this->assertSame(['2027-01-19', '2027-01-21'], $preview['exceptions']);
        $this->assertSame(['2027-01-20'], $preview['makeups']);

        $this->configureMail();
        $this->clearQueue();
        $this->approve($request->getId());

        $this->getEntityManager()->clear();
        // history: create (+ decide) + cancel
        foreach ([[$pending, 2], [$approved, 3]] as [$covered, $historyRows]) {
            $stored = $this->getEntityManager()->find(WfoException::class, $covered->getId());
            $this->assertSame(WfoException::STATUS_CANCELLED, $stored->getStatus());
            $this->assertSame(HometownService::COVERED_REASON, $stored->getCancelReason());
            $this->assertSame($historyRows, $this->historyCount(ExceptionService::HISTORY_ENTITY, $covered->getId()));
        }
        $released = $this->getEntityManager()->find(WfoException::class, $outside->getId());
        $this->assertSame(WfoException::STATUS_APPROVED_MAKEUP, $released->getStatus());
        $this->assertNull($released->getMakeupDate());
        // create, approve, release
        $this->assertSame(3, $this->historyCount(ExceptionService::HISTORY_ENTITY, $outside->getId()));

        // one email, to the employee, listing both
        $mails = WfoExceptionMailTest::queued($this);
        $this->assertCount(1, $mails);
        $this->assertSame(['cid@example.com'], $mails[0]['to']);
        $this->assertStringContainsString('Approved', $mails[0]['subject']);
        $this->assertStringContainsString('19 Jan 2027', $mails[0]['body']);
        $this->assertStringContainsString('21 Jan 2027', $mails[0]['body']);
        $this->assertStringContainsString('20 Jan 2027', $mails[0]['body']);
    }

    public function testEndEarlyBeforeStartCancels(): void
    {
        $this->actAs(self::HR);
        $request = $this->record('2027-01-18', '2027-01-22');
        $this->assertSame(WfoDayResult::STATUS_EXCUSED, $this->dayRow('2027-01-19')['status']);
        $service = new HometownService();
        $id = $request->getId();
        $this->assertInvalid(fn () => $service->endEarly($id, '2027-01-16', null), 'toDate');
        $this->assertInvalid(fn () => $service->endEarly($id, '2027-01-22', null), 'toDate');

        $service->endEarly($id, '2027-01-17', 'Came back');

        $stored = $this->stored($id);
        $this->assertSame(WfoHometownRequest::STATUS_CANCELLED, $stored->getStatus());
        $this->assertNotNull($stored->getCancelledAt());
        // the days are required again
        $this->assertSame(WfoDayResult::STATUS_NOT_YET, $this->dayRow('2027-01-19')['status']);
        // only an approved period ends early
        $this->assertForbidden(fn () => (new HometownService())->endEarly($id, '2027-01-18', null));
    }

    public function testEndEarlyReevaluates(): void
    {
        $this->actAs(self::HR);
        $request = $this->record('2027-01-11', '2027-01-15');
        $this->assertSame(
            ['status' => WfoDayResult::STATUS_EXCUSED, 'reason' => WfoDayResult::REASON_HOMETOWN],
            $this->dayRow('2027-01-12')
        );
        $this->assertSame(WfoDayResult::STATUS_EXCUSED, $this->dayRow('2027-01-14')['status']);

        (new HometownService())->endEarly($request->getId(), '2027-01-12', null);

        $stored = $this->stored($request->getId());
        $this->assertSame(WfoHometownRequest::STATUS_APPROVED, $stored->getStatus());
        $this->assertSame('2027-01-12', $stored->getToDate()->format('Y-m-d'));
        $this->assertSame(WfoDayResult::STATUS_EXCUSED, $this->dayRow('2027-01-12')['status']);
        $this->assertSame(WfoDayResult::STATUS_NOT_YET, $this->dayRow('2027-01-14')['status']);
        // create, end
        $this->assertSame(2, $this->historyCount(HometownService::HISTORY_ENTITY, $request->getId()));
    }

    public function testEndEarlyAndCancelMailsDoNotRepeatTheApprovalComment(): void
    {
        $this->configureMail();
        $pending = $this->apply('2027-01-11', '2027-01-15');
        $this->actAs(self::HR);
        $service = new HometownService();
        $request = $service->decide(
            $pending->getId(),
            WfoHometownRequest::STATUS_APPROVED,
            'Old approval note',
            null,
            null,
            null
        );
        $this->clearQueue();

        $service->endEarly($request->getId(), '2027-01-13', null);
        $mails = WfoExceptionMailTest::queued($this);
        $this->assertCount(1, $mails);
        $this->assertStringNotContainsString('Old approval note', $mails[0]['body']);

        $this->clearQueue();
        $service->cancel($request->getId(), 'Wrong dates', true);
        $mails = WfoExceptionMailTest::queued($this);
        $this->assertCount(1, $mails);
        $this->assertStringNotContainsString('Old approval note', $mails[0]['body']);
        $this->assertStringContainsString('Wrong dates', $mails[0]['body']);
    }

    private function sendBack(int $id, string $note = 'Please attach the invoice', ?array $consulted = null, ?string $comments = null): WfoHometownRequest
    {
        return (new HometownService())->sendBack($id, $note, $consulted, $comments);
    }

    private function resubmit(int $id, string $from, string $to, string $reply = 'Dates changed', string $homeTown = 'Pune'): WfoHometownRequest
    {
        return (new HometownService())->resubmit($id, $this->data($from, $to, $homeTown, 'New reason'), $reply);
    }

    /**
     * Applied by the employee, then sent back by HR; the acting user is HR on return
     */
    private function sentBack(string $from = '2027-01-18', string $to = '2027-01-22'): int
    {
        $id = $this->apply($from, $to)->getId();
        $this->actAs(self::HR);
        $this->sendBack($id);
        return $id;
    }

    private function assertNotFound(callable $fn): void
    {
        try {
            $fn();
            $this->fail('RecordNotFoundException expected');
        } catch (RecordNotFoundException $e) {
            $this->addToAssertionCount(1);
        }
    }

    public function testSendBackRequiresNoteAndPending(): void
    {
        $id = $this->apply('2027-01-18', '2027-01-22')->getId();
        $this->actAs(self::HR);
        $this->assertInvalid(fn () => $this->sendBack($id, '   '), 'note', HometownService::NOTE_MESSAGE);
        $this->assertInvalid(fn () => $this->sendBack($id, str_repeat('x', 1001)), 'note');
        $this->assertSame(WfoHometownRequest::STATUS_PENDING, $this->stored($id)->getStatus());

        $this->assertSame(WfoHometownRequest::STATUS_INFO_REQUESTED, $this->sendBack($id)->getStatus());
        // not again: it is no longer pending
        $this->assertForbidden(fn () => $this->sendBack($id));
        $approved = $this->record('2027-02-01', '2027-02-05')->getId();
        $this->assertForbidden(fn () => $this->sendBack($approved));
    }

    public function testSendBackWritesNoteAndManagerComments(): void
    {
        $id = $this->apply('2027-01-18', '2027-01-22')->getId();
        $this->actAs(self::HR);
        $this->assertInvalid(
            fn () => $this->sendBack($id, 'Note', null, str_repeat('x', 2001)),
            'managerComments',
            HometownService::MANAGER_COMMENTS_MESSAGE
        );
        $this->sendBack($id, '  Please attach the invoice ', [2], ' PM agrees ');

        $stored = $this->stored($id);
        $this->assertSame(WfoHometownRequest::STATUS_INFO_REQUESTED, $stored->getStatus());
        $this->assertSame('PM agrees', $stored->getManagerComments());
        $this->assertSame([2], $stored->getConsulted());
        $notes = $stored->getNotes();
        $this->assertCount(1, $notes);
        $this->assertSame(WfoHometownNote::KIND_HR_NOTE, $notes[0]->getKind());
        $this->assertSame('Please attach the invoice', $notes[0]->getNote());
        $this->assertSame(self::HR, $notes[0]->getAuthor()->getEmpNumber());
        // create + send back
        $this->assertSame(2, $this->historyCount(HometownService::HISTORY_ENTITY, $id));
        $history = $this->getEntityManager()->getConnection()->fetchOne(
            "SELECT new_value FROM ohrm_wfo_history WHERE entity = 'hometown' AND entity_id = ? ORDER BY id DESC LIMIT 1",
            [$id]
        );
        $this->assertStringContainsString('PM agrees', (string)$history);
    }

    public function testResubmitUpdatesFieldsAndReturnsToPending(): void
    {
        $id = $this->sentBack();
        $this->actAs(self::EMPLOYEE);
        $request = $this->resubmit($id, '2027-01-25', '2027-01-29', ' Dates changed ');

        $this->assertSame(WfoHometownRequest::STATUS_PENDING, $request->getStatus());
        $stored = $this->stored($id);
        $this->assertSame(
            ['2027-01-25', '2027-01-29', '2027-01-25', '2027-01-29', 'Pune', 'New reason'],
            [
                $stored->getRequestedFrom()->format('Y-m-d'),
                $stored->getRequestedTo()->format('Y-m-d'),
                $stored->getFromDate()->format('Y-m-d'),
                $stored->getToDate()->format('Y-m-d'),
                $stored->getHomeTown(),
                $stored->getReason(),
            ]
        );
        $notes = $stored->getNotes();
        $this->assertSame(
            [WfoHometownNote::KIND_HR_NOTE, WfoHometownNote::KIND_REPLY],
            array_map(fn (WfoHometownNote $note) => $note->getKind(), $notes)
        );
        $this->assertSame(['Please attach the invoice', 'Dates changed'], array_map(fn (WfoHometownNote $note) => $note->getNote(), $notes));
        $this->assertSame(self::EMPLOYEE, $notes[1]->getAuthor()->getEmpNumber());
        $this->assertSame(3, $this->historyCount(HometownService::HISTORY_ENTITY, $id));

        // a second round
        $this->actAs(self::HR);
        $this->sendBack($id, 'And the ticket');
        $this->assertCount(3, $this->stored($id)->getNotes());
    }

    public function testResubmitRechecksOverlapExcludingItself(): void
    {
        $id = $this->sentBack();
        $this->actAs(self::EMPLOYEE);
        $this->apply('2027-01-25', '2027-01-29');
        $this->assertInvalid(
            fn () => $this->resubmit($id, '2027-01-27', '2027-01-30'),
            'fromDate',
            HometownService::OVERLAP_MESSAGE
        );
        // the other rules run again: before go-live, back-dating, end before start, blank home town
        $this->assertInvalid(fn () => $this->resubmit($id, '2027-01-04', '2027-01-08'), 'fromDate');
        $this->assertInvalid(fn () => $this->resubmit($id, '2027-01-22', '2027-01-18'), 'toDate');
        $this->assertInvalid(fn () => $this->resubmit($id, '2027-01-18', '2027-01-22', 'Reply', ' '), 'homeTown');
        $this->assertSame(WfoHometownRequest::STATUS_INFO_REQUESTED, $this->stored($id)->getStatus());

        // overlapping its own old range is fine
        $this->assertSame(
            WfoHometownRequest::STATUS_PENDING,
            $this->resubmit($id, '2027-01-20', '2027-01-24')->getStatus()
        );
    }

    public function testResubmitRequiresReply(): void
    {
        $id = $this->sentBack();
        $this->actAs(self::EMPLOYEE);
        $this->assertInvalid(fn () => $this->resubmit($id, '2027-01-18', '2027-01-22', '  '), 'reply', HometownService::REPLY_MESSAGE);
        $this->assertInvalid(fn () => $this->resubmit($id, '2027-01-18', '2027-01-22', str_repeat('x', 1001)), 'reply');
        $this->assertSame(WfoHometownRequest::STATUS_INFO_REQUESTED, $this->stored($id)->getStatus());

        // refused while the setting is approvers_only
        $this->setConfig('wfo.hometown_visibility', 'approvers_only');
        $this->assertForbidden(fn () => $this->resubmit($id, '2027-01-18', '2027-01-22'));
    }

    public function testTransitionsGuarded(): void
    {
        $id = $this->sentBack();
        // approving waits for the resubmit
        $this->assertForbidden(fn () => $this->approve($id));

        // resubmit only a sent-back one
        $this->actAs(self::EMPLOYEE);
        $pending = $this->apply('2027-02-01', '2027-02-05')->getId();
        $this->assertForbidden(fn () => $this->resubmit($pending, '2027-02-01', '2027-02-05'));

        // someone else's request is not found
        $this->actAs(4);
        $this->assertNotFound(fn () => $this->resubmit($id, '2027-01-18', '2027-01-22'));

        // HR never sends back their own
        $this->actAs(self::HR);
        $own = $this->apply('2027-03-01', '2027-03-05', self::HR)->getId();
        $this->assertForbidden(fn () => $this->sendBack($own));
    }

    public function testHrCanRejectOrCancelInfoRequested(): void
    {
        $id = $this->sentBack();
        $rejected = (new HometownService())->decide(
            $id,
            WfoHometownRequest::STATUS_REJECTED,
            'Not possible',
            null,
            null,
            null,
            ' DM said no '
        );
        $this->assertSame(WfoHometownRequest::STATUS_REJECTED, $rejected->getStatus());
        $this->assertSame('DM said no', $this->stored($id)->getManagerComments());

        $this->actAs(self::EMPLOYEE);
        $other = $this->apply('2027-02-01', '2027-02-05')->getId();
        $this->actAs(self::HR);
        $this->sendBack($other);
        (new HometownService())->cancel($other, 'Withdrawn', true);
        $this->assertSame(WfoHometownRequest::STATUS_CANCELLED, $this->stored($other)->getStatus());
    }

    public function testRecordAndApproveStoreManagerComments(): void
    {
        $this->actAs(self::HR);
        $recorded = (new HometownService())->record(
            self::EMPLOYEE,
            $this->data('2027-01-18', '2027-01-22'),
            null,
            'PM okayed by phone'
        );
        $this->assertSame('PM okayed by phone', $this->stored($recorded->getId())->getManagerComments());

        $this->actAs(self::EMPLOYEE);
        $id = $this->apply('2027-02-01', '2027-02-05')->getId();
        $this->actAs(self::HR);
        (new HometownService())->decide($id, WfoHometownRequest::STATUS_APPROVED, null, null, null, null, 'DM okayed');
        $this->assertSame('DM okayed', $this->stored($id)->getManagerComments());
    }

    public function testBlankManagerCommentsClearAndOmittedKeepsThem(): void
    {
        $this->actAs(self::EMPLOYEE);
        $id = $this->apply('2027-02-01', '2027-02-05')->getId();
        $this->actAs(self::HR);
        $this->sendBack($id, 'Note', null, 'PM agrees');
        $this->assertSame('PM agrees', $this->stored($id)->getManagerComments());

        // omitted (null) keeps; an explicit blank clears
        (new HometownService())->decide($id, WfoHometownRequest::STATUS_REJECTED, 'No', null, null, null, null);
        $this->assertSame('PM agrees', $this->stored($id)->getManagerComments());

        $this->actAs(self::EMPLOYEE);
        $other = $this->apply('2027-03-01', '2027-03-05')->getId();
        $this->actAs(self::HR);
        $this->sendBack($other, 'Note', null, 'PM agrees');
        $this->actAs(self::EMPLOYEE);
        (new HometownService())->resubmit($other, $this->data('2027-03-01', '2027-03-05'), 'Reply');
        $this->actAs(self::HR);
        (new HometownService())->decide($other, WfoHometownRequest::STATUS_APPROVED, null, null, null, null, '  ');
        $this->assertNull($this->stored($other)->getManagerComments());
    }

    public function testEmployeeCanCancelInfoRequested(): void
    {
        $id = $this->sentBack();
        $this->actAs(self::EMPLOYEE);
        (new HometownService())->cancel($id, 'Plans changed', false);
        $this->assertSame(WfoHometownRequest::STATUS_CANCELLED, $this->stored($id)->getStatus());
    }

    public function testInfoRequestedBlocksOverlap(): void
    {
        $this->sentBack();
        $this->actAs(self::EMPLOYEE);
        $this->assertInvalid(fn () => $this->apply('2027-01-20', '2027-01-25'), 'fromDate', HometownService::OVERLAP_MESSAGE);
        $this->actAs(self::HR);
        $this->assertInvalid(fn () => $this->record('2027-01-20', '2027-01-25'), 'fromDate', HometownService::OVERLAP_MESSAGE);
    }

    public function testEmployeeCancelApprovedOnlyBeforeStart(): void
    {
        $pending = $this->apply('2027-01-25', '2027-01-29');
        (new HometownService())->cancel($pending->getId(), null, false);
        $this->assertSame(WfoHometownRequest::STATUS_CANCELLED, $this->stored($pending->getId())->getStatus());

        $future = $this->apply('2027-01-18', '2027-01-22');
        $this->actAs(self::HR);
        $this->approve($future->getId());
        $started = $this->record('2027-01-11', '2027-01-15');

        $this->actAs(self::EMPLOYEE);
        $this->assertForbidden(fn () => (new HometownService())->cancel($started->getId(), null, false));
        (new HometownService())->cancel($future->getId(), null, false);
        $this->assertSame(WfoHometownRequest::STATUS_CANCELLED, $this->stored($future->getId())->getStatus());
        // the days are required again
        $this->assertSame(WfoDayResult::STATUS_NOT_YET, $this->dayRow('2027-01-19')['status']);

        // someone else's is not found
        $this->actAs(4);
        try {
            (new HometownService())->cancel($started->getId(), null, false);
            $this->fail('RecordNotFoundException expected');
        } catch (RecordNotFoundException $e) {
            $this->assertInstanceOf(RecordNotFoundException::class, $e);
        }

        // HR cancels a started one, not a cancelled one
        $this->actAs(self::HR);
        (new HometownService())->cancel($started->getId(), 'Wrong employee', true);
        $this->assertSame(WfoHometownRequest::STATUS_CANCELLED, $this->stored($started->getId())->getStatus());
        $this->assertNotSame(WfoDayResult::STATUS_EXCUSED, $this->dayRow('2027-01-14')['status']);
        $this->assertForbidden(fn () => (new HometownService())->cancel($started->getId(), 'Again', true));
    }

    public function testPreviewWarnsOverWarnDays(): void
    {
        $service = new HometownService();
        $preview = $service->preview(self::EMPLOYEE, '2027-01-18', '2027-01-22', null);
        $this->assertSame(['exceptions' => [], 'makeups' => [], 'warn' => false, 'workDays' => 5], $preview);
        // 30 calendar days by default
        $this->assertFalse($service->preview(self::EMPLOYEE, '2027-01-18', '2027-02-16', null)['warn']);
        $this->assertTrue($service->preview(self::EMPLOYEE, '2027-01-18', '2027-02-17', null)['warn']);

        $this->setConfig('wfo.hometown_warn_days', '5');
        $service = new HometownService();
        $this->assertFalse($service->preview(self::EMPLOYEE, '2027-01-18', '2027-01-22', null)['warn']);
        $this->assertTrue($service->preview(self::EMPLOYEE, '2027-01-18', '2027-01-23', null)['warn']);
    }

    public function testReasonAndHomeTownLimits(): void
    {
        $service = new HometownService();
        $apply = fn (array $data) => $service->apply(self::EMPLOYEE, $data + $this->data('2027-01-18', '2027-01-22'));
        $this->assertInvalid(fn () => $apply(['homeTown' => '  ']), 'homeTown');
        $this->assertInvalid(fn () => $apply(['homeTown' => str_repeat('x', 101)]), 'homeTown');
        $this->assertInvalid(fn () => $apply(['reason' => '']), 'reason');
        $this->assertInvalid(fn () => $apply(['reason' => str_repeat('x', 5001)]), 'reason');
        $this->assertInvalid(fn () => $apply(['fromDate' => '2027-01-23']), 'toDate');
        $this->assertInvalid(fn () => $apply(['fromDate' => 'not a date']), 'fromDate');

        $request = $apply(['homeTown' => str_repeat('h', 100), 'reason' => str_repeat('r', 5000)]);
        $this->assertSame(100, mb_strlen($this->stored($request->getId())->getHomeTown()));
    }
}
