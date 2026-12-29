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
use Doctrine\Persistence\Proxy;
use OrangeHRM\Core\Api\V2\Exception\ForbiddenException;
use OrangeHRM\Core\Api\V2\Exception\InvalidParamException;
use OrangeHRM\Core\Api\V2\Exception\RecordNotFoundException;
use OrangeHRM\Entity\WfoException;
use OrangeHRM\Entity\WfoHistory;
use OrangeHRM\Entity\WfoHometownNote;
use OrangeHRM\Entity\WfoHometownRequest;
use OrangeHRM\Tests\Util\KernelTestCase;
use OrangeHRM\Tests\Util\TestDataService;
use OrangeHRM\Wfo\Dto\WfoExceptionSearchFilterParams;
use OrangeHRM\Wfo\Service\AssignmentService;
use OrangeHRM\Wfo\Service\EvaluationService;
use OrangeHRM\Wfo\Service\ExceptionService;

/**
 * Fixture WfoEvaluation.yaml: employees 1-5 are expected Tue and Thu from Mon 2027-01-04, makeup_weeks 2, work
 * week Mon-Fri. Employee 3 is never present. Now is Tue 2027-01-12 23:30 in India (today = asOf = 2027-01-12),
 * so stored rows reach Tue 2027-02-09. Employee 3's stored rows exist unless a test removes them. Employee 6
 * (no assignment) acts as WFO HR.
 * @group Wfo
 * @group Service
 */
class ExceptionServiceTest extends KernelTestCase
{
    public const NOW_UTC = '2027-01-12 18:00:00';
    private const HR = 6;
    private const EMPLOYEE = 3;

    private ?int $createdRoleId = null;

    protected function setUp(): void
    {
        $connection = $this->getEntityManager()->getConnection();
        EvaluationServiceTest::populate($connection);
        TestDataService::truncateSpecificTables([WfoException::class, WfoHistory::class, WfoHometownNote::class, WfoHometownRequest::class]);
        CorrectionServiceTest::actAs($this, self::EMPLOYEE, self::NOW_UTC);
        (new EvaluationService())->evaluate([self::EMPLOYEE]);
    }

    protected function tearDown(): void
    {
        $connection = $this->getEntityManager()->getConnection();
        EvaluationServiceTest::cleanUp($connection);
        $connection->executeStatement("DELETE FROM ohrm_wfo_setting WHERE name = 'allow_makeup_before'");
        $connection->executeStatement("DELETE FROM hs_hr_config WHERE name = 'wfo.exception_backdate_days'");
        TestDataService::truncateSpecificTables([WfoException::class, WfoHistory::class, WfoHometownNote::class, WfoHometownRequest::class]);
        $connection->executeStatement('DELETE FROM ohrm_user WHERE id = 60');
        if ($this->createdRoleId !== null) {
            $connection->delete('ohrm_user_role', ['id' => $this->createdRoleId]);
        }
        parent::tearDown();
    }

    private function actAs(int $empNumber): void
    {
        CorrectionServiceTest::actAs($this, $empNumber, self::NOW_UTC);
    }

    private function apply(
        string $date,
        ?string $makeupDate = null,
        int $empNumber = self::EMPLOYEE,
        bool $byHr = false,
        string $reason = 'Doctor visit',
        string $category = WfoException::CATEGORY_PERSONAL
    ): WfoException {
        return (new ExceptionService())->apply($empNumber, [
            'date' => new DateTime($date),
            'category' => $category,
            'reason' => $reason,
            'makeupDate' => $makeupDate === null ? null : new DateTime($makeupDate),
        ], $byHr);
    }

    private function decide(int $id, string $decision, ?string $comment = null, ?string $makeupDate = null): WfoException
    {
        return (new ExceptionService())->decide(
            $id,
            $decision,
            $comment,
            $makeupDate === null ? null : new DateTime($makeupDate)
        );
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

    private function assertForbidden(callable $fn, ?string $message = null): void
    {
        try {
            $fn();
            $this->fail('ForbiddenException expected');
        } catch (ForbiddenException $e) {
            $this->assertInstanceOf(ForbiddenException::class, $e);
            if ($message !== null) {
                $this->assertSame($message, $e->getMessage());
            }
        }
    }

    private function setAllowMakeupBefore(): void
    {
        $this->getEntityManager()->getConnection()->insert('ohrm_wfo_setting', [
            'effective_from' => '1970-01-01',
            'name' => 'allow_makeup_before',
            'value' => '1',
            'created_at' => '2026-12-01 00:00:00',
        ]);
    }

    /**
     * Fri 2027-01-08 is an org-wide holiday; employee 3 is on full-day leave Mon 2027-01-11 and on a half day
     * Wed 2027-01-13. EvaluationServiceTest::populate() clears them again
     */
    private function loadLeaveAndHoliday(): void
    {
        $connection = $this->getEntityManager()->getConnection();
        $connection->insert('ohrm_holiday', ['description' => 'Founders day', 'date' => '2027-01-08', 'recurring' => 0, 'length' => 0]);
        $connection->executeStatement("INSERT IGNORE INTO ohrm_leave_type (id, name, deleted) VALUES (1, 'Casual', 0)");
        $connection->insert('ohrm_leave_request', ['id' => 1, 'leave_type_id' => 1, 'date_applied' => '2027-01-01', 'emp_number' => 3]);
        $leave = ['leave_request_id' => 1, 'leave_type_id' => 1, 'emp_number' => 3, 'status' => 2];
        $connection->insert('ohrm_leave', $leave + ['date' => '2027-01-11', 'length_hours' => 8, 'length_days' => 1, 'duration_type' => 0]);
        $connection->insert('ohrm_leave', $leave + ['date' => '2027-01-13', 'length_hours' => 4, 'length_days' => 0.5, 'duration_type' => 1]);
    }

    private function windowEnd(string $date, int $empNumber = self::EMPLOYEE): ?string
    {
        return (new ExceptionService())->getMakeupWindowEnd($empNumber, new DateTime($date))?->format('Y-m-d');
    }

    public function testApplyIsPendingAndRecorded(): void
    {
        $exception = $this->apply('2027-01-07', '2027-01-08');

        $this->getEntityManager()->clear();
        $stored = $this->getEntityManager()->find(WfoException::class, $exception->getId());
        $this->assertSame(WfoException::STATUS_PENDING, $stored->getStatus());
        $this->assertSame('2027-01-07', $stored->getDate()->format('Y-m-d'));
        $this->assertSame('2027-01-08', $stored->getMakeupDate()->format('Y-m-d'));
        $this->assertSame(WfoException::CATEGORY_PERSONAL, $stored->getCategory());
        $this->assertSame('Doctor visit', $stored->getReason());
        $this->assertFalse($stored->isRaisedByHr());
        $this->assertSame(self::EMPLOYEE, $stored->getEmployee()->getEmpNumber());
    }

    public function testDateMustBeAnExpectedDay(): void
    {
        // Wed: not scheduled; stored range and beyond it (Tue 9 Feb is the last stored day)
        $this->assertInvalid(fn () => $this->apply('2027-01-06'), 'date', ExceptionService::NOT_EXPECTED_MESSAGE);
        $this->assertInvalid(fn () => $this->apply('2027-03-03'), 'date', ExceptionService::NOT_EXPECTED_MESSAGE);
        // a future scheduled day, stored as NOT_YET, and one beyond the stored range
        $this->assertSame(WfoException::STATUS_PENDING, $this->apply('2027-01-14')->getStatus());
        $this->assertSame(WfoException::STATUS_PENDING, $this->apply('2027-03-04')->getStatus());
    }

    public function testExpectedDayIsFoundWithoutStoredRows(): void
    {
        EvaluationServiceTest::cleanUp($this->getEntityManager()->getConnection());
        $this->assertInvalid(fn () => $this->apply('2027-01-06'), 'date', ExceptionService::NOT_EXPECTED_MESSAGE);
        $this->assertSame(WfoException::STATUS_PENDING, $this->apply('2027-01-07')->getStatus());
    }

    public function testDateAtMostBackdateDaysAgo(): void
    {
        $connection = $this->getEntityManager()->getConnection();
        $connection->executeStatement("DELETE FROM hs_hr_config WHERE name = 'wfo.exception_backdate_days'");
        $connection->insert('hs_hr_config', ['name' => 'wfo.exception_backdate_days', 'value' => '6']);
        $this->assertInvalid(
            fn () => $this->apply('2027-01-05'),
            'date',
            sprintf(ExceptionService::TOO_OLD_MESSAGE, 6)
        );
        $connection->update('hs_hr_config', ['value' => '7'], ['name' => 'wfo.exception_backdate_days']);
        $this->getEntityManager()->clear();
        $this->assertSame(WfoException::STATUS_PENDING, $this->apply('2027-01-05')->getStatus());
    }

    public function testBackdateDefaultsToSevenDays(): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            "DELETE FROM hs_hr_config WHERE name = 'wfo.exception_backdate_days'"
        );
        $this->assertSame(WfoException::STATUS_PENDING, $this->apply('2027-01-05')->getStatus());
    }

    public function testReasonAndCategory(): void
    {
        $this->assertInvalid(fn () => $this->apply('2027-01-07', null, self::EMPLOYEE, false, '  '), 'reason', ExceptionService::REASON_MESSAGE);
        $this->assertInvalid(
            fn () => $this->apply('2027-01-07', null, self::EMPLOYEE, false, str_repeat('x', 1001)),
            'reason',
            ExceptionService::REASON_MESSAGE
        );
        $this->assertInvalid(
            fn () => $this->apply('2027-01-07', null, self::EMPLOYEE, false, 'x', 'HOLIDAY'),
            'category',
            ExceptionService::CATEGORY_MESSAGE
        );
        $exception = $this->apply('2027-01-07', null, self::EMPLOYEE, false, str_repeat('x', 1000), WfoException::CATEGORY_OFFICIAL);
        $this->assertSame(WfoException::CATEGORY_OFFICIAL, $exception->getCategory());
    }

    public function testOneActiveExceptionPerDate(): void
    {
        $first = $this->apply('2027-01-07');
        $this->assertInvalid(fn () => $this->apply('2027-01-07'), 'date', ExceptionService::ACTIVE_EXISTS_MESSAGE);

        $this->actAs(self::HR);
        $this->decide($first->getId(), WfoException::STATUS_APPROVED_WAIVED);
        $this->assertInvalid(fn () => $this->apply('2027-01-07', null, self::EMPLOYEE, true), 'date', ExceptionService::ACTIVE_EXISTS_MESSAGE);

        (new ExceptionService())->cancel($first->getId(), 'Applied by mistake', true);
        $this->actAs(self::EMPLOYEE);
        $this->assertSame(WfoException::STATUS_PENDING, $this->apply('2027-01-07')->getStatus());
    }

    public function testMakeupDateMustComeAfterUnlessTheSettingAllowsBefore(): void
    {
        $this->assertInvalid(fn () => $this->apply('2027-01-07', '2027-01-04'), 'makeupDate', ExceptionService::MAKEUP_AFTER_MESSAGE);
        $this->assertInvalid(fn () => $this->apply('2027-01-07', '2027-01-07'), 'makeupDate', ExceptionService::MAKEUP_AFTER_MESSAGE);

        $this->setAllowMakeupBefore();
        // Thu 21 with Mon 18: earlier, and still ahead of today (Tue 12)
        $this->assertSame('2027-01-18', $this->apply('2027-01-21', '2027-01-18')->getMakeupDate()->format('Y-m-d'));
    }

    /**
     * The engine honours an earlier make-up day only when approved strictly before it: today or before is refused,
     * at apply and when WfoHr approves after the named day has come
     */
    public function testEarlierMakeupDateMustBeAfterToday(): void
    {
        $this->setAllowMakeupBefore();
        $this->assertInvalid(fn () => $this->apply('2027-01-07', '2027-01-04'), 'makeupDate', ExceptionService::MAKEUP_BEFORE_PAST_MESSAGE);
        $this->assertInvalid(fn () => $this->apply('2027-01-14', '2027-01-11'), 'makeupDate', ExceptionService::MAKEUP_BEFORE_PAST_MESSAGE);
        // today itself
        $this->assertInvalid(fn () => $this->apply('2027-01-14', '2027-01-12'), 'makeupDate', ExceptionService::MAKEUP_BEFORE_PAST_MESSAGE);

        $exception = $this->apply('2027-01-21', '2027-01-18');
        CorrectionServiceTest::actAs($this, self::HR, '2027-01-18 06:00:00');
        $this->assertInvalid(
            fn () => $this->decide($exception->getId(), WfoException::STATUS_APPROVED_MAKEUP),
            'makeupDate',
            ExceptionService::MAKEUP_BEFORE_PAST_MESSAGE
        );
        $this->assertInvalid(
            fn () => $this->decide($exception->getId(), WfoException::STATUS_APPROVED_MAKEUP, null, '2027-01-15'),
            'makeupDate',
            ExceptionService::MAKEUP_BEFORE_PAST_MESSAGE
        );
        // waived needs no make-up day
        $this->assertSame(
            WfoException::STATUS_APPROVED_WAIVED,
            $this->decide($exception->getId(), WfoException::STATUS_APPROVED_WAIVED)->getStatus()
        );
    }

    public function testMakeupDateNeedsAMissWithAWindow(): void
    {
        // employee 1 was present on Thu 7: no miss, no window
        $this->actAs(1);
        $this->assertInvalid(fn () => $this->apply('2027-01-07', '2027-01-08', 1), 'makeupDate', ExceptionService::MAKEUP_NO_WINDOW_MESSAGE);
    }

    public function testMakeupDateMustBeAFreeWorkDay(): void
    {
        $this->loadLeaveAndHoliday();
        // Sat, Tue (expected), Fri 8 (holiday), Mon 11 (full-day leave)
        $this->assertInvalid(fn () => $this->apply('2027-01-07', '2027-01-09'), 'makeupDate', ExceptionService::MAKEUP_NOT_WORK_DAY_MESSAGE);
        $this->assertInvalid(fn () => $this->apply('2027-01-07', '2027-01-12'), 'makeupDate', ExceptionService::MAKEUP_EXPECTED_MESSAGE);
        $this->assertInvalid(fn () => $this->apply('2027-01-07', '2027-01-08'), 'makeupDate', ExceptionService::MAKEUP_HOLIDAY_MESSAGE);
        $this->assertInvalid(fn () => $this->apply('2027-01-07', '2027-01-11'), 'makeupDate', ExceptionService::MAKEUP_LEAVE_MESSAGE);
        // an expected day beyond the stored range
        $this->assertInvalid(fn () => $this->apply('2027-03-04', '2027-03-09'), 'makeupDate', ExceptionService::MAKEUP_EXPECTED_MESSAGE);
        // half-day leave does not block it
        $this->assertSame('2027-01-13', $this->apply('2027-01-07', '2027-01-13')->getMakeupDate()->format('Y-m-d'));
    }

    public function testMakeupDateMustBeInsideTheWindow(): void
    {
        // Thu 7: Sun 10 + 2 weeks = Sun 24; Mon 25 is outside
        $this->assertInvalid(
            fn () => $this->apply('2027-01-07', '2027-01-25'),
            'makeupDate',
            sprintf(ExceptionService::MAKEUP_WINDOW_MESSAGE, '2027-01-24')
        );
        $this->assertSame('2027-01-22', $this->apply('2027-01-07', '2027-01-22')->getMakeupDate()->format('Y-m-d'));
        // a future miss beyond the stored range: Thu 4 Mar → Sun 21 Mar
        $this->assertInvalid(fn () => $this->apply('2027-03-04', '2027-03-22'), 'makeupDate');
        $this->assertSame('2027-03-19', $this->apply('2027-03-04', '2027-03-19')->getMakeupDate()->format('Y-m-d'));
    }

    /**
     * Review Focus 2 (S23): a make-up date named by two exceptions; the second is refused
     */
    public function testMakeupDateNamedByAnotherActiveExceptionIsRefused(): void
    {
        $first = $this->apply('2027-01-05', '2027-01-08');
        $this->assertInvalid(fn () => $this->apply('2027-01-07', '2027-01-08'), 'makeupDate', ExceptionService::MAKEUP_TAKEN_MESSAGE);

        (new ExceptionService())->cancel($first->getId(), null, false);
        $this->assertSame('2027-01-08', $this->apply('2027-01-07', '2027-01-08')->getMakeupDate()->format('Y-m-d'));
    }

    public function testMakeupWindowEnd(): void
    {
        // stored misses
        $this->assertSame('2027-01-24', $this->windowEnd('2027-01-07'));
        $this->assertSame('2027-01-31', $this->windowEnd('2027-01-12'));
        // NOT_YET in the stored range, and beyond it: evaluated in memory
        $this->assertSame('2027-01-31', $this->windowEnd('2027-01-14'));
        $this->assertSame('2027-03-21', $this->windowEnd('2027-03-04'));
        // not an expected day
        $this->assertNull($this->windowEnd('2027-01-06'));
        // nothing is written by the in-memory evaluation
        $count = $this->getEntityManager()->getConnection()
            ->fetchOne('SELECT COUNT(*) FROM ohrm_wfo_day_result WHERE date > ?', ['2027-02-09']);
        $this->assertSame(0, (int)$count);
    }

    public function testMakeupWindowEndIsEvaluatedWhenNotStored(): void
    {
        EvaluationServiceTest::cleanUp($this->getEntityManager()->getConnection());
        $this->loadLeaveAndHoliday();
        // Fri 8 holiday and Mon 11 leave inside the window: + 2 work days
        $this->assertSame('2027-01-26', $this->windowEnd('2027-01-07'));
    }

    public function testApplicableDatesAreStoredExpectedDaysWithoutAnActiveException(): void
    {
        $service = new ExceptionService();
        $dates = $service->getApplicableDates(self::EMPLOYEE);
        // today 2027-01-12 − 7 days .. today + 28 days
        $this->assertSame('2027-01-05', $dates[0]);
        $this->assertLessThanOrEqual('2027-02-09', end($dates));
        $this->assertContains('2027-01-07', $dates);
        $this->assertContains('2027-01-14', $dates);
        $this->assertNotContains('2027-01-06', $dates);
        $this->assertSame($dates, array_values(array_unique($dates)));
        foreach ($dates as $date) {
            $this->assertSame(WfoException::STATUS_PENDING, $this->apply($date)->getStatus(), $date);
            $this->getEntityManager()->getConnection()->executeStatement('DELETE FROM ohrm_wfo_exception');
        }

        $pending = $this->apply('2027-01-07');
        $this->assertNotContains('2027-01-07', $service->getApplicableDates(self::EMPLOYEE));
        $service->cancel($pending->getId(), null, false);
        $this->assertContains('2027-01-07', $service->getApplicableDates(self::EMPLOYEE));
    }

    public function testIsExempt(): void
    {
        $service = new ExceptionService();
        $this->assertFalse($service->isExempt(self::EMPLOYEE));
        $this->getEntityManager()->getConnection()->update('ohrm_wfo_assignment', ['policy_id' => null], ['id' => 5]);
        $this->assertTrue($service->isExempt(5));
    }

    /**
     * The API's 422 carries the exception message, so the page shows the reason next to the field
     */
    public function testInvalidParamCarriesItsReason(): void
    {
        try {
            $this->apply('2027-01-07', '2027-01-08');
            $this->apply('2027-01-05', '2027-01-08');
            $this->fail('InvalidParamException expected');
        } catch (InvalidParamException $e) {
            $this->assertSame(ExceptionService::MAKEUP_TAKEN_MESSAGE, $e->getMessage());
        }
    }

    public function testExemptEmployeeCanNotApply(): void
    {
        $this->getEntityManager()->getConnection()->update('ohrm_wfo_assignment', ['policy_id' => null], ['id' => 5]);
        $this->actAs(5);
        $this->assertForbidden(fn () => $this->apply('2027-01-07', null, 5), ExceptionService::EXEMPT_MESSAGE);
    }

    /**
     * WfoHr may raise one for a past FIXED day of an employee who became Exempt today; the employee may not
     */
    public function testHrRaisesForAnEmployeeExemptSinceToday(): void
    {
        $this->getEntityManager()->getConnection()->insert('ohrm_wfo_assignment', [
            'emp_number' => self::EMPLOYEE,
            'policy_id' => null,
            'effective_from' => '2027-01-12',
            'created_at' => '2026-12-01 00:00:00',
        ]);
        $this->assertForbidden(fn () => $this->apply('2027-01-07'), ExceptionService::EXEMPT_MESSAGE);
        $this->actAs(self::HR);
        $this->assertSame(WfoException::STATUS_PENDING, $this->apply('2027-01-07', null, self::EMPLOYEE, true)->getStatus());
    }

    public function testEmployeeAppliesOnlyForThemselves(): void
    {
        $this->assertForbidden(fn () => $this->apply('2027-01-07', null, 2), ExceptionService::OWN_ONLY_MESSAGE);
    }

    public function testHrRaisesOnBehalf(): void
    {
        $this->actAs(self::HR);
        $exception = $this->apply('2027-01-07', '2027-01-08', self::EMPLOYEE, true);
        $this->assertTrue($exception->isRaisedByHr());
        $this->assertSame(WfoException::STATUS_PENDING, $exception->getStatus());
        // same validation
        $this->assertInvalid(fn () => $this->apply('2027-01-06', null, self::EMPLOYEE, true), 'date');
        // and may approve it at once
        $this->assertSame(
            WfoException::STATUS_APPROVED_MAKEUP,
            $this->decide($exception->getId(), WfoException::STATUS_APPROVED_MAKEUP)->getStatus()
        );
    }

    /**
     * Raise and decision in one transaction: a decision refused inside the lock (an earlier make-up date of today or
     * before) or before it (a rejection without a comment) stores nothing, and a retry then works
     */
    public function testRaiseWithARefusedDecisionStoresNothing(): void
    {
        $this->setAllowMakeupBefore();
        $this->actAs(self::HR);
        $data = ['date' => new DateTime('2027-01-14'), 'category' => WfoException::CATEGORY_OTHER, 'reason' => 'Train late'];
        $service = new ExceptionService();
        $this->assertInvalid(
            fn () => $service->raise(self::EMPLOYEE, $data, WfoException::STATUS_APPROVED_MAKEUP, null, new DateTime('2027-01-11')),
            'makeupDate',
            ExceptionService::MAKEUP_BEFORE_PAST_MESSAGE
        );
        $this->assertInvalid(
            fn () => $service->raise(self::EMPLOYEE, $data, WfoException::STATUS_REJECTED, null, null),
            'comment',
            ExceptionService::REJECT_COMMENT_MESSAGE
        );
        $connection = $this->getEntityManager()->getConnection();
        $this->assertSame(0, (int)$connection->fetchOne('SELECT COUNT(*) FROM ohrm_wfo_exception'));
        $this->assertSame(0, (int)$connection->fetchOne('SELECT COUNT(*) FROM ohrm_wfo_history'));

        $raised = $service->raise(self::EMPLOYEE, $data, WfoException::STATUS_APPROVED_MAKEUP, 'Fine', new DateTime('2027-01-15'));
        $this->assertSame(
            [WfoException::STATUS_APPROVED_MAKEUP, '2027-01-15', true],
            [$raised->getStatus(), $raised->getMakeupDate()->format('Y-m-d'), $raised->isRaisedByHr()]
        );
        $this->assertSame(1, (int)$connection->fetchOne('SELECT COUNT(*) FROM ohrm_wfo_exception'));
        $this->assertSame(
            ['CREATE', 'UPDATE'],
            $connection->fetchFirstColumn('SELECT action FROM ohrm_wfo_history ORDER BY id')
        );
    }

    public function testSelfDecisionIsRefused(): void
    {
        $exception = $this->apply('2027-01-07');
        // the employee (as if WfoHr) on their own record
        $this->assertForbidden(fn () => $this->decide($exception->getId(), WfoException::STATUS_APPROVED_WAIVED), AssignmentService::SELF_CHANGE_MESSAGE);
        $this->assertForbidden(fn () => $this->apply('2027-01-14', null, self::EMPLOYEE, true), AssignmentService::SELF_CHANGE_MESSAGE);

        $this->actAs(self::HR);
        $this->decide($exception->getId(), WfoException::STATUS_APPROVED_WAIVED);
        $this->actAs(self::EMPLOYEE);
        $this->assertForbidden(fn () => (new ExceptionService())->cancel($exception->getId(), 'Mine', true), AssignmentService::SELF_CHANGE_MESSAGE);
        $this->assertSame(
            WfoException::STATUS_APPROVED_WAIVED,
            $this->getEntityManager()->getConnection()
                ->fetchOne('SELECT status FROM ohrm_wfo_exception WHERE id = ?', [$exception->getId()])
        );
    }

    public function testDecisions(): void
    {
        $makeup = $this->apply('2027-01-05', '2027-01-08');
        $waived = $this->apply('2027-01-07', '2027-01-11');
        $rejected = $this->apply('2027-01-12');
        $this->actAs(self::HR);

        $approved = $this->decide($makeup->getId(), WfoException::STATUS_APPROVED_MAKEUP, 'Fine', '2027-01-13');
        $this->assertSame(WfoException::STATUS_APPROVED_MAKEUP, $approved->getStatus());
        $this->assertSame('2027-01-13', $approved->getMakeupDate()->format('Y-m-d'));
        $this->assertSame('Fine', $approved->getDecisionComment());
        $this->assertNotNull($approved->getDecidedAt());

        $this->assertInvalid(
            fn () => $this->decide($waived->getId(), WfoException::STATUS_APPROVED_WAIVED, null, '2027-01-13'),
            'makeupDate',
            ExceptionService::MAKEUP_ONLY_MESSAGE
        );
        $this->assertInvalid(
            fn () => $this->decide($waived->getId(), WfoException::STATUS_APPROVED_WAIVED, str_repeat('x', 1001)),
            'comment',
            ExceptionService::COMMENT_MESSAGE
        );
        $done = $this->decide($waived->getId(), WfoException::STATUS_APPROVED_WAIVED);
        $this->assertSame(WfoException::STATUS_APPROVED_WAIVED, $done->getStatus());
        $this->assertNull($done->getMakeupDate());

        $this->assertInvalid(fn () => $this->decide($rejected->getId(), WfoException::STATUS_REJECTED), 'comment', ExceptionService::REJECT_COMMENT_MESSAGE);
        $this->assertInvalid(fn () => $this->decide($rejected->getId(), WfoException::STATUS_CANCELLED, 'x'), 'decision', ExceptionService::DECISION_MESSAGE);
        $this->assertSame(
            WfoException::STATUS_REJECTED,
            $this->decide($rejected->getId(), WfoException::STATUS_REJECTED, 'No')->getStatus()
        );
        $this->expectException(RecordNotFoundException::class);
        $this->decide(999, WfoException::STATUS_REJECTED, 'No');
    }

    public function testChangedMakeupDateIsValidatedAgainstOtherExceptions(): void
    {
        $this->apply('2027-01-05', '2027-01-08');
        $other = $this->apply('2027-01-07');
        $this->actAs(self::HR);
        $this->assertInvalid(
            fn () => $this->decide($other->getId(), WfoException::STATUS_APPROVED_MAKEUP, null, '2027-01-08'),
            'makeupDate',
            ExceptionService::MAKEUP_TAKEN_MESSAGE
        );
        $this->assertInvalid(
            fn () => $this->decide($other->getId(), WfoException::STATUS_APPROVED_MAKEUP, null, '2027-01-09'),
            'makeupDate',
            ExceptionService::MAKEUP_NOT_WORK_DAY_MESSAGE
        );
    }

    /**
     * From Wed 2027-01-13 employee 3's schedule is Tue+Fri (no longer Thu), and the employee is evaluated again
     */
    private function moveThursdayToFriday(): void
    {
        $this->getEntityManager()->getConnection()->insert('ohrm_wfo_schedule', [
            'emp_number' => self::EMPLOYEE,
            'effective_from' => '2027-01-13',
            'weekdays' => 18,
            'created_at' => '2026-12-01 00:00:00',
        ]);
        (new EvaluationService())->evaluate([self::EMPLOYEE]);
    }

    public function testApprovalRevalidatesTheNamedMakeupDate(): void
    {
        $exception = $this->apply('2027-01-07', '2027-01-15');
        $this->moveThursdayToFriday();
        $this->actAs(self::HR);
        $this->assertInvalid(
            fn () => $this->decide($exception->getId(), WfoException::STATUS_APPROVED_MAKEUP),
            'makeupDate',
            ExceptionService::MAKEUP_EXPECTED_MESSAGE
        );
    }

    public function testApprovalOfADayNoLongerExpectedIsRefused(): void
    {
        $exception = $this->apply('2027-01-14');
        $this->moveThursdayToFriday();
        $this->actAs(self::HR);
        $this->assertInvalid(
            fn () => $this->decide($exception->getId(), WfoException::STATUS_APPROVED_WAIVED),
            'date',
            ExceptionService::NOT_EXPECTED_MESSAGE
        );
        $this->assertSame(
            WfoException::STATUS_REJECTED,
            $this->decide($exception->getId(), WfoException::STATUS_REJECTED, 'No')->getStatus()
        );
    }

    public function testApprovalKeepsAMakeupDateThatBecameAHoliday(): void
    {
        $exception = $this->apply('2027-01-07', '2027-01-08');
        $this->loadLeaveAndHoliday();
        $this->actAs(self::HR);
        $approved = $this->decide($exception->getId(), WfoException::STATUS_APPROVED_MAKEUP);
        $this->assertSame('2027-01-08', $approved->getMakeupDate()->format('Y-m-d'));
    }

    public function testListFetchesTheDeciderWithTheExceptions(): void
    {
        $exception = $this->apply('2027-01-07');
        $this->actAs(self::HR);
        $this->decide($exception->getId(), WfoException::STATUS_APPROVED_WAIVED);
        // the mocked auth user has no user id: the decider is a user of employee 6
        $connection = $this->getEntityManager()->getConnection();
        $roleId = $connection->fetchOne("SELECT id FROM ohrm_user_role WHERE name = 'ESS'");
        if ($roleId === false) {
            $connection->insert('ohrm_user_role', ['name' => 'ESS', 'display_name' => 'ESS', 'is_assignable' => 1, 'is_predefined' => 1]);
            $roleId = $this->createdRoleId = (int)$connection->lastInsertId();
        }
        $connection->insert('ohrm_user', ['id' => 60, 'user_role_id' => $roleId, 'emp_number' => self::HR, 'user_name' => 'wfo-hr']);
        $connection->update('ohrm_wfo_exception', ['decided_by' => 60], ['id' => $exception->getId()]);
        $this->getEntityManager()->clear();

        $filterParams = new WfoExceptionSearchFilterParams();
        $list = (new ExceptionService())->getExceptions($filterParams);
        $this->assertCount(1, $list);
        $user = $list[0]->getDecidedBy();
        $this->assertFalse($user instanceof Proxy && !$user->__isInitialized(), 'decidedBy is fetched with the list');
        $employee = $user->getEmployee();
        $this->assertFalse(
            $employee instanceof Proxy && !$employee->__isInitialized(),
            'decidedBy.employee is fetched with the list'
        );
        $this->assertSame(self::HR, $employee->getEmpNumber());
        $this->assertSame(1, (new ExceptionService())->getExceptionCount($filterParams));
    }

    public function testStatusTransitions(): void
    {
        $exception = $this->apply('2027-01-07');
        $this->actAs(self::HR);
        // HR cancels only an approved one
        $this->assertInvalid(fn () => (new ExceptionService())->cancel($exception->getId(), 'x', true), 'status', ExceptionService::TRANSITION_MESSAGE);
        $this->decide($exception->getId(), WfoException::STATUS_APPROVED_MAKEUP);
        // decided once
        $this->assertInvalid(fn () => $this->decide($exception->getId(), WfoException::STATUS_REJECTED, 'x'), 'status', ExceptionService::TRANSITION_MESSAGE);

        // the employee can't cancel an approved one
        $this->actAs(self::EMPLOYEE);
        $this->assertInvalid(fn () => (new ExceptionService())->cancel($exception->getId(), null, false), 'status', ExceptionService::TRANSITION_MESSAGE);

        $this->actAs(self::HR);
        $this->assertInvalid(fn () => (new ExceptionService())->cancel($exception->getId(), '  ', true), 'reason', ExceptionService::CANCEL_REASON_MESSAGE);
        $this->assertInvalid(
            fn () => (new ExceptionService())->cancel($exception->getId(), str_repeat('x', 1001), true),
            'reason',
            ExceptionService::CANCEL_REASON_LENGTH_MESSAGE
        );
        $cancelled = (new ExceptionService())->cancel($exception->getId(), 'Was in office', true);
        $this->assertSame(WfoException::STATUS_CANCELLED, $cancelled->getStatus());
        $this->assertSame('Was in office', $cancelled->getCancelReason());
        $this->assertInvalid(fn () => (new ExceptionService())->cancel($exception->getId(), 'again', true), 'status');
    }

    public function testEmployeeCancelsOnlyTheirOwnPending(): void
    {
        $exception = $this->apply('2027-01-07');
        $this->actAs(2);
        try {
            (new ExceptionService())->cancel($exception->getId(), null, false);
            $this->fail('RecordNotFoundException expected');
        } catch (RecordNotFoundException $e) {
            $this->assertTrue(true);
        }
        $this->actAs(self::EMPLOYEE);
        $cancelled = (new ExceptionService())->cancel($exception->getId(), null, false);
        $this->assertSame(WfoException::STATUS_CANCELLED, $cancelled->getStatus());
        $this->assertInvalid(fn () => (new ExceptionService())->cancel($exception->getId(), null, false), 'status');
    }

    public function testUpdatePendingChangesFieldsAndWritesHistory(): void
    {
        $id = $this->apply('2027-01-07', '2027-01-08')->getId();
        $updated = (new ExceptionService())->update(
            self::EMPLOYEE,
            $id,
            WfoException::CATEGORY_ILLNESS,
            ' Fever ',
            null
        );
        $this->assertSame(
            [WfoException::CATEGORY_ILLNESS, 'Fever', null, 'PENDING', '2027-01-07'],
            [
                $updated->getCategory(),
                $updated->getReason(),
                $updated->getMakeupDate(),
                $updated->getStatus(),
                $updated->getDate()->format('Y-m-d'),
            ]
        );
        $again = (new ExceptionService())->update(self::EMPLOYEE, $id, 'OTHER', 'Back', '2027-01-08');
        $this->assertSame('2027-01-08', $again->getMakeupDate()->format('Y-m-d'));

        $this->getEntityManager()->clear();
        $rows = $this->getEntityManager()->getRepository(WfoHistory::class)->findBy([], ['id' => 'ASC']);
        $this->assertSame(
            [WfoHistory::ACTION_CREATE, WfoHistory::ACTION_UPDATE, WfoHistory::ACTION_UPDATE],
            array_map(fn (WfoHistory $row) => $row->getAction(), $rows)
        );
        $this->assertSame('PERSONAL', $rows[1]->getOldValue()['category']);
        $this->assertSame('2027-01-08', $rows[1]->getOldValue()['makeupDate']);
        $this->assertSame('ILLNESS', $rows[1]->getNewValue()['category']);
        $this->assertSame('Fever', $rows[1]->getNewValue()['reason']);
        $this->assertNull($rows[1]->getNewValue()['makeupDate']);
    }

    public function testUpdateApprovedRefused(): void
    {
        $id = $this->apply('2027-01-07', '2027-01-08')->getId();
        $this->actAs(self::HR);
        $this->decide($id, WfoException::STATUS_APPROVED_MAKEUP);
        $this->actAs(self::EMPLOYEE);
        $this->assertInvalid(
            fn () => (new ExceptionService())->update(self::EMPLOYEE, $id, 'OTHER', 'x', null),
            'status',
            'Only a pending exception can be changed.'
        );
    }

    public function testUpdateOtherEmployeesExceptionNotFound(): void
    {
        $id = $this->apply('2027-01-07')->getId();
        $this->actAs(2);
        foreach ([2, self::EMPLOYEE] as $empNumber) {
            try {
                (new ExceptionService())->update($empNumber, $id, 'OTHER', 'x', null);
                $this->fail('RecordNotFoundException expected');
            } catch (RecordNotFoundException $e) {
                $this->assertTrue(true);
            }
        }
    }

    public function testUpdateValidatesMakeupDate(): void
    {
        $id = $this->apply('2027-01-07')->getId();
        $this->assertInvalid(
            fn () => (new ExceptionService())->update(self::EMPLOYEE, $id, 'OTHER', 'x', '2027-01-07'),
            'makeupDate',
            ExceptionService::MAKEUP_AFTER_MESSAGE
        );
        $this->assertInvalid(
            fn () => (new ExceptionService())->update(self::EMPLOYEE, $id, 'OTHER', 'x', '2027-01-09'),
            'makeupDate',
            ExceptionService::MAKEUP_NOT_WORK_DAY_MESSAGE
        );
        $this->assertInvalid(
            fn () => (new ExceptionService())->update(self::EMPLOYEE, $id, 'BAD', 'x', null),
            'category',
            ExceptionService::CATEGORY_MESSAGE
        );
        $this->assertInvalid(
            fn () => (new ExceptionService())->update(self::EMPLOYEE, $id, 'OTHER', ' ', null),
            'reason',
            ExceptionService::REASON_MESSAGE
        );
    }

    public function testUpdateMakeupDateExcludesItselfButNotOtherExceptions(): void
    {
        $a = $this->apply('2027-01-05', '2027-01-08')->getId();
        $this->apply('2027-01-07', '2027-01-13');
        $updated = (new ExceptionService())->update(self::EMPLOYEE, $a, 'OTHER', 'Same make-up', '2027-01-08');
        $this->assertSame('2027-01-08', $updated->getMakeupDate()->format('Y-m-d'));
        $this->assertInvalid(
            fn () => (new ExceptionService())->update(self::EMPLOYEE, $a, 'OTHER', 'Taken', '2027-01-13'),
            'makeupDate',
            ExceptionService::MAKEUP_TAKEN_MESSAGE
        );
    }

    public function testUpdateKeepsAnUnchangedMakeupDateEvenIfItBecameAHoliday(): void
    {
        $id = $this->apply('2027-01-07', '2027-01-08')->getId();
        $this->getEntityManager()->getConnection()->insert(
            'ohrm_holiday',
            ['description' => 'Late holiday', 'date' => '2027-01-08', 'recurring' => 0, 'length' => 0]
        );
        $updated = (new ExceptionService())->update(self::EMPLOYEE, $id, 'OTHER', 'Typo fixed', '2027-01-08');
        $this->assertSame('Typo fixed', $updated->getReason());
        $this->assertSame('2027-01-08', $updated->getMakeupDate()->format('Y-m-d'));
    }

    public function testUpdateOfAnExceptionRaisedByHrRefused(): void
    {
        $id = $this->apply('2027-01-07')->getId();
        $this->getEntityManager()->getConnection()->update('ohrm_wfo_exception', ['raised_by_hr' => 1], ['id' => $id]);
        $this->assertInvalid(
            fn () => (new ExceptionService())->update(self::EMPLOYEE, $id, 'OTHER', 'x', null),
            'status',
            ExceptionService::RAISED_BY_HR_MESSAGE
        );
    }

    public function testHistoryIsWritten(): void
    {
        $id = $this->apply('2027-01-07', '2027-01-08')->getId();
        $this->actAs(self::HR);
        $this->decide($id, WfoException::STATUS_APPROVED_MAKEUP);
        (new ExceptionService())->cancel($id, 'Was in office', true);

        $this->getEntityManager()->clear();
        $rows = $this->getEntityManager()->getRepository(WfoHistory::class)->findBy([], ['id' => 'ASC']);
        $this->assertSame(
            [
                [ExceptionService::HISTORY_ENTITY, $id, WfoHistory::ACTION_CREATE],
                [ExceptionService::HISTORY_ENTITY, $id, WfoHistory::ACTION_UPDATE],
                [ExceptionService::HISTORY_ENTITY, $id, WfoHistory::ACTION_UPDATE],
            ],
            array_map(fn (WfoHistory $row) => [$row->getEntity(), $row->getEntityId(), $row->getAction()], $rows)
        );
        $this->assertSame(self::EMPLOYEE, $rows[0]->getEmployee()->getEmpNumber());
        $this->assertNull($rows[0]->getOldValue());
        $this->assertSame('PENDING', $rows[0]->getNewValue()['status']);
        $this->assertSame('2027-01-08', $rows[0]->getNewValue()['makeupDate']);
        $this->assertSame('APPROVED_MAKEUP', $rows[1]->getNewValue()['status']);
        $this->assertSame('PENDING', $rows[1]->getOldValue()['status']);
        $this->assertSame('CANCELLED', $rows[2]->getNewValue()['status']);
        $this->assertSame('Was in office', $rows[2]->getNewValue()['cancelReason']);
    }

    public function testEachWriteEvaluatesTheEmployee(): void
    {
        $connection = $this->getEntityManager()->getConnection();
        $connection->executeStatement('DELETE FROM ohrm_wfo_day_result');
        $this->apply('2027-01-07');
        $this->assertGreaterThan(0, (int)$connection->fetchOne(
            'SELECT COUNT(*) FROM ohrm_wfo_day_result WHERE emp_number = ?',
            [self::EMPLOYEE]
        ));
    }

    public function testExceptionRefusedInsideApprovedPeriod(): void
    {
        $connection = $this->getEntityManager()->getConnection();
        $period = [
            'emp_number' => self::EMPLOYEE,
            'requested_from' => '2027-01-18',
            'requested_to' => '2027-01-22',
            'from_date' => '2027-01-18',
            'to_date' => '2027-01-22',
            'home_town' => 'Nagpur',
            'reason' => 'Family',
            'status' => WfoHometownRequest::STATUS_PENDING,
            'source' => WfoHometownRequest::SOURCE_EMPLOYEE,
            'created_at' => '2027-01-10 00:00:00',
        ];
        $connection->insert('ohrm_wfo_hometown_request', $period);
        // a pending period refuses nothing
        $pending = $this->apply('2027-01-19');
        (new ExceptionService())->cancel($pending->getId(), null, false);

        $connection->update('ohrm_wfo_hometown_request', ['status' => WfoHometownRequest::STATUS_APPROVED], ['emp_number' => self::EMPLOYEE]);
        $this->assertInvalid(fn () => $this->apply('2027-01-19'), 'date', ExceptionService::IN_HOMETOWN_MESSAGE);
        $this->actAs(self::HR);
        $this->assertInvalid(fn () => $this->apply('2027-01-21', null, self::EMPLOYEE, true), 'date', ExceptionService::IN_HOMETOWN_MESSAGE);
        $this->actAs(self::EMPLOYEE);
        $this->assertInvalid(
            fn () => $this->apply('2027-01-14', '2027-01-20'),
            'makeupDate',
            ExceptionService::MAKEUP_IN_HOMETOWN_MESSAGE
        );
        // outside it: fine
        $this->assertSame('2027-01-25', $this->apply('2027-01-14', '2027-01-25')->getMakeupDate()->format('Y-m-d'));
    }
}
