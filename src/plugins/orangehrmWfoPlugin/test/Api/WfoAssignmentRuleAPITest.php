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
use OrangeHRM\Entity\WfoAssignmentRule;
use OrangeHRM\Entity\WfoHistory;
use OrangeHRM\Entity\WfoPolicy;
use OrangeHRM\Entity\WfoPolicyVersion;
use OrangeHRM\Framework\Services;
use OrangeHRM\Tests\Util\EndpointIntegrationTestCase;
use OrangeHRM\Tests\Util\Integration\TestCaseParams;
use OrangeHRM\Tests\Util\TestDataService;
use OrangeHRM\Wfo\Api\WfoAssignmentRuleAPI;
use OrangeHRM\Wfo\Api\WfoPolicyAPI;

/**
 * Fork patch (WFO)
 * WfoAssignmentRules.yaml, as Admin user 1. Access by role is in WfoApiGateTest.
 *
 * @group Wfo
 * @group APIv2
 */
class WfoAssignmentRuleAPITest extends EndpointIntegrationTestCase
{
    protected function setUp(): void
    {
        $this->populateFixtures('WfoAssignmentRules.yaml', null, true);
        TestDataService::truncateSpecificTables([WfoAssignmentRule::class, WfoHistory::class]);
    }

    protected function tearDown(): void
    {
        TestDataService::truncateSpecificTables([
            WfoAssignmentRule::class,
            WfoHistory::class,
            WfoPolicyVersion::class,
            WfoPolicy::class,
            User::class,
            Employee::class,
            EmployeeTerminationRecord::class,
            JobTitle::class,
        ]);
    }

    /**
     * Validates like the REST controller, then runs the operation
     */
    private function call(string $apiClass, string $operation, array $attributes = [], array $body = [])
    {
        $params = new TestCaseParams();
        $params->setUserId(1);
        $params->setAttributes($attributes);
        $params->setBody($body);
        $helper = $this->getMockBuilder(DateTimeHelperService::class)->onlyMethods(['getNow'])->getMock();
        $helper->method('getNow')->willReturn(new DateTime('2026-12-12 10:00:00', new DateTimeZone('UTC')));
        $this->createKernelWithMockServices([
            Services::AUTH_USER => $this->getMockAuthUser($params),
            Services::DATETIME_HELPER_SERVICE => $helper,
        ]);
        $api = $this->getApiEndpointMock($apiClass, $params);
        Validator::validate(array_merge($attributes, $body), $api->{'getValidationRuleFor' . ucfirst($operation)}());
        return $api->$operation();
    }

    private function body(array $values = []): array
    {
        return array_merge([
            'policyId' => 1,
            'subunitIds' => [],
            'includeChildren' => true,
            'jobTitleMode' => 'ANY',
            'jobTitleIds' => [],
            'locationIds' => [],
        ], $values);
    }

    private function assertInvalidKeys(array $keys, callable $fn): void
    {
        try {
            $fn();
            $this->fail('InvalidParamException expected');
        } catch (InvalidParamException $e) {
            $this->assertEquals($keys, array_keys($e->getErrorBag()));
        }
    }

    public function testCrudAndReorder(): void
    {
        $created = $this->call(WfoAssignmentRuleAPI::class, 'create', [], $this->body(['subunitIds' => [3]]))
            ->normalize();
        $this->assertEquals([
            'id' => $created['id'],
            'sortOrder' => 1,
            'policy' => ['id' => 1, 'name' => 'Standard', 'isActive' => true],
            'subunitIds' => [3],
            'includeChildren' => true,
            'jobTitleMode' => 'ANY',
            'jobTitleIds' => [],
            'locationIds' => [],
            'empNumbers' => null,
            'employees' => [],
            'matches' => 3,
        ], $created);

        $exempt = $this->call(WfoAssignmentRuleAPI::class, 'create', [], $this->body([
            'policyId' => null,
            'jobTitleMode' => 'ONLY',
            'jobTitleIds' => [2],
        ]))->normalize();
        $this->assertNull($exempt['policy']);
        $this->assertEquals(2, $exempt['sortOrder']);

        $updated = $this->call(
            WfoAssignmentRuleAPI::class,
            'update',
            ['id' => $created['id']],
            $this->body(['policyId' => 2, 'subunitIds' => [4], 'includeChildren' => false])
        )->normalize();
        $this->assertEquals(2, $updated['policy']['id']);
        $this->assertSame([4], $updated['subunitIds']);
        $this->assertFalse($updated['includeChildren']);
        $this->assertEquals(2, $updated['matches']);

        $order = $this->call(WfoAssignmentRuleAPI::class, 'update', [], ['ids' => [$exempt['id'], $created['id']]]);
        $this->assertEquals([$exempt['id'], $created['id']], array_column($order->normalize(), 'id'));

        $list = $this->call(WfoAssignmentRuleAPI::class, 'getAll');
        $rows = $list->normalize();
        $this->assertEquals([$exempt['id'], $created['id']], array_column($rows, 'id'));
        $this->assertEquals([1, 2], array_column($rows, 'sortOrder'));
        // employees 3 and 4 are engineers; 5 is left for Platform
        $this->assertEquals([2, 1], array_column($rows, 'matches'));
        $this->assertEquals(['total' => 2], $list->getMeta()->all());

        $this->call(WfoAssignmentRuleAPI::class, 'delete', [], ['ids' => [$exempt['id'], $created['id']]]);
        $this->assertEquals([], $this->call(WfoAssignmentRuleAPI::class, 'getAll')->normalize());
    }

    public function testValidation(): void
    {
        $this->assertInvalidKeys(['jobTitleMode'], fn () => $this->call(
            WfoAssignmentRuleAPI::class,
            'create',
            [],
            $this->body(['jobTitleMode' => 'SOME'])
        ));
        $this->assertInvalidKeys(['subunitIds'], fn () => $this->call(
            WfoAssignmentRuleAPI::class,
            'create',
            [],
            $this->body(['subunitIds' => ['x']])
        ));
        $this->assertInvalidKeys(['policyId'], fn () => $this->call(
            WfoAssignmentRuleAPI::class,
            'create',
            [],
            $this->body(['policyId' => 3])
        ));
        // policyId must be sent: null is Exempt, a missing value is not
        $body = $this->body();
        unset($body['policyId']);
        $this->assertInvalidKeys(['policyId'], fn () => $this->call(WfoAssignmentRuleAPI::class, 'create', [], $body));
        // an empty string is refused, not read as no list
        $this->assertInvalidKeys(['locationIds'], fn () => $this->call(
            WfoAssignmentRuleAPI::class,
            'create',
            [],
            $this->body(['locationIds' => ''])
        ));
        $this->assertInvalidKeys(['ids'], fn () => $this->call(WfoAssignmentRuleAPI::class, 'update', [], ['ids' => 'x']));
    }

    public function testNullIdListMeansAny(): void
    {
        $rule = $this->call(WfoAssignmentRuleAPI::class, 'create', [], $this->body([
            'subunitIds' => null,
            'jobTitleIds' => null,
            'locationIds' => null,
        ]))->normalize();
        $this->assertSame([], $rule['subunitIds']);
        $this->assertSame([], $rule['jobTitleIds']);
        $this->assertSame([], $rule['locationIds']);
        $this->assertEquals(5, $rule['matches']);
    }

    public function testEmploymentStatusIsNoLongerACriterion(): void
    {
        $this->assertInvalidKeys(['empStatusIds'], fn () => $this->call(
            WfoAssignmentRuleAPI::class,
            'create',
            [],
            $this->body(['empStatusIds' => [1]])
        ));
    }

    /**
     * Review Focus 4: a policy used only by a rule can't be deleted or deactivated (422)
     */
    public function testPolicyUsedByARuleCanNotBeDeletedOrDeactivated(): void
    {
        $this->call(WfoAssignmentRuleAPI::class, 'create', [], $this->body(['policyId' => 2]));

        $this->assertInvalidKeys(['id'], fn () => $this->call(WfoPolicyAPI::class, 'delete', [], ['ids' => [2]]));
        $this->assertInvalidKeys(['isActive'], fn () => $this->call(
            WfoPolicyAPI::class,
            'update',
            ['id' => 2],
            ['name' => 'Managers', 'description' => null, 'isActive' => false]
        ));
        $this->getEntityManager()->clear();
        $this->assertTrue($this->getEntityManager()->find(WfoPolicy::class, 2)->isActive());
    }

    public function testNamedRule(): void
    {
        $created = $this->call(WfoAssignmentRuleAPI::class, 'create', [], $this->body([
            'policyId' => 2,
            'empNumbers' => [5, 3],
        ]))->normalize();
        $this->assertSame([5, 3], $created['empNumbers']);
        $this->assertSame([
            ['empNumber' => 5, 'name' => 'Dev Manager', 'isPastEmployee' => false],
            ['empNumber' => 3, 'name' => 'Eng Lead', 'isPastEmployee' => false],
        ], $created['employees']);
        $this->assertEquals(2, $created['matches']);

        // An employee terminated after being named shows as a past employee and stops matching
        $this->getEntityManager()->getConnection()->update('hs_hr_employee', ['termination_id' => 1], ['emp_number' => 5]);
        $this->getEntityManager()->clear();
        $rows = $this->call(WfoAssignmentRuleAPI::class, 'getAll')->normalize();
        $this->assertTrue($rows[0]['employees'][0]['isPastEmployee']);
        $this->assertEquals(1, $rows[0]['matches']);

        // Back to an organisation rule
        $updated = $this->call(WfoAssignmentRuleAPI::class, 'update', ['id' => $created['id']], $this->body([
            'subunitIds' => [3],
            'empNumbers' => null,
        ]))->normalize();
        $this->assertNull($updated['empNumbers']);
        $this->assertSame([], $updated['employees']);

        $this->assertInvalidKeys(['empNumbers'], fn () => $this->call(
            WfoAssignmentRuleAPI::class,
            'create',
            [],
            $this->body(['empNumbers' => 'x'])
        ));
        $this->assertInvalidKeys(['empNumbers'], fn () => $this->call(
            WfoAssignmentRuleAPI::class,
            'create',
            [],
            $this->body(['empNumbers' => [1]])
        ));
    }

    /**
     * An update that leaves empNumbers out keeps the rule's kind: a named rule never silently becomes a
     * catch-all organisation rule
     */
    public function testUpdateWithoutEmpNumbersKeepsTheNames(): void
    {
        $created = $this->call(WfoAssignmentRuleAPI::class, 'create', [], $this->body([
            'policyId' => 1,
            'empNumbers' => [3],
        ]))->normalize();
        $updated = $this->call(WfoAssignmentRuleAPI::class, 'update', ['id' => $created['id']], $this->body([
            'policyId' => 2,
        ]))->normalize();
        $this->assertSame([3], $updated['empNumbers']);
        $this->assertEquals(2, $updated['policy']['id']);
        $this->assertEquals(1, $updated['matches']);
    }
}
