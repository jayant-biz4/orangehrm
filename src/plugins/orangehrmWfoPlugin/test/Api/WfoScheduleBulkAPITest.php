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

use OrangeHRM\Admin\Service\CompanyStructureService;
use OrangeHRM\Core\Api\V2\Exception\InvalidParamException;
use OrangeHRM\Core\Api\V2\RequestParams;
use OrangeHRM\Entity\Employee;
use OrangeHRM\Entity\EmployeeTerminationRecord;
use OrangeHRM\Entity\JobTitle;
use OrangeHRM\Entity\User;
use OrangeHRM\Entity\WfoAssignment;
use OrangeHRM\Entity\WfoClientPosting;
use OrangeHRM\Entity\WfoHistory;
use OrangeHRM\Entity\WfoPolicy;
use OrangeHRM\Entity\WfoPolicyVersion;
use OrangeHRM\Entity\WfoRoleRule;
use OrangeHRM\Entity\WfoSchedule;
use OrangeHRM\Framework\Services;
use OrangeHRM\Pim\Service\EmployeeService;
use OrangeHRM\Tests\Util\EndpointIntegrationTestCase;
use OrangeHRM\Tests\Util\Integration\TestCaseParams;
use OrangeHRM\Tests\Util\TestDataService;
use OrangeHRM\Wfo\Api\WfoScheduleBulkAPI;

/**
 * @group Wfo
 * @group APIv2
 */
class WfoScheduleBulkAPITest extends EndpointIntegrationTestCase
{
    protected function setUp(): void
    {
        TestDataService::truncateSpecificTables([WfoSchedule::class, WfoHistory::class]);
    }

    protected function tearDown(): void
    {
        TestDataService::truncateSpecificTables([
            WfoClientPosting::class,
            WfoSchedule::class,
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

    private function getApi(array $body, bool $withClock = true): WfoScheduleBulkAPI
    {
        $this->populateFixtures('WfoEmployeeSetup.yaml', null, true);
        $testCaseParams = new TestCaseParams();
        $testCaseParams->setUserId(1);
        $withClock && $testCaseParams->setNowFromArray(['datetime' => '2026-12-12 10:00:00', 'timezone' => 'UTC']);
        $this->createKernelWithMockServices([
            Services::AUTH_USER => $this->getMockAuthUser($testCaseParams),
            Services::EMPLOYEE_SERVICE => new EmployeeService(),
            Services::COMPANY_STRUCTURE_SERVICE => new CompanyStructureService(),
        ]);
        $withClock && $this->registerMockDateTimeHelper($testCaseParams);
        return $this->getApiEndpointMockBuilder(WfoScheduleBulkAPI::class, [
            RequestParams::PARAM_TYPE_BODY => $body,
        ])->onlyMethods([])->getMock();
    }

    private function body(array $changes = []): array
    {
        return array_merge([
            'empNumbers' => [7, 4],
            'weekdays' => ['Tue', 'Thu'],
            'effectiveFrom' => '2026-12-14',
            'remark' => 'Reorg',
            'dryRun' => false,
        ], $changes);
    }

    public function testSavesAndSkips(): void
    {
        $body = $this->body();
        $api = $this->getApi($body);
        $this->assertTrue($this->validate($body, $api->getValidationRuleForCreate()));
        $data = $api->create()->normalize();
        $this->assertSame([['empNumber' => 7, 'name' => 'Plain Engineer']], $data['saved']);
        $this->assertSame(
            [['empNumber' => 4, 'name' => 'Dev Manager', 'reason' => 'Choose exactly 3 weekdays']],
            $data['skipped']
        );
        $this->assertSame(1, (int)$this->getEntityManager()->getConnection()->fetchOne('SELECT COUNT(*) FROM ohrm_wfo_schedule'));
    }

    public function testDryRunSavesNothing(): void
    {
        $body = $this->body(['dryRun' => true]);
        $api = $this->getApi($body);
        $this->assertSame(7, $api->create()->normalize()['saved'][0]['empNumber']);
        $this->assertSame(0, (int)$this->getEntityManager()->getConnection()->fetchOne('SELECT COUNT(*) FROM ohrm_wfo_schedule'));
    }

    /**
     * @dataProvider dataProviderForInvalidBodies
     */
    public function testValidationRefuses(array $changes, ?string $remove = null): void
    {
        $body = $this->body($changes);
        if ($remove !== null) {
            unset($body[$remove]);
        }
        $this->expectInvalidParamException();
        $this->validate($body, $this->getApi($this->body(), false)->getValidationRuleForCreate());
    }

    public function dataProviderForInvalidBodies(): array
    {
        return [
            'no remark' => [[], 'remark'],
            'empty remark' => [['remark' => '']],
            'long remark' => [['remark' => str_repeat('x', 256)]],
            'no employees' => [['empNumbers' => []]],
            'over a thousand' => [['empNumbers' => range(1, 1001)]],
            'bad weekday' => [['weekdays' => ['Funday']]],
            'no weekdays' => [['weekdays' => []]],
            'bad date' => [['effectiveFrom' => 'soon']],
        ];
    }

    public function testNonMondayAndBlankRemarkAre422(): void
    {
        foreach ([['effectiveFrom' => '2026-12-15'], ['remark' => '   ']] as $changes) {
            $api = $this->getApi($this->body($changes), false);
            try {
                $api->create();
                $this->fail('InvalidParamException expected');
            } catch (InvalidParamException $e) {
                $this->assertArrayHasKey(key($changes), $e->getErrorBag());
            }
        }
    }
}
