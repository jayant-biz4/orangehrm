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
use OrangeHRM\Core\Api\V2\Exception\InvalidParamException;
use OrangeHRM\Core\Api\V2\Validator\Validator;
use OrangeHRM\Core\Service\DateTimeHelperService;
use OrangeHRM\Entity\Employee;
use OrangeHRM\Entity\EmployeeTerminationRecord;
use OrangeHRM\Entity\JobTitle;
use OrangeHRM\Entity\User;
use OrangeHRM\Entity\WfoAssignment;
use OrangeHRM\Entity\WfoAssignmentRule;
use OrangeHRM\Entity\WfoBulkAssignment;
use OrangeHRM\Entity\WfoBulkAssignmentSkip;
use OrangeHRM\Entity\WfoClientPosting;
use OrangeHRM\Entity\WfoHistory;
use OrangeHRM\Entity\WfoPolicy;
use OrangeHRM\Entity\WfoPolicyVersion;
use OrangeHRM\Entity\WfoRoleRule;
use OrangeHRM\Entity\WfoSchedule;
use OrangeHRM\Framework\Services;
use OrangeHRM\Tests\Util\EndpointIntegrationTestCase;
use OrangeHRM\Tests\Util\Integration\TestCaseParams;
use OrangeHRM\Tests\Util\TestDataService;
use OrangeHRM\Wfo\Api\WfoAssignmentRuleApplyAPI;
use OrangeHRM\Wfo\Service\AssignmentService;

/**
 * Fork patch (WFO)
 * WfoEmployeeSetup.yaml, as WfoHr user 1 (employee 1), with one rule: Engineering and below -> Standard.
 * In Engineering, 3 and 5 have no assignment, 4 has Managers and 7 (Platform) has Standard. Access by role is in WfoApiGateTest.
 *
 * @group Wfo
 * @group APIv2
 */
class WfoAssignmentRuleApplyAPITest extends EndpointIntegrationTestCase
{
    protected function setUp(): void
    {
        $this->populateFixtures('WfoEmployeeSetup.yaml', null, true);
        TestDataService::truncateSpecificTables([
            WfoAssignmentRule::class,
            WfoHistory::class,
            WfoBulkAssignmentSkip::class,
            WfoBulkAssignment::class,
        ]);
        $this->getEntityManager()->getConnection()->executeStatement(
            "INSERT INTO ohrm_wfo_assignment_rule
             (sort_order, policy_id, subunit_ids, include_children, job_title_mode, job_title_ids, location_ids,
              emp_status_ids, created_at)
             VALUES (1, 1, '[3]', 1, 'ANY', '[]', '[]', '[]', '2026-12-01 00:00:00')"
        );
    }

    protected function tearDown(): void
    {
        TestDataService::truncateSpecificTables([
            WfoAssignmentRule::class,
            WfoClientPosting::class,
            WfoSchedule::class,
            WfoBulkAssignmentSkip::class,
            WfoBulkAssignment::class,
            WfoAssignment::class,
            WfoPolicyVersion::class,
            WfoPolicy::class,
            WfoRoleRule::class,
            WfoHistory::class,
            User::class,
            Employee::class,
            EmployeeTerminationRecord::class,
            JobTitle::class,
        ]);
    }

    /**
     * Validates like the REST controller, then runs the operation
     */
    private function call(string $operation, array $query = [], array $body = [])
    {
        $params = new TestCaseParams();
        $params->setUserId(1);
        $params->setQuery($query);
        $params->setBody($body);
        $helper = $this->getMockBuilder(DateTimeHelperService::class)->onlyMethods(['getNow'])->getMock();
        $helper->method('getNow')->willReturn(new DateTime('2026-12-12 10:00:00', new DateTimeZone('UTC')));
        $this->createKernelWithMockServices([
            Services::AUTH_USER => $this->getMockAuthUser($params),
            Services::DATETIME_HELPER_SERVICE => $helper,
        ]);
        $api = $this->getApiEndpointMock(WfoAssignmentRuleApplyAPI::class, $params);
        Validator::validate(array_merge($query, $body), $api->{'getValidationRuleFor' . ucfirst($operation)}());
        return $api->$operation();
    }

    private function assertInvalidEffectiveFrom(callable $fn): void
    {
        try {
            $fn();
            $this->fail('InvalidParamException expected');
        } catch (InvalidParamException $e) {
            $this->assertEquals(['effectiveFrom'], array_keys($e->getErrorBag()));
        }
    }

    public function testPreview(): void
    {
        $preview = $this->call('getAll', ['effectiveFrom' => '2026-12-21'])->normalize();
        $this->assertEquals('2026-12-21', $preview['effectiveFrom']);
        $this->assertEquals(['total' => 6, 'changing' => 3, 'unchanged' => 3, 'skipped' => 0], $preview['counts']);
        $this->assertEquals([5, 3, 4], array_column($preview['employees'], 'empNumber'));
        $this->assertCount(3, $preview['unchanged']);
        $this->assertEquals(['id' => 2, 'name' => 'Managers'], $preview['employees'][2]['currentPolicy']);
        $this->assertEquals([
            'empNumber' => 5,
            'employeeId' => 'E005',
            'name' => 'Ada Admin',
            'subunit' => 'Engineering',
            'jobTitle' => null,
            'currentPolicy' => null,
            'newPolicy' => ['id' => 1, 'name' => 'Standard'],
            'rule' => ['id' => $preview['employees'][0]['rule']['id'], 'sortOrder' => 1],
            'effectiveFrom' => '2026-12-21',
            'replaces' => [],
        ], $preview['employees'][0]);
        $this->assertEquals([], $preview['skipped']);
    }

    public function testApply(): void
    {
        $result = $this->call('create', [], ['effectiveFrom' => '2026-12-21'])->normalize();
        $this->assertEquals([5, 3, 4], array_column($result['assigned'], 'empNumber'));
        $this->assertEquals([], $result['skipped']);
        $run = $this->getEntityManager()->find(WfoBulkAssignment::class, $result['bulkAssignmentId']);
        $this->assertEquals(['assignmentRules' => true], $run->getFilters());
        $this->assertEquals(3, $run->getAssignedCount());
    }

    public function testEffectiveFromIsValidated(): void
    {
        $this->assertInvalidEffectiveFrom(fn () => $this->call('getAll'));
        $this->assertInvalidEffectiveFrom(fn () => $this->call('getAll', ['effectiveFrom' => 'soon']));
        $this->assertInvalidEffectiveFrom(fn () => $this->call('create', [], []));
        $this->assertEquals(
            0,
            $this->getEntityManager()->getRepository(WfoHistory::class)->count(['entity' => AssignmentService::HISTORY_ENTITY])
        );
    }

    /**
     * A date that doesn't start a period is checked per employee: the ones who can't take it are skipped
     */
    public function testEffectiveFromThatIsNotAPeriodStartSkipsEmployees(): void
    {
        $preview = $this->call('getAll', ['effectiveFrom' => '2026-12-15'])->normalize();
        $this->assertEquals([], $preview['employees']);
        $this->assertEquals([5, 3, 4], array_column($preview['skipped'], 'empNumber'));
        $this->assertEquals([AssignmentService::PERIOD_START_MESSAGE], array_unique(array_column($preview['skipped'], 'reason')));

        $result = $this->call('create', [], ['effectiveFrom' => '2026-12-15'])->normalize();
        $this->assertEquals([], $result['assigned']);
        $this->assertCount(3, $result['skipped']);
    }
}
