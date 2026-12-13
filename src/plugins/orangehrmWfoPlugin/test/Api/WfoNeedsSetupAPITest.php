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

namespace OrangeHRM\Tests\Wfo\Api;

use DateTime;
use DateTimeZone;
use OrangeHRM\Config\Config;
use OrangeHRM\Core\Api\V2\Request;
use OrangeHRM\Core\Service\DateTimeHelperService;
use OrangeHRM\Entity\AttendanceRecord;
use OrangeHRM\Entity\Country;
use OrangeHRM\Entity\Employee;
use OrangeHRM\Entity\EmployeeTerminationRecord;
use OrangeHRM\Entity\JobTitle;
use OrangeHRM\Entity\Location;
use OrangeHRM\Entity\User;
use OrangeHRM\Entity\WfoAssignment;
use OrangeHRM\Entity\WfoClientPosting;
use OrangeHRM\Entity\WfoHistory;
use OrangeHRM\Entity\WfoJobTitleDefault;
use OrangeHRM\Entity\WfoPolicy;
use OrangeHRM\Entity\WfoPolicyVersion;
use OrangeHRM\Entity\WfoSchedule;
use OrangeHRM\Framework\Http\Request as HttpRequest;
use OrangeHRM\Framework\Services;
use OrangeHRM\Tests\Util\KernelTestCase;
use OrangeHRM\Tests\Util\TestDataService;
use OrangeHRM\Wfo\Api\WfoNeedsSetupAPI;

/**
 * WfoNeedsSetup.yaml: today is 2026-12-12 (UTC 10:00)
 * @group Wfo
 * @group APIv2
 */
class WfoNeedsSetupAPITest extends KernelTestCase
{
    protected function setUp(): void
    {
        TestDataService::populate(
            Config::get(Config::PLUGINS_DIR) . '/orangehrmWfoPlugin/test/fixtures/WfoNeedsSetup.yaml'
        );
    }

    protected function tearDown(): void
    {
        TestDataService::truncateSpecificTables([
            AttendanceRecord::class,
            WfoClientPosting::class,
            WfoSchedule::class,
            WfoAssignment::class,
            WfoJobTitleDefault::class,
            WfoPolicyVersion::class,
            WfoPolicy::class,
            WfoHistory::class,
            User::class,
            Location::class,
            Country::class,
            Employee::class,
            EmployeeTerminationRecord::class,
            JobTitle::class,
        ]);
        parent::tearDown();
    }

    private function getAll(array $query): array
    {
        $helper = $this->getMockBuilder(DateTimeHelperService::class)->onlyMethods(['getNow'])->getMock();
        $helper->method('getNow')->willReturn(new DateTime('2026-12-12 10:00:00', new DateTimeZone('UTC')));
        $this->createKernelWithMockServices([Services::DATETIME_HELPER_SERVICE => $helper]);
        $api = new WfoNeedsSetupAPI(new Request(new HttpRequest($query)));
        $result = $api->getAll();
        return [$result->normalize(), $result->getMeta()->all()];
    }

    public function testPagingIsAppliedAfterTheReasonFilter(): void
    {
        [$data, $meta] = $this->getAll(['reason' => 'NO_VALID_SCHEDULE', 'limit' => 1, 'offset' => 1]);
        $this->assertEquals(
            [[
                'empNumber' => 10,
                'name' => 'Fay Future',
                'employeeId' => 'E010',
                'reasons' => ['NO_VALID_SCHEDULE', 'NOT_SEEN_ON_DEVICE'],
                'policyName' => 'Standard',
                'exempt' => false,
                'effectiveFrom' => '2027-01-04',
            ]],
            $data
        );
        $this->assertEquals(['total' => 3], $meta);
    }

    public function testLimitZeroReturnsEverything(): void
    {
        [$data, $meta] = $this->getAll(['limit' => 0]);
        $this->assertCount(9, $data);
        $this->assertEquals(['total' => 9], $meta);
    }
}
