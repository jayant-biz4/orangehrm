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
use OrangeHRM\Config\Config;
use OrangeHRM\Core\Api\V2\Exception\InvalidParamException;
use OrangeHRM\Core\Api\V2\Exception\RecordNotFoundException;
use OrangeHRM\Core\Service\DateTimeHelperService;
use OrangeHRM\Entity\Employee;
use OrangeHRM\Entity\JobTitle;
use OrangeHRM\Entity\User;
use OrangeHRM\Entity\WfoAssignment;
use OrangeHRM\Entity\WfoHistory;
use OrangeHRM\Entity\WfoJobTitleDefault;
use OrangeHRM\Entity\WfoPolicy;
use OrangeHRM\Entity\WfoPolicyVersion;
use OrangeHRM\Framework\Services;
use OrangeHRM\Tests\Util\KernelTestCase;
use OrangeHRM\Tests\Util\Mock\MockAuthUser;
use OrangeHRM\Tests\Util\TestDataService;
use OrangeHRM\Wfo\Service\PolicyService;

/**
 * Today is 2026-12-12. Policies in WfoPolicies.yaml: 1 Standard, 2 Managers, 3 Remote (all inactive, no versions)
 *
 * @group Wfo
 * @group Service
 */
class PolicyServiceTest extends KernelTestCase
{
    private PolicyService $service;

    protected function setUp(): void
    {
        TestDataService::populate(
            Config::get(Config::PLUGINS_DIR) . '/orangehrmWfoPlugin/test/fixtures/WfoPolicies.yaml'
        );
        TestDataService::truncateSpecificTables([WfoHistory::class]);
        $authUser = $this->getMockBuilder(MockAuthUser::class)
            ->onlyMethods(['getUserId'])
            ->disableOriginalConstructor()
            ->getMock();
        $authUser->method('getUserId')->willReturn(1);
        $helper = $this->getMockBuilder(DateTimeHelperService::class)
            ->onlyMethods(['getNow'])
            ->getMock();
        $helper->method('getNow')->willReturn(new DateTime('2026-12-12 10:00:00', new DateTimeZone('UTC')));
        $this->createKernelWithMockServices([
            Services::AUTH_USER => $authUser,
            Services::DATETIME_HELPER_SERVICE => $helper,
        ]);
        $this->service = new PolicyService();
        $this->setDefaultConfig('');
    }

    private function setDefaultConfig(string $value): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            "UPDATE hs_hr_config SET value = :value WHERE name = 'wfo.default_policy'",
            ['value' => $value]
        );
    }

    protected function tearDown(): void
    {
        $this->setDefaultConfig('');
        TestDataService::truncateSpecificTables([
            WfoJobTitleDefault::class,
            WfoAssignment::class,
            WfoPolicyVersion::class,
            WfoPolicy::class,
            WfoHistory::class,
            User::class,
            Employee::class,
            JobTitle::class,
        ]);
    }

    private function save(int $policyId, string $period, string $type, int $days, string $from): WfoPolicyVersion
    {
        return $this->service->saveVersion($policyId, $period, $type, $days, new DateTime($from));
    }

    private function assertInvalid(callable $fn): void
    {
        try {
            $fn();
            $this->fail('InvalidParamException expected');
        } catch (InvalidParamException $e) {
            $this->assertTrue(true);
        }
    }

    private function historyCount(string $entity, string $action): int
    {
        return count($this->getEntityManager()->getRepository(WfoHistory::class)
            ->findBy(['entity' => $entity, 'action' => $action]));
    }

    public function testSaveValidVersion(): void
    {
        $version = $this->save(1, 'W', 'FIXED', 2, '2027-01-04');
        $this->assertNotNull($version->getId());
        $this->assertEquals(2, $version->getRequiredDays());
        $this->assertEquals(1, $version->getCreatedBy()->getId());
        $this->assertEquals(1, $this->historyCount('policy_version', WfoHistory::ACTION_CREATE));
    }

    public function testFixedMustBeWeeklyWithDaysOneToSeven(): void
    {
        $this->assertInvalid(fn () => $this->save(1, 'M', 'FIXED', 2, '2027-01-01'));
        $this->assertInvalid(fn () => $this->save(1, 'W', 'FIXED', 8, '2027-01-04'));
        $this->assertInvalid(fn () => $this->save(1, 'W', 'FIXED', 0, '2027-01-04'));
    }

    public function testFlexLimitsPerPeriod(): void
    {
        $this->save(1, 'W', 'FLEX', 7, '2027-01-04');
        $this->assertInvalid(fn () => $this->save(1, 'W', 'FLEX', 8, '2027-01-11'));
        $this->save(1, 'M', 'FLEX', 31, '2027-02-01');
        $this->assertInvalid(fn () => $this->save(1, 'M', 'FLEX', 32, '2027-03-01'));
        $this->save(1, 'Q', 'FLEX', 92, '2027-04-01');
        $this->assertInvalid(fn () => $this->save(1, 'Q', 'FLEX', 93, '2027-07-01'));
    }

    public function testBlockNeedsMonthlyOrQuarterlyAndMinDays(): void
    {
        $this->assertInvalid(fn () => $this->save(3, 'W', 'BLOCK', 5, '2027-01-04'));
        $this->assertInvalid(fn () => $this->save(3, 'Q', 'BLOCK', 4, '2027-01-01'));
        $version = $this->save(3, 'Q', 'BLOCK', 5, '2027-01-01');
        $this->assertEquals('BLOCK', $version->getScheduleType());
    }

    public function testEffectiveFromMustBePeriodStart(): void
    {
        $this->assertInvalid(fn () => $this->save(1, 'W', 'FIXED', 2, '2027-01-05'));
        $this->assertInvalid(fn () => $this->save(1, 'M', 'FLEX', 2, '2027-01-02'));
        $this->assertInvalid(fn () => $this->save(1, 'Q', 'FLEX', 2, '2027-02-01'));
    }

    public function testDuplicateEffectiveFromAndUnknownPolicy(): void
    {
        $this->save(1, 'W', 'FIXED', 2, '2027-01-04');
        $this->assertInvalid(fn () => $this->save(1, 'W', 'FIXED', 3, '2027-01-04'));
        $this->expectException(RecordNotFoundException::class);
        $this->save(99, 'W', 'FIXED', 2, '2027-01-04');
    }

    public function testPastVersionOnlyAllowedAsFirst(): void
    {
        $this->save(1, 'W', 'FIXED', 2, '2026-12-07');
        $this->assertInvalid(fn () => $this->save(1, 'W', 'FIXED', 3, '2026-11-30'));
    }

    public function testDeleteFutureVersionOnly(): void
    {
        $past = $this->save(1, 'W', 'FIXED', 2, '2026-12-07');
        $future = $this->save(1, 'W', 'FIXED', 3, '2027-01-04');
        $this->assertInvalid(fn () => $this->service->deleteVersion(1, $past->getId()));
        $futureId = $future->getId();
        $this->service->deleteVersion(1, $futureId);
        $this->assertNull($this->getEntityManager()->find(WfoPolicyVersion::class, $futureId));
        $this->assertEquals(1, $this->historyCount('policy_version', WfoHistory::ACTION_DELETE));
    }

    public function testCannotDeleteLastVersionOfActivePolicy(): void
    {
        $future = $this->save(1, 'W', 'FIXED', 3, '2027-01-04');
        $this->service->setActive(1, true);
        $this->assertInvalid(fn () => $this->service->deleteVersion(1, $future->getId()));
    }

    public function testActivateNeedsVersion(): void
    {
        $this->assertInvalid(fn () => $this->service->setActive(1, true));
        $this->save(1, 'W', 'FIXED', 2, '2027-01-04');
        $this->service->setActive(1, true);
        $this->assertTrue($this->getEntityManager()->find(WfoPolicy::class, 1)->isActive());
        $this->service->setActive(1, false);
        $this->assertFalse($this->getEntityManager()->find(WfoPolicy::class, 1)->isActive());
        $this->assertEquals(2, $this->historyCount('policy', WfoHistory::ACTION_UPDATE));
    }

    public function testCreateUpdatePolicyNamesUnique(): void
    {
        $policy = $this->service->createPolicy('  Night shift ', 'desc');
        $this->assertEquals('Night shift', $policy->getName());
        $this->assertFalse($policy->isActive());
        $this->assertEquals(1, $this->historyCount('policy', WfoHistory::ACTION_CREATE));
        $this->assertInvalid(fn () => $this->service->createPolicy('Standard', null));
        $this->assertInvalid(fn () => $this->service->updatePolicy($policy->getId(), 'Managers', null));
        $this->service->updatePolicy($policy->getId(), 'Night shift', 'new');
        $this->assertEquals('new', $policy->getDescription());
    }

    public function testDeletePolicyInUseIsRejected(): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            "INSERT INTO ohrm_wfo_assignment (emp_number, policy_id, effective_from, created_at) VALUES (1, 1, '2026-12-07', NOW())"
        );
        $this->assertInvalid(fn () => $this->service->deletePolicy(1));
    }

    public function testDeleteUnusedPolicyRemovesItsVersions(): void
    {
        $this->save(2, 'W', 'FIXED', 2, '2027-01-04');
        $this->service->deletePolicy(2);
        $this->assertNull($this->getEntityManager()->find(WfoPolicy::class, 2));
        $this->assertCount(0, $this->getEntityManager()->getRepository(WfoPolicyVersion::class)->findAll());
        $this->assertEquals(1, $this->historyCount('policy', WfoHistory::ACTION_DELETE));
    }

    public function testJobTitleDefaultSetChangeAndRemove(): void
    {
        $this->save(1, 'W', 'FIXED', 2, '2027-01-04');
        $this->save(2, 'W', 'FIXED', 3, '2027-01-04');
        $this->service->setActive(1, true);
        $this->service->setActive(2, true);

        $this->service->setJobTitleDefault(1, 1);
        $em = $this->getEntityManager();
        $this->assertEquals(1, $em->getRepository(WfoJobTitleDefault::class)->findOneBy(['jobTitle' => 1])->getPolicy()->getId());
        $this->assertEquals(1, $this->historyCount('job_title_default', WfoHistory::ACTION_CREATE));

        $this->service->setJobTitleDefault(1, 2);
        $em->clear();
        $this->assertEquals(2, $em->getRepository(WfoJobTitleDefault::class)->findOneBy(['jobTitle' => 1])->getPolicy()->getId());
        $this->assertEquals(1, $this->historyCount('job_title_default', WfoHistory::ACTION_UPDATE));

        $this->service->setJobTitleDefault(1, null);
        $em->clear();
        $this->assertCount(0, $em->getRepository(WfoJobTitleDefault::class)->findAll());
        $this->assertEquals(1, $this->historyCount('job_title_default', WfoHistory::ACTION_DELETE));
        // removing a default that isn't set is a no-op
        $this->service->setJobTitleDefault(1, null);
        $this->assertEquals(1, $this->historyCount('job_title_default', WfoHistory::ACTION_DELETE));
    }

    public function testJobTitleDefaultNeedsActivePolicyAndLiveJobTitle(): void
    {
        $this->assertInvalid(fn () => $this->service->setJobTitleDefault(1, 1));
        $this->save(1, 'W', 'FIXED', 2, '2027-01-04');
        $this->service->setActive(1, true);
        $this->assertInvalid(fn () => $this->service->setJobTitleDefault(3, 1));
        $this->assertInvalid(fn () => $this->service->setJobTitleDefault(99, 1));
        $this->assertInvalid(fn () => $this->service->setJobTitleDefault(1, 99));
    }

    public function testPolicyWithJobTitleDefaultIsInUse(): void
    {
        $this->save(1, 'W', 'FIXED', 2, '2027-01-04');
        $this->service->setActive(1, true);
        $this->service->setJobTitleDefault(1, 1);
        $this->assertInvalid(fn () => $this->service->deletePolicy(1));
    }

    public function testUpdatePolicyWithInvalidActivationChangesNothing(): void
    {
        $this->assertInvalid(fn () => $this->service->updatePolicy(1, 'Renamed', 'x', true));
        $this->getEntityManager()->clear();
        $this->assertEquals('Standard', $this->getEntityManager()->find(WfoPolicy::class, 1)->getName());
        $this->assertEquals(0, $this->historyCount('policy', WfoHistory::ACTION_UPDATE));
    }

    public function testUpdatePolicyRenamesAndActivatesTogether(): void
    {
        $this->save(1, 'W', 'FIXED', 2, '2027-01-04');
        $policy = $this->service->updatePolicy(1, 'Renamed', null, true);
        $this->assertEquals('Renamed', $policy->getName());
        $this->assertTrue($policy->isActive());
        $this->assertEquals(1, $this->historyCount('policy', WfoHistory::ACTION_UPDATE));
    }

    public function testCannotDeactivateJobTitleDefaultPolicy(): void
    {
        $this->save(1, 'W', 'FIXED', 2, '2027-01-04');
        $this->service->setActive(1, true);
        $this->service->setJobTitleDefault(1, 1);
        $this->assertInvalid(fn () => $this->service->setActive(1, false));
        $this->assertInvalid(fn () => $this->service->updatePolicy(1, 'Standard', null, false));
        $this->assertTrue($this->getEntityManager()->find(WfoPolicy::class, 1)->isActive());
        $this->service->setJobTitleDefault(1, null);
        $this->service->setActive(1, false);
        $this->assertFalse($this->getEntityManager()->find(WfoPolicy::class, 1)->isActive());
    }

    public function testDefaultPolicyNoneExemptOrActivePolicy(): void
    {
        $this->assertEquals(['set' => false, 'policy' => null], $this->service->getDefaultPolicy());

        $this->service->setDefaultPolicy(null, true);
        $this->assertEquals(['set' => true, 'policy' => null], $this->service->getDefaultPolicy());

        // only an active policy
        $this->assertInvalid(fn () => $this->service->setDefaultPolicy(1, false));
        $this->save(1, 'W', 'FIXED', 2, '2027-01-04');
        $this->service->setActive(1, true);
        $this->service->setDefaultPolicy(1, false);
        $this->assertEquals(1, $this->service->getDefaultPolicy()['policy']->getId());

        $this->assertInvalid(fn () => $this->service->setDefaultPolicy(1, true));
        $this->service->setDefaultPolicy(null, false);
        $this->assertFalse($this->service->getDefaultPolicy()['set']);
    }

    public function testDefaultPolicyChangesAreAudited(): void
    {
        $this->service->setDefaultPolicy(null, true);
        $this->service->setDefaultPolicy(null, true);
        $history = $this->getEntityManager()->getRepository(WfoHistory::class)
            ->findBy(['entity' => PolicyService::HISTORY_DEFAULT_POLICY]);
        $this->assertCount(1, $history);
        $this->assertEquals(['default' => ''], $history[0]->getOldValue());
        $this->assertEquals(['default' => 'exempt'], $history[0]->getNewValue());
        $this->assertEquals(1, $history[0]->getUser()->getId());
    }

    public function testDefaultPolicyCanNotBeDeactivatedOrDeleted(): void
    {
        $this->save(1, 'W', 'FIXED', 2, '2027-01-04');
        $this->service->setActive(1, true);
        $this->service->setDefaultPolicy(1, false);
        $this->assertInvalid(fn () => $this->service->setActive(1, false));
        $this->assertInvalid(fn () => $this->service->updatePolicy(1, 'Standard', null, false));
        $this->assertInvalid(fn () => $this->service->deletePolicy(1));
        $this->assertNotNull($this->getEntityManager()->find(WfoPolicy::class, 1));

        $this->service->setDefaultPolicy(null, false);
        $this->service->setActive(1, false);
        $this->assertFalse($this->getEntityManager()->find(WfoPolicy::class, 1)->isActive());
    }

    public function testVersionDateComparedAsLocalDate(): void
    {
        // today (Asia/Kolkata) is 2026-12-12; a version dated today must be deletable even with a time part
        $this->save(1, 'W', 'FIXED', 2, '2026-12-07');
        $version = $this->save(1, 'M', 'FLEX', 3, '2027-01-01');
        $this->service->deleteVersion(1, $version->getId());
        $this->assertCount(1, $this->getEntityManager()->getRepository(WfoPolicyVersion::class)->findAll());
    }
}
