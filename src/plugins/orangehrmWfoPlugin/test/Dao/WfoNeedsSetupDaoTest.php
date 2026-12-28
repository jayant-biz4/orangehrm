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

namespace OrangeHRM\Tests\Wfo\Dao;

use DateTime;
use OrangeHRM\Config\Config;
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
use OrangeHRM\Entity\WfoPolicy;
use OrangeHRM\Entity\WfoPolicyVersion;
use OrangeHRM\Entity\WfoSchedule;
use OrangeHRM\Tests\Util\KernelTestCase;
use OrangeHRM\Tests\Util\TestDataService;
use OrangeHRM\Wfo\Dao\WfoNeedsSetupDao;
use OrangeHRM\Wfo\Dto\WfoNeedsSetupSearchFilterParams;

/**
 * @group Wfo
 * @group Dao
 */
class WfoNeedsSetupDaoTest extends KernelTestCase
{
    /**
     * Employees seen by an office presence source (the fixture's records noted 'eSSL device')
     */
    private const SEEN = [12, 13, 14, 15, 16, 18, 20, 21, 24];

    /**
     * What the assignment rules give each employee (null = Exempt); an employee the rules decide nothing for is absent
     */
    private const EXPECTED = [15 => 1, 18 => 1, 20 => 1, 22 => null];

    private WfoNeedsSetupDao $dao;

    protected function setUp(): void
    {
        TestDataService::populate(
            Config::get(Config::PLUGINS_DIR) . '/orangehrmWfoPlugin/test/fixtures/WfoNeedsSetup.yaml'
        );
        $this->dao = new WfoNeedsSetupDao();
    }

    protected function tearDown(): void
    {
        TestDataService::truncateSpecificTables([
            AttendanceRecord::class,
            WfoClientPosting::class,
            WfoSchedule::class,
            WfoAssignment::class,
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

    private function rows(
        ?string $reason = null,
        ?array $seen = self::SEEN,
        array $expected = self::EXPECTED
    ): array {
        $params = new WfoNeedsSetupSearchFilterParams();
        $params->setReason($reason);
        $rows = [];
        foreach ($this->dao->getNeedsSetup($params, new DateTime('2026-12-12'), $seen, $expected) as $row) {
            $rows[$row['empNumber']] = $row;
        }
        return $rows;
    }

    public function testEachReasonAndSetUpEmployeesAbsent(): void
    {
        $rows = $this->rows();
        $expected = [
            // only a future assignment: judged on its date, against the version (3 fixed days) in force then
            10 => ['NO_VALID_SCHEDULE', 'NOT_SEEN_ON_DEVICE'],
            23 => ['NO_POLICY'],
            12 => ['NO_VALID_SCHEDULE'],
            13 => ['NO_VALID_SCHEDULE'],
            14 => ['INACTIVE_POLICY'],
            15 => ['DIFFERS_FROM_RULES'],
            16 => ['NO_LOCATION'],
            17 => ['NOT_SEEN_ON_DEVICE'],
            20 => ['DIFFERS_FROM_RULES'],
        ];
        $this->assertEqualsCanonicalizing(array_keys($expected), array_keys($rows));
        foreach ($expected as $empNumber => $reasons) {
            $this->assertEquals($reasons, $rows[$empNumber]['reasons'], "employee $empNumber");
        }
        $this->assertEquals(
            [
                'empNumber' => 23,
                'name' => 'Nina Policyless',
                'employeeId' => 'E023',
                'reasons' => ['NO_POLICY'],
                'policyName' => null,
                'exempt' => false,
                'effectiveFrom' => null,
            ],
            $rows[23]
        );
    }

    public function testNotSeenFollowsTheGivenEmployees(): void
    {
        $rows = $this->rows(null, array_diff(self::SEEN, [21]));
        $this->assertEquals(['NOT_SEEN_ON_DEVICE'], $rows[21]['reasons']);
    }

    public function testWithoutAnActivePresenceSourceNobodyIsNotSeen(): void
    {
        $rows = $this->rows(null, null);
        $this->assertArrayNotHasKey(17, $rows);
        $this->assertEquals(['NO_VALID_SCHEDULE'], $rows[10]['reasons']);
        $this->assertSame([], $this->rows('NOT_SEEN_ON_DEVICE', null));
    }

    public function testRowsShowThePolicyInForceOrTheNextOne(): void
    {
        $rows = $this->rows();
        $policy = fn (int $empNumber) => array_intersect_key(
            $rows[$empNumber],
            array_flip(['policyName', 'exempt', 'effectiveFrom'])
        );
        $this->assertEquals(
            ['policyName' => 'Standard', 'exempt' => false, 'effectiveFrom' => '2027-01-04'],
            $policy(10)
        );
        $this->assertEquals(
            ['policyName' => 'Standard', 'exempt' => false, 'effectiveFrom' => '2026-12-07'],
            $policy(12)
        );
        $this->assertEquals(['policyName' => null, 'exempt' => true, 'effectiveFrom' => '2026-12-07'], $policy(20));
    }

    public function testFutureAssignmentThatIsFullySetUpIsNotListed(): void
    {
        $this->assertArrayNotHasKey(24, $this->rows());
    }

    public function testExemptEmployeeNeverSeenOnDeviceIsNotFlagged(): void
    {
        $this->assertArrayNotHasKey(22, $this->rows());
        $this->assertArrayNotHasKey(22, $this->rows('NOT_SEEN_ON_DEVICE'));
    }

    public function testFilterByReason(): void
    {
        $this->assertEquals([14], array_keys($this->rows('INACTIVE_POLICY')));
        $this->assertEqualsCanonicalizing([10, 12, 13], array_keys($this->rows('NO_VALID_SCHEDULE')));
    }

    public function testSortedByLastNameThenFirstName(): void
    {
        $params = new WfoNeedsSetupSearchFilterParams();
        $this->assertEquals(
            [13, 15, 20, 10, 14, 16, 12, 23, 17],
            array_column($this->dao->getNeedsSetup($params, new DateTime('2026-12-12'), self::SEEN, self::EXPECTED), 'empNumber')
        );
    }

    public function testPostingTodayExcludesNoPolicyButNotOtherReasons(): void
    {
        $this->assertArrayNotHasKey(11, $this->rows('NO_POLICY'));
        $this->assertArrayHasKey(23, $this->rows('NO_POLICY'));
        $this->assertArrayNotHasKey(10, $this->rows('NO_POLICY'));
    }

    public function testSamePolicyAsTheRulesGiveIsNotListed(): void
    {
        // 18 has Standard and the rules give Standard
        $this->assertArrayNotHasKey(18, $this->rows());
        $this->assertArrayNotHasKey(18, $this->rows('DIFFERS_FROM_RULES'));
    }

    public function testRulesGivingNothingNeverDiffer(): void
    {
        // Nobody is in the map: the rules decide nothing for anyone
        $this->assertSame([], $this->rows('DIFFERS_FROM_RULES', self::SEEN, []));
    }

    public function testExemptFromTheRulesIsAValueToCompare(): void
    {
        // 12 has Standard but the rules say Exempt; 20 is Exempt and the rules say Exempt
        $rows = $this->rows('DIFFERS_FROM_RULES', self::SEEN, [12 => null, 20 => null]);
        $this->assertEquals([12], array_keys($rows));
    }

    public function testFutureAssignmentIsComparedWithTheRules(): void
    {
        // 10 has only a future assignment (Standard)
        $this->assertArrayHasKey(10, $this->rows('DIFFERS_FROM_RULES', self::SEEN, [10 => 3]));
        $this->assertArrayNotHasKey(10, $this->rows('DIFFERS_FROM_RULES', self::SEEN, [10 => 1]));
    }

    public function testEmployeeWithoutAssignmentIsNotCompared(): void
    {
        // 23 has no assignment: NO_POLICY covers it
        $this->assertEquals(['NO_POLICY'], $this->rows(null, self::SEEN, [23 => 1])[23]['reasons']);
    }
}
