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

use DateTime;
use Doctrine\DBAL\Connection;
use OrangeHRM\Core\Service\ConfigService;
use OrangeHRM\Entity\EmailConfiguration;
use OrangeHRM\Entity\Mail;
use OrangeHRM\Entity\OAuthClient;
use OrangeHRM\Entity\User;
use OrangeHRM\Entity\WfoException;
use OrangeHRM\Entity\WfoHistory;
use OrangeHRM\Entity\WfoRoleRule;
use OrangeHRM\Framework\ServiceContainer;
use OrangeHRM\Framework\Services;
use OrangeHRM\Installer\Migration\Fork\Wfo\SchemaUpdate;
use OrangeHRM\Tests\Util\KernelTestCase;
use OrangeHRM\Tests\Util\Mock\MockCacheService;
use OrangeHRM\Tests\Util\TestDataService;
use OrangeHRM\Tests\Wfo\Service\CorrectionServiceTest;
use OrangeHRM\Tests\Wfo\Service\EvaluationServiceTest;
use OrangeHRM\Tests\Wfo\Service\ExceptionServiceTest;
use OrangeHRM\Wfo\Service\EvaluationService;
use OrangeHRM\Wfo\Service\ExceptionService;

/**
 * Exception emails (FR-10.1, 10.2, plan ruling 5). Fixture WfoEvaluation.yaml (see ExceptionServiceTest); here
 * employee 3 (Cid) applies and employee 6 (Fay) is WFO HR. WFO HR resolves to: 1 (Asha) through a sub-unit rule
 * and a job-title rule, 6 through a user rule, 2 through a user rule but without a work email, and 5 through a
 * user rule on a deleted user.
 * @group Wfo
 * @group Mail
 */
class WfoExceptionMailTest extends KernelTestCase
{
    private const HR = 6;
    private const EMPLOYEE = 3;

    protected function setUp(): void
    {
        $connection = $this->getEntityManager()->getConnection();
        EvaluationServiceTest::populate($connection);
        TestDataService::truncateSpecificTables([
            WfoException::class,
            WfoHistory::class,
            WfoRoleRule::class,
            OAuthClient::class,
            User::class,
            Mail::class,
        ]);
        foreach ([1 => 'asha@example.com', 3 => 'cid@example.com', 5 => 'esha@example.com', 6 => 'fay@example.com'] as $emp => $email) {
            $connection->update('hs_hr_employee', ['emp_work_email' => $email], ['emp_number' => $emp]);
        }
        $essRoleId = $connection->fetchOne("SELECT id FROM ohrm_user_role WHERE name = 'ESS'");
        if ($essRoleId === false) {
            $connection->insert('ohrm_user_role', ['name' => 'ESS', 'display_name' => 'ESS', 'is_assignable' => 1, 'is_predefined' => 1]);
            $essRoleId = $connection->lastInsertId();
        }
        foreach ([1 => 1, 2 => 2, 3 => 3, 5 => 5, 6 => 6] as $id => $emp) {
            $connection->insert('ohrm_user', [
                'id' => $id,
                'user_role_id' => $essRoleId,
                'emp_number' => $emp,
                'user_name' => "user$id",
                'user_password' => 'x',
                'status' => 1,
                'deleted' => $id === 5 ? 1 : 0,
            ]);
        }
        $rules = [['SUBUNIT', 2], ['JOB_TITLE', 1], ['USER', 6], ['USER', 2], ['USER', 5]];
        foreach ($rules as [$type, $refId]) {
            $connection->insert('ohrm_wfo_role_rule', [
                'role' => 'HR',
                'rule_type' => $type,
                'ref_id' => $refId,
                'created_at' => '2026-12-01 00:00:00',
            ]);
        }
        self::configureMail($connection);
        $this->actAs(self::EMPLOYEE);
        (new EvaluationService())->evaluate([self::EMPLOYEE]);
    }

    protected function tearDown(): void
    {
        $connection = $this->getEntityManager()->getConnection();
        EvaluationServiceTest::cleanUp($connection);
        self::unterminate($connection);
        self::unconfigureMail($connection);
        TestDataService::truncateSpecificTables([
            WfoException::class,
            WfoHistory::class,
            WfoRoleRule::class,
            User::class,
            Mail::class,
        ]);
        parent::tearDown();
    }

    /**
     * Mail is configured (SMTP) and the WFO email rows are seeded
     */
    public static function configureMail(Connection $connection): void
    {
        TestDataService::truncateSpecificTables([EmailConfiguration::class]);
        $connection->insert('ohrm_email_configuration', [
            'id' => 1,
            'mail_type' => 'smtp',
            'sent_as' => 'wfo@example.com',
            'smtp_host' => 'localhost',
            'smtp_port' => 25,
            'smtp_auth_type' => 'none',
            'smtp_security_type' => 'none',
        ]);
        (new SchemaUpdate($connection))->seedEmails();
    }

    /**
     * For kernels built without CorrectionServiceTest::actAs: the config and cache services that EmailService
     * and the links need
     */
    public static function addMailServices(): void
    {
        ServiceContainer::getContainer()->set(Services::CONFIG_SERVICE, new ConfigService());
        ServiceContainer::getContainer()->set(Services::CACHE, MockCacheService::getCache());
    }

    /**
     * The employee left on Sun 2027-01-10; unterminate() undoes it
     */
    public static function terminate(KernelTestCase $test, int $empNumber): void
    {
        $connection = $test->getEntityManager()->getConnection();
        $connection->executeStatement('INSERT IGNORE INTO ohrm_emp_termination_reason (id, name) VALUES (1, \'Other\')');
        $connection->insert('ohrm_emp_termination', [
            'emp_number' => $empNumber,
            'reason_id' => 1,
            'termination_date' => '2027-01-10',
        ]);
        $connection->update(
            'hs_hr_employee',
            ['termination_id' => $connection->lastInsertId()],
            ['emp_number' => $empNumber]
        );
        $test->getEntityManager()->clear();
    }

    public static function unterminate(Connection $connection): void
    {
        $connection->executeStatement('UPDATE hs_hr_employee SET termination_id = NULL');
        $connection->executeStatement('DELETE FROM ohrm_emp_termination');
    }

    public static function unconfigureMail(Connection $connection): void
    {
        TestDataService::truncateSpecificTables([EmailConfiguration::class]);
    }

    /**
     * @return array<int, array{to: string[], subject: string, body: string}>
     */
    public static function queued(KernelTestCase $test): array
    {
        $test->getEntityManager()->clear();
        return array_map(
            fn (Mail $mail) => ['to' => $mail->getToList(), 'subject' => $mail->getSubject(), 'body' => $mail->getBody()],
            $test->getEntityManager()->getRepository(Mail::class)->findBy([], ['id' => 'ASC'])
        );
    }

    /**
     * @return string[]
     */
    private function queuedTo(): array
    {
        $to = array_merge(...array_column(self::queued($this), 'to'));
        sort($to);
        return $to;
    }

    private function actAs(int $empNumber): void
    {
        CorrectionServiceTest::actAs($this, $empNumber, ExceptionServiceTest::NOW_UTC);
    }

    private function data(): array
    {
        return [
            'date' => new DateTime('2027-01-07'),
            'category' => WfoException::CATEGORY_PERSONAL,
            'reason' => 'Doctor visit',
            'makeupDate' => new DateTime('2027-01-08'),
        ];
    }

    private function apply(): WfoException
    {
        return (new ExceptionService())->apply(self::EMPLOYEE, $this->data(), false);
    }

    private function clearQueue(): void
    {
        $this->getEntityManager()->getConnection()->executeStatement('DELETE FROM ohrm_mail_queue');
    }

    public function testSubmittedGoesToWfoHrOncePerEmployeeWithAWorkEmail(): void
    {
        $this->apply();

        $this->assertSame(['asha@example.com', 'fay@example.com'], $this->queuedTo());
        $mail = self::queued($this)[0];
        $this->assertStringContainsString('Cid Absent', $mail['subject']);
        $this->assertStringContainsString('7 Jan 2027', $mail['body']);
        $this->assertStringContainsString('Doctor visit', $mail['body']);
        $this->assertStringContainsString('8 Jan 2027', $mail['body']);
    }

    public function testSubjectIsPlainText(): void
    {
        $this->getEntityManager()->getConnection()
            ->update('hs_hr_employee', ['emp_lastname' => "D'Souza & Co"], ['emp_number' => self::EMPLOYEE]);
        $this->getEntityManager()->clear();

        $this->apply();

        $this->assertStringContainsString("Cid D'Souza & Co", self::queued($this)[0]['subject']);
    }

    public function testSubmittedByHrSkipsTheActingHr(): void
    {
        $this->actAs(self::HR);
        (new ExceptionService())->raise(self::EMPLOYEE, $this->data(), null, null, null);

        $this->assertSame(['asha@example.com'], $this->queuedTo());
    }

    public function testRaisedAndDecidedAlsoTellsTheEmployee(): void
    {
        $this->actAs(self::HR);
        (new ExceptionService())->raise(
            self::EMPLOYEE,
            $this->data(),
            WfoException::STATUS_APPROVED_WAIVED,
            null,
            null
        );

        $this->assertSame(['asha@example.com', 'cid@example.com'], $this->queuedTo());
    }

    public function testDecidedGoesToTheEmployee(): void
    {
        $exception = $this->apply();
        $this->clearQueue();
        $this->actAs(self::HR);
        (new ExceptionService())->decide(
            $exception->getId(),
            WfoException::STATUS_REJECTED,
            'Not a <b>valid</b> reason',
            null
        );

        $mails = self::queued($this);
        $this->assertCount(1, $mails);
        $this->assertSame(['cid@example.com'], $mails[0]['to']);
        $this->assertStringContainsString('Rejected', $mails[0]['subject']);
        $this->assertStringContainsString('Not a &lt;b&gt;valid&lt;/b&gt; reason', $mails[0]['body']);
        $this->assertStringContainsString('7 Jan 2027', $mails[0]['body']);
    }

    public function testHrCancelGoesToTheEmployeeAndOwnCancelSendsNothing(): void
    {
        $exception = $this->apply();
        $this->clearQueue();
        (new ExceptionService())->cancel($exception->getId(), null, false);
        $this->assertSame([], self::queued($this));

        $exception = $this->apply();
        $this->actAs(self::HR);
        (new ExceptionService())->decide($exception->getId(), WfoException::STATUS_APPROVED_MAKEUP, null, null);
        $this->clearQueue();
        (new ExceptionService())->cancel($exception->getId(), 'Posted to a client', true);

        $mails = self::queued($this);
        $this->assertCount(1, $mails);
        $this->assertSame(['cid@example.com'], $mails[0]['to']);
        $this->assertStringContainsString('Cancelled', $mails[0]['subject']);
        $this->assertStringContainsString('Posted to a client', $mails[0]['body']);
    }

    public function testNoDecisionMailToATerminatedEmployee(): void
    {
        $exception = $this->apply();
        $this->clearQueue();
        self::terminate($this, self::EMPLOYEE);
        $this->actAs(self::HR);
        (new ExceptionService())->decide($exception->getId(), WfoException::STATUS_REJECTED, 'No', null);

        $this->assertSame([], self::queued($this));
    }

    public function testNoMailConfiguredQueuesNothing(): void
    {
        self::unconfigureMail($this->getEntityManager()->getConnection());

        $exception = $this->apply();

        $this->assertSame(WfoException::STATUS_PENDING, $exception->getStatus());
        $this->assertSame([], self::queued($this));
    }

    public function testFailureToQueueDoesNotFailTheWrite(): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            "UPDATE ohrm_email_processor SET class_name = 'OrangeHRM\\\\Wfo\\\\Mail\\\\Missing'
             WHERE email_id IN (SELECT id FROM ohrm_email WHERE name LIKE 'wfo.%')"
        );

        try {
            $exception = $this->apply();
        } finally {
            $this->getEntityManager()->getConnection()->executeStatement(
                "UPDATE ohrm_email_processor SET class_name = 'OrangeHRM\\\\Wfo\\\\Mail\\\\WfoMailProcessor'
                 WHERE email_id IN (SELECT id FROM ohrm_email WHERE name LIKE 'wfo.%')"
            );
        }

        $this->getEntityManager()->clear();
        $this->assertNotNull($this->getEntityManager()->find(WfoException::class, $exception->getId()));
        $this->assertSame([], self::queued($this));
    }
}
