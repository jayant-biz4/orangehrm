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

namespace OrangeHRM\Tests\Wfo\Mail;

use OrangeHRM\Entity\Mail;
use OrangeHRM\Entity\OAuthClient;
use OrangeHRM\Entity\User;
use OrangeHRM\Entity\WfoException;
use OrangeHRM\Entity\WfoHistory;
use OrangeHRM\Entity\WfoHometownNote;
use OrangeHRM\Entity\WfoHometownRequest;
use OrangeHRM\Entity\WfoRoleRule;
use OrangeHRM\Tests\Util\KernelTestCase;
use OrangeHRM\Tests\Util\TestDataService;
use OrangeHRM\Tests\Wfo\Service\CorrectionServiceTest;
use OrangeHRM\Tests\Wfo\Service\EvaluationServiceTest;
use OrangeHRM\Tests\Wfo\Service\ExceptionServiceTest;
use OrangeHRM\Wfo\Service\EvaluationService;
use OrangeHRM\Wfo\Service\HometownService;

/**
 * Fork patch (WFO)
 * Home-town emails to employee, WFO HR and managers (addendum 2026-12-29). Fixture WfoEvaluation.yaml: Cid (3)
 * is the employee and reports to Ben (2), who reports to Asha (1); Asha is a WFO Viewer, so she is Cid's DM.
 * Fay (6) is WFO HR. All have work emails (<name>@example.com).
 * @group Wfo
 * @group Mail
 */
class WfoHometownMailTest extends KernelTestCase
{
    private const HR = 6;
    private const EMPLOYEE = 3;

    protected function setUp(): void
    {
        $connection = $this->getEntityManager()->getConnection();
        EvaluationServiceTest::populate($connection);
        TestDataService::truncateSpecificTables([
            WfoHometownNote::class,
            WfoHometownRequest::class,
            WfoException::class,
            WfoHistory::class,
            WfoRoleRule::class,
            OAuthClient::class,
            User::class,
            Mail::class,
        ]);
        $connection->executeStatement('DELETE FROM hs_hr_emp_reportto');
        $connection->executeStatement(
            "INSERT IGNORE INTO ohrm_emp_reporting_method (reporting_method_id, reporting_method_name) VALUES (1, 'Direct')"
        );
        foreach ([1 => 'asha', 2 => 'ben', 3 => 'cid', 6 => 'fay'] as $emp => $name) {
            $connection->update('hs_hr_employee', ['emp_work_email' => "$name@example.com"], ['emp_number' => $emp]);
        }
        $essRoleId = $connection->fetchOne("SELECT id FROM ohrm_user_role WHERE name = 'ESS'");
        if ($essRoleId === false) {
            $connection->insert('ohrm_user_role', ['name' => 'ESS', 'display_name' => 'ESS', 'is_assignable' => 1, 'is_predefined' => 1]);
            $essRoleId = $connection->lastInsertId();
        }
        foreach ([1, 2, 3, 6] as $emp) {
            $connection->insert('ohrm_user', [
                'id' => $emp,
                'user_role_id' => $essRoleId,
                'emp_number' => $emp,
                'user_name' => "user$emp",
                'user_password' => 'x',
                'status' => 1,
                'deleted' => 0,
            ]);
        }
        $this->report(3, 2);
        $this->report(2, 1);
        $this->rule('HR', 6);
        $this->rule('VIEWER', 1);
        WfoExceptionMailTest::configureMail($connection);
        $connection->insert('hs_hr_config', ['name' => 'instance.base_url', 'value' => 'https://hr.example.com']);
        $this->actAs(self::EMPLOYEE);
        (new EvaluationService())->evaluate([self::EMPLOYEE]);
    }

    protected function tearDown(): void
    {
        $connection = $this->getEntityManager()->getConnection();
        $connection->executeStatement('DELETE FROM hs_hr_emp_reportto');
        $connection->executeStatement("DELETE FROM hs_hr_config WHERE name = 'instance.base_url'");
        EvaluationServiceTest::cleanUp($connection);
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
        parent::tearDown();
    }

    private function report(int $sub, int $sup): void
    {
        $this->getEntityManager()->getConnection()->insert('hs_hr_emp_reportto', [
            'erep_sub_emp_number' => $sub,
            'erep_sup_emp_number' => $sup,
            'erep_reporting_mode' => 1,
        ]);
    }

    private function rule(string $role, int $userId): void
    {
        $this->getEntityManager()->getConnection()->insert('ohrm_wfo_role_rule', [
            'role' => $role,
            'rule_type' => 'USER',
            'ref_id' => $userId,
            'created_at' => '2026-12-01 00:00:00',
        ]);
    }

    private function actAs(int $empNumber): void
    {
        CorrectionServiceTest::actAs($this, $empNumber, ExceptionServiceTest::NOW_UTC);
    }

    private function clearQueue(): void
    {
        $this->getEntityManager()->getConnection()->executeStatement('DELETE FROM ohrm_mail_queue');
    }

    private function data(string $from, string $to): array
    {
        return ['fromDate' => $from, 'toDate' => $to, 'homeTown' => 'Nagpur', 'reason' => 'Private family reason'];
    }

    private function apply(string $from, string $to): WfoHometownRequest
    {
        return (new HometownService())->apply(self::EMPLOYEE, $this->data($from, $to));
    }

    /**
     * @return array<string, string[]> recipient address => subjects, in queue order
     */
    private function subjectsByRecipient(): array
    {
        $result = [];
        foreach (WfoExceptionMailTest::queued($this) as $mail) {
            foreach ($mail['to'] as $to) {
                $result[$to][] = $mail['subject'];
            }
        }
        ksort($result);
        return $result;
    }

    public function testSubmittedMailsHrAndManagers(): void
    {
        $this->apply('2027-01-18', '2027-01-22');

        $mails = $this->subjectsByRecipient();
        $this->assertSame(['asha@example.com', 'ben@example.com', 'fay@example.com'], array_keys($mails));
        $managerMail = WfoExceptionMailTest::queued($this)[1];
        $this->assertSame(['ben@example.com'], $managerMail['to']);
        $this->assertStringContainsString('Nagpur', $managerMail['body']);
        $this->assertStringContainsString('18 Jan 2027', $managerMail['body']);
        $this->assertStringContainsString('https://hr.example.com/wfo/viewRequests?tab=hometown', $managerMail['body']);
        $this->assertStringNotContainsString('Private family reason', $managerMail['body']);
    }

    public function testManagerAlsoHrGetsOnlyHrMailOnSubmit(): void
    {
        $this->rule('HR', 2);
        $this->apply('2027-01-18', '2027-01-22');

        $mails = $this->subjectsByRecipient();
        $this->assertCount(1, $mails['ben@example.com']);
        // the HR mail, not the manager one
        $this->assertStringContainsString('applied for a home-town period', $mails['ben@example.com'][0]);
        $this->assertCount(3, WfoExceptionMailTest::queued($this));
    }

    public function testPerformerNeverMailed(): void
    {
        $this->report(3, 6);
        $this->actAs(self::HR);
        (new HometownService())->record(self::EMPLOYEE, $this->data('2027-01-25', '2027-01-29'), null);

        // the employee and the managers except Fay, who recorded it
        $this->assertSame(
            ['asha@example.com', 'ben@example.com', 'cid@example.com'],
            array_keys($this->subjectsByRecipient())
        );
    }

    public function testSentBackMailCarriesNote(): void
    {
        $request = $this->apply('2027-01-18', '2027-01-22');
        $this->clearQueue();
        $this->actAs(self::HR);
        (new HometownService())->sendBack($request->getId(), 'Please attach the <b>invoice</b>', null, null);

        $mails = WfoExceptionMailTest::queued($this);
        $this->assertCount(1, $mails);
        $this->assertSame(['cid@example.com'], $mails[0]['to']);
        $this->assertStringContainsString('Please attach the &lt;b&gt;invoice&lt;/b&gt;', $mails[0]['body']);
        $this->assertStringContainsString('https://hr.example.com/wfo/viewMyWfo', $mails[0]['body']);
    }

    public function testResubmittedMailToHr(): void
    {
        $request = $this->apply('2027-01-18', '2027-01-22');
        $this->actAs(self::HR);
        (new HometownService())->sendBack($request->getId(), 'Dates?', null, null);
        $this->clearQueue();
        $this->actAs(self::EMPLOYEE);
        (new HometownService())->resubmit($request->getId(), $this->data('2027-01-19', '2027-01-22'), 'Moved a day');

        $mails = WfoExceptionMailTest::queued($this);
        $this->assertCount(1, $mails);
        $this->assertSame(['fay@example.com'], $mails[0]['to']);
        $this->assertStringContainsString('Moved a day', $mails[0]['body']);
        $this->assertStringContainsString('19 Jan 2027', $mails[0]['body']);
        $this->assertStringContainsString('https://hr.example.com/wfo/viewRequests?tab=hometown', $mails[0]['body']);
    }

    public function testEmployeeCancelMailsHrAndManagers(): void
    {
        $request = $this->apply('2027-01-18', '2027-01-22');
        $this->clearQueue();
        (new HometownService())->cancel($request->getId(), null, false);

        $mails = $this->subjectsByRecipient();
        $this->assertSame(['asha@example.com', 'ben@example.com', 'fay@example.com'], array_keys($mails));
        $this->assertStringContainsString('cancelled', $mails['fay@example.com'][0]);
        $this->assertStringContainsString('cancelled', $mails['ben@example.com'][0]);
        // the employee is not mailed for their own cancel
        $this->assertArrayNotHasKey('cid@example.com', $mails);
    }

    public function testNoManagerMailOnSendBackOrResubmit(): void
    {
        $request = $this->apply('2027-01-18', '2027-01-22');
        $this->clearQueue();
        $this->actAs(self::HR);
        (new HometownService())->sendBack($request->getId(), 'Dates?', null, null);
        $this->assertSame(['cid@example.com'], array_keys($this->subjectsByRecipient()));

        $this->clearQueue();
        $this->actAs(self::EMPLOYEE);
        (new HometownService())->resubmit($request->getId(), $this->data('2027-01-18', '2027-01-22'), 'Same');
        $this->assertSame(['fay@example.com'], array_keys($this->subjectsByRecipient()));
    }

    public function testManagersAreToldTheRightEventForEachAction(): void
    {
        $managerSubjects = function (): array {
            $subjects = $this->subjectsByRecipient()['ben@example.com'] ?? [];
            $this->clearQueue();
            return $subjects;
        };
        $service = new HometownService();

        $first = $this->apply('2027-01-18', '2027-01-22');
        $this->assertStringContainsString('applied for a home-town period', $managerSubjects()[0]);

        $this->actAs(self::HR);
        $service->decide($first->getId(), WfoHometownRequest::STATUS_APPROVED, null, null, null, null);
        $subjects = $managerSubjects();
        $this->assertCount(1, $subjects);
        $this->assertStringContainsString('approved', $subjects[0]);

        $service->cancel($first->getId(), 'Wrong dates', true);
        $this->assertStringContainsString('cancelled', $managerSubjects()[0]);

        $service->record(self::EMPLOYEE, $this->data('2027-01-25', '2027-01-29'), null);
        $this->assertStringContainsString('recorded', $managerSubjects()[0]);

        $this->actAs(self::EMPLOYEE);
        $second = $this->apply('2027-02-01', '2027-02-05');
        $this->clearQueue();
        $this->actAs(self::HR);
        $service->decide($second->getId(), WfoHometownRequest::STATUS_REJECTED, 'No', null, null, null);
        $this->assertStringContainsString('rejected', $managerSubjects()[0]);

        $this->actAs(self::EMPLOYEE);
        $third = $this->apply('2027-01-11', '2027-01-15');
        $this->clearQueue();
        $this->actAs(self::HR);
        $service->decide($third->getId(), WfoHometownRequest::STATUS_APPROVED, null, null, null, null);
        $this->clearQueue();
        $service->endEarly($third->getId(), '2027-01-13', null);
        $this->assertStringContainsString('ended early', $managerSubjects()[0]);
    }

    public function testNoMailToATerminatedManager(): void
    {
        WfoExceptionMailTest::terminate($this, 2);
        try {
            $this->actAs(self::EMPLOYEE);
            $this->apply('2027-01-18', '2027-01-22');

            $this->assertSame(['asha@example.com', 'fay@example.com'], array_keys($this->subjectsByRecipient()));
        } finally {
            WfoExceptionMailTest::unterminate($this->getEntityManager()->getConnection());
        }
    }

    public function testManagerAlsoHrGetsOnlyHrMailOnEmployeeCancel(): void
    {
        $this->rule('HR', 2);
        $request = $this->apply('2027-01-18', '2027-01-22');
        $this->clearQueue();
        (new HometownService())->cancel($request->getId(), null, false);

        $mails = array_values(array_filter(
            WfoExceptionMailTest::queued($this),
            fn (array $mail) => $mail['to'] === ['ben@example.com']
        ));
        $this->assertCount(1, $mails);
        // the HR mail says no decision is needed; the manager mail does not
        $this->assertStringContainsString('No decision is needed', $mails[0]['body']);
    }
}
