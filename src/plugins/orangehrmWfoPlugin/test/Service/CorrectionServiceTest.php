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
use DateTimeZone;
use OrangeHRM\Admin\Service\CompanyStructureService;
use OrangeHRM\Admin\Service\UserService;
use OrangeHRM\Core\Api\V2\Exception\ForbiddenException;
use OrangeHRM\Core\Api\V2\Exception\InvalidParamException;
use OrangeHRM\Core\Service\ConfigService;
use OrangeHRM\Core\Service\DateTimeHelperService;
use OrangeHRM\Entity\WfoCorrection;
use OrangeHRM\Entity\WfoHistory;
use OrangeHRM\Framework\Services;
use OrangeHRM\Pim\Service\EmployeeService;
use OrangeHRM\Tests\Util\KernelTestCase;
use OrangeHRM\Tests\Util\Mock\MockAuthUser;
use OrangeHRM\Tests\Util\Mock\MockCacheService;
use OrangeHRM\Tests\Util\TestDataService;
use OrangeHRM\Wfo\Service\CorrectionService;
use OrangeHRM\Wfo\Service\EvaluationService;
use RuntimeException;

/**
 * Fixture WfoEvaluation.yaml without employee 2's Tue 5 record: 2 misses Tue 5 and is present Thu 7. Now is
 * Fri 2027-01-29 23:30 in India (today = asOf = 2027-01-29): Tue 5 is a final VIOLATION. The auth user is
 * employee 6.
 * @group Wfo
 * @group Service
 */
class CorrectionServiceTest extends KernelTestCase
{
    public const NOW_UTC = '2027-01-29 18:00:00';

    protected function setUp(): void
    {
        $connection = $this->getEntityManager()->getConnection();
        EvaluationServiceTest::populate($connection);
        $connection->executeStatement('DELETE FROM ohrm_attendance_record WHERE id = 4');
        TestDataService::truncateSpecificTables([WfoHistory::class]);
        self::actAs($this, 6, self::NOW_UTC);
    }

    protected function tearDown(): void
    {
        EvaluationServiceTest::cleanUp($this->getEntityManager()->getConnection());
        TestDataService::truncateSpecificTables([WfoCorrection::class, WfoHistory::class]);
        parent::tearDown();
    }

    /**
     * Rebuilds the kernel: no user id, employee $empNumber logged in, the clock at $nowUtc
     */
    public static function actAs(KernelTestCase $test, int $empNumber, string $nowUtc): void
    {
        $authUser = $test->getMockBuilder(MockAuthUser::class)
            ->onlyMethods(['getUserId', 'getEmpNumber'])
            ->disableOriginalConstructor()
            ->getMock();
        $authUser->method('getUserId')->willReturn(null);
        $authUser->method('getEmpNumber')->willReturn($empNumber);
        $helper = $test->getMockBuilder(DateTimeHelperService::class)->onlyMethods(['getNow'])->getMock();
        $helper->method('getNow')->willReturn(new DateTime($nowUtc, new DateTimeZone('UTC')));
        $test->createKernelWithMockServices([
            Services::AUTH_USER => $authUser,
            Services::DATETIME_HELPER_SERVICE => $helper,
            Services::EMPLOYEE_SERVICE => new EmployeeService(),
            Services::COMPANY_STRUCTURE_SERVICE => new CompanyStructureService(),
            Services::USER_SERVICE => new UserService(),
            // the WFO emails queued after a write (EmailService and the links)
            Services::CONFIG_SERVICE => new ConfigService(),
            Services::CACHE => MockCacheService::getCache(),
        ]);
    }

    private function save(int $empNumber, string $date, bool $present = true, string $reason = 'Device down'): WfoCorrection
    {
        return (new CorrectionService())->save($empNumber, new DateTime($date), $present, $reason);
    }

    private function dayStatus(int $empNumber, string $date): string|false
    {
        return $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT status FROM ohrm_wfo_day_result WHERE emp_number = ? AND date = ?',
            [$empNumber, $date]
        );
    }

    private function periodStatus(int $empNumber, string $start): string|false
    {
        return $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT status FROM ohrm_wfo_period_result WHERE emp_number = ? AND period_start = ?',
            [$empNumber, $start]
        );
    }

    private function history(): array
    {
        $this->getEntityManager()->clear();
        return array_map(
            fn (WfoHistory $row) => [$row->getEntity(), $row->getEntityId(), $row->getAction()],
            $this->getEntityManager()->getRepository(WfoHistory::class)->findBy([], ['id' => 'ASC'])
        );
    }

    private function assertInvalid(callable $fn, string $param): void
    {
        try {
            $fn();
            $this->fail('InvalidParamException expected');
        } catch (InvalidParamException $e) {
            $this->assertArrayHasKey($param, $e->getErrorBag());
        }
    }

    /**
     * Review Focus 1: a correction on a final, already-violated day counts at once
     */
    public function testPresentOnAViolationDayIsAttendedManualAtOnce(): void
    {
        (new EvaluationService())->evaluate([2]);
        $this->assertSame('VIOLATION', $this->dayStatus(2, '2027-01-05'));
        $this->assertSame('VIOLATION', $this->periodStatus(2, '2027-01-04'));

        $this->save(2, '2027-01-05');

        $this->assertSame('ATTENDED_MANUAL', $this->dayStatus(2, '2027-01-05'));
        $this->assertSame('COMPLIANT', $this->periodStatus(2, '2027-01-04'));
    }

    public function testDeleteRestoresTheMiss(): void
    {
        $id = $this->save(2, '2027-01-05')->getId();
        $this->assertSame('ATTENDED_MANUAL', $this->dayStatus(2, '2027-01-05'));

        (new CorrectionService())->deleteCorrections([$id]);

        $this->assertSame('VIOLATION', $this->dayStatus(2, '2027-01-05'));
        $this->assertSame('VIOLATION', $this->periodStatus(2, '2027-01-04'));
        $this->assertNull($this->getEntityManager()->find(WfoCorrection::class, $id));
    }

    public function testNotPresentOverridesTheDevice(): void
    {
        $this->save(2, '2027-01-07', false);
        $this->assertSame('VIOLATION', $this->dayStatus(2, '2027-01-07'));
    }

    public function testSameDateReplacesTheCorrection(): void
    {
        $first = $this->save(2, '2027-01-05');
        $second = $this->save(2, '2027-01-05', false, 'Tapped by mistake');
        $this->assertSame($first->getId(), $second->getId());
        $this->getEntityManager()->clear();
        $stored = $this->getEntityManager()->find(WfoCorrection::class, $first->getId());
        $this->assertFalse($stored->isPresent());
        $this->assertSame('Tapped by mistake', $stored->getReason());
        $this->assertNotNull($stored->getUpdatedAt());
        $this->assertSame('VIOLATION', $this->dayStatus(2, '2027-01-05'));
    }

    public function testHistoryIsWritten(): void
    {
        $id = $this->save(2, '2027-01-05')->getId();
        $this->save(2, '2027-01-05', false, 'Tapped by mistake');
        (new CorrectionService())->deleteCorrections([$id]);

        $this->assertSame([
            [CorrectionService::HISTORY_ENTITY, $id, WfoHistory::ACTION_CREATE],
            [CorrectionService::HISTORY_ENTITY, $id, WfoHistory::ACTION_UPDATE],
            [CorrectionService::HISTORY_ENTITY, $id, WfoHistory::ACTION_DELETE],
        ], $this->history());
        $rows = $this->getEntityManager()->getRepository(WfoHistory::class)->findBy([], ['id' => 'ASC']);
        // stored as JSON: key order not kept
        $this->assertEquals(
            ['date' => '2027-01-05', 'present' => true, 'reason' => 'Device down'],
            $rows[0]->getNewValue()
        );
        $this->assertEquals(['date' => '2027-01-05', 'present' => false, 'reason' => 'Tapped by mistake'], $rows[1]->getNewValue());
        $this->assertNull($rows[2]->getNewValue());
    }

    public function testOwnRecordsAreRefused(): void
    {
        $correction = $this->save(2, '2027-01-05');
        self::actAs($this, 2, self::NOW_UTC);
        try {
            $this->save(2, '2027-01-07');
            $this->fail('ForbiddenException expected');
        } catch (ForbiddenException $e) {
            $this->assertSame('You can not change your own WFO records', $e->getMessage());
        }
        try {
            (new CorrectionService())->deleteCorrections([$correction->getId()]);
            $this->fail('ForbiddenException expected');
        } catch (ForbiddenException $e) {
            $this->assertNotNull($this->getEntityManager()->find(WfoCorrection::class, $correction->getId()));
        }
    }

    public function testFutureDateIsRefusedTodayIsNot(): void
    {
        $this->assertInvalid(fn () => $this->save(2, '2027-01-30'), 'date');
        $this->assertNotNull($this->save(2, '2027-01-29')->getId());
    }

    public function testReasonIsRequiredAndAtMost255(): void
    {
        $this->assertInvalid(fn () => $this->save(2, '2027-01-05', true, '   '), 'reason');
        $this->assertInvalid(fn () => $this->save(2, '2027-01-05', true, str_repeat('x', 256)), 'reason');
        $this->assertSame(str_repeat('x', 255), $this->save(2, '2027-01-05', true, str_repeat('x', 255))->getReason());
        $this->assertInvalid(fn () => $this->save(99, '2027-01-05'), 'empNumber');
    }

    public function testListByEmployeeAndDates(): void
    {
        $this->save(2, '2027-01-05');
        $this->save(2, '2027-01-12');
        $this->save(3, '2027-01-05');
        $service = new CorrectionService();
        $dates = fn (array $list) => array_map(fn (WfoCorrection $c) => $c->getDate()->format('Y-m-d'), $list);

        $this->assertSame(['2027-01-12', '2027-01-05'], $dates($service->getCorrections(2)));
        $this->assertSame(['2027-01-12'], $dates($service->getCorrections(2, new DateTime('2027-01-06'))));
        $this->assertSame(['2027-01-05'], $dates($service->getCorrections(2, null, new DateTime('2027-01-11'))));
    }

    public function testAFailedEvaluationDoesNotFailTheWrite(): void
    {
        $failing = $this->getMockBuilder(EvaluationService::class)->onlyMethods(['evaluate'])->getMock();
        $failing->method('evaluate')->willThrowException(new RuntimeException('engine broke'));
        $this->getContainer()->set(Services::WFO_EVALUATION_SERVICE, $failing);

        $id = $this->save(2, '2027-01-05')->getId();
        $this->assertNotNull($this->getEntityManager()->find(WfoCorrection::class, $id));
        (new CorrectionService())->deleteCorrections([$id]);
        $this->assertNull($this->getEntityManager()->find(WfoCorrection::class, $id));
    }
}
