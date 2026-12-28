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
use OrangeHRM\Core\Service\DateTimeHelperService;
use OrangeHRM\Entity\Employee;
use OrangeHRM\Entity\WfoHistory;
use OrangeHRM\Entity\WfoPolicy;
use OrangeHRM\Entity\WfoPolicyVersion;
use OrangeHRM\Entity\WfoAssignment;
use OrangeHRM\Entity\WfoSchedule;
use OrangeHRM\Entity\WfoClientPosting;
use OrangeHRM\Framework\Services;
use OrangeHRM\Tests\Util\KernelTestCase;
use OrangeHRM\Tests\Util\TestDataService;
use OrangeHRM\Wfo\Service\WfoHistoryService;

/**
 * @group Wfo
 * @group Service
 */
class WfoHistoryServiceTest extends KernelTestCase
{
    public function testRecordWithoutAuthUser(): void
    {
        TestDataService::populate(
            Config::get(Config::PLUGINS_DIR) . '/orangehrmWfoPlugin/test/fixtures/WfoSetup.yaml'
        );
        $helper = $this->getMockBuilder(DateTimeHelperService::class)
            ->onlyMethods(['getNow'])
            ->getMock();
        $helper->method('getNow')->willReturn(new DateTime('2026-12-12 10:00:00', new DateTimeZone('UTC')));
        $this->createKernelWithMockServices([Services::DATETIME_HELPER_SERVICE => $helper]);

        (new WfoHistoryService())->record(
            'assignment',
            7,
            1,
            WfoHistory::ACTION_UPDATE,
            ['policy_id' => 1],
            ['policy_id' => 2]
        );

        /** @var WfoHistory $history */
        $history = TestDataService::fetchLastInsertedRecord('WfoHistory', 'a.id');
        $this->assertEquals('assignment', $history->getEntity());
        $this->assertEquals(7, $history->getEntityId());
        $this->assertEquals(1, $history->getEmployee()->getEmpNumber());
        $this->assertNull($history->getUser());
        $this->assertEquals(['policy_id' => 2], $history->getNewValue());
        $this->assertEquals('2026-12-12 10:00:00', $history->getCreatedAt()->format('Y-m-d H:i:s'));
    }

    protected function tearDown(): void
    {
        TestDataService::truncateSpecificTables([
            WfoClientPosting::class,
            WfoSchedule::class,
            WfoAssignment::class,
            WfoPolicyVersion::class,
            WfoPolicy::class,
            WfoHistory::class,
            Employee::class,
        ]);
    }
}
