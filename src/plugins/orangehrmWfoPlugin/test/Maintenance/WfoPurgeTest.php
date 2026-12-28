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

namespace OrangeHRM\Tests\Wfo\Maintenance;

use OrangeHRM\Config\Config;
use OrangeHRM\Core\Service\DateTimeHelperService;
use OrangeHRM\Core\Traits\ORM\EntityManagerHelperTrait;
use OrangeHRM\Entity\WfoAssignment;
use OrangeHRM\Entity\WfoAttachment;
use OrangeHRM\Entity\WfoAttachmentAccess;
use OrangeHRM\Entity\WfoClientPosting;
use OrangeHRM\Entity\WfoCorrection;
use OrangeHRM\Entity\WfoDayResult;
use OrangeHRM\Entity\WfoEmploymentGap;
use OrangeHRM\Entity\WfoException;
use OrangeHRM\Entity\WfoHistory;
use OrangeHRM\Entity\WfoHometownRequest;
use OrangeHRM\Entity\WfoPeriodResult;
use OrangeHRM\Entity\WfoReminder;
use OrangeHRM\Entity\WfoSchedule;
use OrangeHRM\Framework\Services;
use OrangeHRM\Maintenance\Service\PurgeService;
use OrangeHRM\Tests\Util\KernelTestCase;
use OrangeHRM\Tests\Util\Mock\MockCacheService;
use OrangeHRM\Tests\Util\TestDataService;

/**
 * @group Wfo
 * @group Maintenance
 */
class WfoPurgeTest extends KernelTestCase
{
    use EntityManagerHelperTrait;

    protected function setUp(): void
    {
        TestDataService::populate(Config::get(Config::PLUGINS_DIR) . '/orangehrmWfoPlugin/test/fixtures/WfoPurge.yaml');
        $this->createKernelWithMockServices([
            Services::DATETIME_HELPER_SERVICE => new DateTimeHelperService(),
            Services::CACHE => MockCacheService::getCache()
        ]);
    }

    public function testPurgeEmployeeRemovesWfoRows(): void
    {
        (new PurgeService())->purgeEmployeeData(1);

        $this->assertCount(0, $this->getRepository(WfoAssignment::class)->findBy(['employee' => 1]));
        $this->assertCount(0, $this->getRepository(WfoSchedule::class)->findBy(['employee' => 1]));
        $this->assertCount(0, $this->getRepository(WfoClientPosting::class)->findBy(['employee' => 1]));
        $this->assertCount(0, $this->getRepository(WfoHistory::class)->findBy(['employee' => 1]));
        $this->assertCount(0, $this->getRepository(WfoDayResult::class)->findBy(['employee' => 1]));
        $this->assertCount(0, $this->getRepository(WfoPeriodResult::class)->findBy(['employee' => 1]));
        $this->assertCount(0, $this->getRepository(WfoCorrection::class)->findBy(['employee' => 1]));
        $this->assertCount(0, $this->getRepository(WfoEmploymentGap::class)->findBy(['employee' => 1]));
        $this->assertCount(1, $this->getRepository(WfoAssignment::class)->findBy(['employee' => 2]));
    }

    public function testPurgeEmployeeRemovesExceptionsAttachmentsAndReminders(): void
    {
        (new PurgeService())->purgeEmployeeData(1);

        $this->getEntityManager()->clear();
        $this->assertCount(0, $this->getRepository(WfoException::class)->findBy(['employee' => 1]));
        $this->assertCount(0, $this->getRepository(WfoHometownRequest::class)->findBy(['employee' => 1]));
        $this->assertCount(0, $this->getRepository(WfoAttachment::class)->findBy(['employee' => 1]));
        $this->assertCount(0, $this->getRepository(WfoAttachmentAccess::class)->findAll());
        $this->assertCount(0, $this->getRepository(WfoReminder::class)->findBy(['employee' => 1]));
        // another employee's exception decided by the purged user stays, without its decider
        $other = $this->getRepository(WfoException::class)->find(2);
        $this->assertNotNull($other);
        $this->assertNull($other->getDecidedBy());
    }

    public function testPurgeEmployeeWhoEditedRecordsSucceeds(): void
    {
        (new PurgeService())->purgeEmployeeData(1);

        $this->getEntityManager()->clear();
        $assignment = $this->getRepository(WfoAssignment::class)->find(2);
        $this->assertNotNull($assignment);
        $this->assertNull($assignment->getCreatedBy());
    }
}
