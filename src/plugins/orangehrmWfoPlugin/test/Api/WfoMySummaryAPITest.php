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
use OrangeHRM\Core\Api\V2\Exception\ForbiddenException;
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
use OrangeHRM\Tests\Util\Mock\MockAuthUser;
use OrangeHRM\Tests\Util\TestDataService;
use OrangeHRM\Wfo\Api\WfoMySummaryAPI;

/**
 * WfoNeedsSetup.yaml: today is 2026-12-12 (UTC 10:00); go-live is 2026-12-16 unless a test changes it
 * @group Wfo
 * @group APIv2
 */
class WfoMySummaryAPITest extends KernelTestCase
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

    private function summary(?int $empNumber, string $now = '2026-12-12 10:00:00'): array
    {
        $authUser = $this->getMockBuilder(MockAuthUser::class)
            ->onlyMethods(['getEmpNumber'])
            ->disableOriginalConstructor()
            ->getMock();
        $authUser->method('getEmpNumber')->willReturn($empNumber);
        $helper = $this->getMockBuilder(DateTimeHelperService::class)->onlyMethods(['getNow'])->getMock();
        $helper->method('getNow')->willReturn(new DateTime($now, new DateTimeZone('UTC')));
        $this->createKernelWithMockServices([
            Services::AUTH_USER => $authUser,
            Services::DATETIME_HELPER_SERVICE => $helper,
        ]);
        $api = new WfoMySummaryAPI(new Request(new HttpRequest()));
        return $api->getOne()->normalize();
    }

    public function testStandardPolicyWithTueThuSchedule(): void
    {
        $data = $this->summary(18);
        $this->assertEquals(
            ['name' => 'Standard', 'period' => 'W', 'scheduleType' => 'FIXED', 'requiredDays' => 2],
            $data['policy']
        );
        $this->assertEquals(['weekdays' => ['Tue', 'Thu'], 'effectiveFrom' => '2026-12-07'], $data['schedule']);
        $this->assertFalse($data['exempt']);
        $this->assertNull($data['clientPosting']);
        $this->assertTrue($data['showOtherRequestsLink']);
        $this->assertEquals('2026-12-16', $data['goLiveDate']);
    }

    public function testNotStartedBeforeGoLive(): void
    {
        $this->assertFalse($this->summary(18)['started']);
    }

    public function testStartedOnGoLiveDay(): void
    {
        $this->assertTrue($this->summary(18, '2026-12-16 10:00:00')['started']);
    }

    public function testNotStartedWithoutGoLiveDate(): void
    {
        TestDataService::truncateSpecificTables([\OrangeHRM\Entity\Config::class]);
        $data = $this->summary(18);
        $this->assertNull($data['goLiveDate']);
        $this->assertFalse($data['started']);
    }

    public function testExempt(): void
    {
        $data = $this->summary(20);
        $this->assertTrue($data['exempt']);
        $this->assertNull($data['policy']);
    }

    public function testClientPosting(): void
    {
        $data = $this->summary(11);
        $this->assertEquals(['clientName' => 'Acme', 'fromDate' => '2026-12-01', 'toDate' => null], $data['clientPosting']);
        $this->assertNull($data['policy']);
        $this->assertFalse($data['exempt']);
    }

    public function testFutureAssignmentIsNotInForce(): void
    {
        $data = $this->summary(10);
        $this->assertNull($data['policy']);
        $this->assertFalse($data['exempt']);
    }

    public function testFutureAssignmentIsShownAsUpcoming(): void
    {
        $this->assertEquals(
            ['policyName' => 'Standard', 'exempt' => false, 'effectiveFrom' => '2027-01-04'],
            $this->summary(10)['upcoming']
        );
    }

    public function testNoUpcomingAssignment(): void
    {
        $this->assertNull($this->summary(18)['upcoming']);
    }

    public function testUpcomingExempt(): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            "INSERT INTO ohrm_wfo_assignment (emp_number, policy_id, effective_from, created_at)
             VALUES (18, NULL, '2027-01-04', '2026-12-01 00:00:00')"
        );
        $this->assertEquals(
            ['policyName' => null, 'exempt' => true, 'effectiveFrom' => '2027-01-04'],
            $this->summary(18)['upcoming']
        );
    }

    public function testUserWithoutEmployeeIsForbidden(): void
    {
        $this->expectException(ForbiddenException::class);
        $this->summary(null);
    }
}
