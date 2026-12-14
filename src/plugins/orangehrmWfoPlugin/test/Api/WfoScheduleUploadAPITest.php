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

use OrangeHRM\Core\Api\V2\RequestParams;
use OrangeHRM\Entity\Employee;
use OrangeHRM\Entity\User;
use OrangeHRM\Entity\WfoAssignment;
use OrangeHRM\Entity\WfoClientPosting;
use OrangeHRM\Entity\WfoHistory;
use OrangeHRM\Entity\WfoPolicy;
use OrangeHRM\Entity\WfoPolicyVersion;
use OrangeHRM\Entity\WfoSchedule;
use OrangeHRM\Framework\Services;
use OrangeHRM\Tests\Util\EndpointIntegrationTestCase;
use OrangeHRM\Tests\Util\Integration\TestCaseParams;
use OrangeHRM\Tests\Util\TestDataService;
use OrangeHRM\Wfo\Api\WfoScheduleUploadAPI;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/**
 * @group Wfo
 * @group APIv2
 */
class WfoScheduleUploadAPITest extends EndpointIntegrationTestCase
{
    protected function tearDown(): void
    {
        TestDataService::truncateSpecificTables([
            WfoHistory::class,
            WfoSchedule::class,
            WfoClientPosting::class,
            WfoAssignment::class,
            WfoPolicyVersion::class,
            WfoPolicy::class,
            User::class,
            Employee::class,
        ]);
    }

    private ?ArrayAdapter $cache = null;

    private function getApi(array $body, bool $withClock = true): WfoScheduleUploadAPI
    {
        $this->populateFixtures('WfoEmployeeSetup.yaml', null, true);
        $testCaseParams = new TestCaseParams();
        $testCaseParams->setUserId(1);
        $withClock && $testCaseParams->setNowFromArray(['datetime' => '2026-12-12 10:00:00', 'timezone' => 'UTC']);
        $this->createKernelWithMockServices([
            Services::AUTH_USER => $this->getMockAuthUser($testCaseParams),
            Services::CACHE => $this->cache ??= new ArrayAdapter(),
        ]);
        $this->registerMockDateTimeHelper($testCaseParams);
        return $this->getApiEndpointMockBuilder(WfoScheduleUploadAPI::class, [
            RequestParams::PARAM_TYPE_ATTRIBUTE => ['id' => 0],
            RequestParams::PARAM_TYPE_BODY => $body,
        ])->onlyMethods([])->getMock();
    }

    public function testChecksThenSavesThroughTheRoute(): void
    {
        $csv = "Employee Id,Weekdays,Effective from\nE007,\"Mon,Wed\",2026-12-21\n";
        $body = ['file' => ['name' => 'plan.csv', 'type' => 'text/csv', 'size' => strlen($csv), 'base64' => base64_encode($csv)]];
        $api = $this->getApi($body);
        $this->assertTrue($this->validate($body + ['id' => 0], $api->getValidationRuleForCreate()));
        $checked = $api->create()->normalize();
        $this->assertSame([], $checked['rows'][0]['errors']);

        $body = ['uploadId' => $checked['uploadId']];
        $api = $this->getApi($body);
        $this->assertTrue($this->validate($body + ['id' => 0], $api->getValidationRuleForUpdate()));
        $this->assertTrue($api->update()->normalize()['rows'][0]['saved']);
    }

    public function testRefusesOtherFileTypes(): void
    {
        $body = ['file' => ['name' => 'plan.pdf', 'type' => 'application/pdf', 'size' => 1, 'base64' => base64_encode('x')]];
        $this->expectInvalidParamException();
        $this->validate($body + ['id' => 0], $this->getApi($body, false)->getValidationRuleForCreate());
    }
}
