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
use OrangeHRM\Framework\Services;
use OrangeHRM\Tests\Util\EndpointIntegrationTestCase;
use OrangeHRM\Tests\Util\Integration\TestCaseParams;
use OrangeHRM\Tests\Util\TestDataService;
use OrangeHRM\Wfo\Api\WfoClientPostingUploadAPI;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/**
 * Fork patch (WFO)
 * WfoEmployeeSetup.yaml: the user is HR user 1 (employee 1)
 * @group Wfo
 * @group APIv2
 */
class WfoClientPostingUploadAPITest extends EndpointIntegrationTestCase
{
    private ?ArrayAdapter $cache = null;
    private bool $populated = false;

    protected function tearDown(): void
    {
        TestDataService::truncateSpecificTables([
            WfoHistory::class,
            WfoClientPosting::class,
            WfoAssignment::class,
            WfoPolicyVersion::class,
            WfoPolicy::class,
            User::class,
            Employee::class,
        ]);
    }

    private function getApi(array $body, bool $withClock = false): WfoClientPostingUploadAPI
    {
        if (!$this->populated) {
            $this->populated = true;
            $this->populateFixtures('WfoEmployeeSetup.yaml', null, true);
        }
        $testCaseParams = new TestCaseParams();
        $testCaseParams->setUserId(1);
        $withClock && $testCaseParams->setNowFromArray(['datetime' => '2026-12-12 10:00:00', 'timezone' => 'UTC']);
        $this->createKernelWithMockServices([
            Services::AUTH_USER => $this->getMockAuthUser($testCaseParams),
            Services::CACHE => $this->cache ??= new ArrayAdapter(),
        ]);
        $withClock && $this->registerMockDateTimeHelper($testCaseParams);
        return $this->getApiEndpointMockBuilder(WfoClientPostingUploadAPI::class, [
            RequestParams::PARAM_TYPE_ATTRIBUTE => ['id' => 0],
            RequestParams::PARAM_TYPE_BODY => $body,
        ])->onlyMethods([])->getMock();
    }

    public function testChecksThenSaves(): void
    {
        $csv = "Employee Id,Client,From,To\nE004,Acme,2027-01-04,2027-01-31\n";
        $body = ['file' => ['name' => 'postings.csv', 'type' => 'text/csv', 'size' => strlen($csv), 'base64' => base64_encode($csv)]];
        $api = $this->getApi($body);
        $this->assertTrue($this->validate($body + ['id' => 0], $api->getValidationRuleForCreate()));
        $checked = $api->create()->normalize();
        $this->assertSame('OK', $checked['rows'][0]['status']);
        $this->assertSame(['total' => 1, 'valid' => 1, 'warnings' => 0, 'errors' => 0], $checked['counts']);

        $body = ['uploadId' => $checked['uploadId']];
        $api = $this->getApi($body, true);
        $this->assertTrue($this->validate($body + ['id' => 0], $api->getValidationRuleForUpdate()));
        $saved = $api->update()->normalize();
        $this->assertSame([], $saved['rows'][0]['errors']);
        $this->assertSame(['total' => 1, 'saved' => 1, 'failed' => 0], $saved['counts']);
        $this->assertTrue($saved['rows'][0]['saved']);
    }

    public function testBadUploadIdIsRefused(): void
    {
        $api = $this->getApi(['uploadId' => 'x']);
        $this->expectInvalidParamException();
        $this->validate(['uploadId' => 'x', 'id' => 0], $api->getValidationRuleForUpdate());
    }
}
