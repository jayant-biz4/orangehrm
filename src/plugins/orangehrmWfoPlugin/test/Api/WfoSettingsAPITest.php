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

use OrangeHRM\Core\Api\V2\Exception\NotImplementedException;
use OrangeHRM\Entity\WfoHistory;
use OrangeHRM\Entity\WfoSetting;
use OrangeHRM\Framework\Services;
use OrangeHRM\Tests\Util\EndpointIntegrationTestCase;
use OrangeHRM\Tests\Util\Integration\TestCaseParams;
use OrangeHRM\Tests\Util\TestDataService;
use OrangeHRM\Wfo\Api\WfoSettingsAPI;

/**
 * @group Wfo
 * @group APIv2
 */
class WfoSettingsAPITest extends EndpointIntegrationTestCase
{
    protected function setUp(): void
    {
        TestDataService::truncateSpecificTables([WfoHistory::class]);
    }

    protected function tearDown(): void
    {
        TestDataService::truncateSpecificTables([WfoHistory::class, WfoSetting::class]);
    }

    /**
     * @dataProvider dataProviderForTestGetOne
     */
    public function testGetOne(TestCaseParams $testCaseParams): void
    {
        $this->populateFixtures('WfoSettings.yaml', null, true);
        $this->createKernelWithMockServices([Services::AUTH_USER => $this->getMockAuthUser($testCaseParams)]);
        $this->registerServices($testCaseParams);
        $this->registerMockDateTimeHelper($testCaseParams);
        $api = $this->getApiEndpointMock(WfoSettingsAPI::class, $testCaseParams);
        $this->assertValidTestCase($api, 'getOne', $testCaseParams);
    }

    public function dataProviderForTestGetOne(): array
    {
        return $this->getTestCases('WfoSettingsAPITestCases.yaml', 'GetOne');
    }

    /**
     * @dataProvider dataProviderForTestUpdate
     */
    public function testUpdate(TestCaseParams $testCaseParams): void
    {
        $this->populateFixtures('WfoSettings.yaml', null, true);
        $this->createKernelWithMockServices([Services::AUTH_USER => $this->getMockAuthUser($testCaseParams)]);
        $this->registerServices($testCaseParams);
        $this->registerMockDateTimeHelper($testCaseParams);
        $api = $this->getApiEndpointMock(WfoSettingsAPI::class, $testCaseParams);
        $this->assertValidTestCase($api, 'update', $testCaseParams);
    }

    public function dataProviderForTestUpdate(): array
    {
        return $this->getTestCases('WfoSettingsAPITestCases.yaml', 'Update');
    }

    public function testUpdateWritesVersionedRowOnlyForChangedKeysAndOneHistory(): void
    {
        $testCaseParams = $this->getTestCases('WfoSettingsAPITestCases.yaml', 'Update')['Update makeupWeeks from today'][0];
        $this->populateFixtures('WfoSettings.yaml', null, true);
        $this->createKernelWithMockServices([Services::AUTH_USER => $this->getMockAuthUser($testCaseParams)]);
        $this->registerMockDateTimeHelper($testCaseParams);
        $api = $this->getApiEndpointMock(WfoSettingsAPI::class, $testCaseParams);
        $api->update();
        // saving the same effective date again updates the row instead of adding one
        $api = $this->getApiEndpointMock(WfoSettingsAPI::class, $testCaseParams);
        $api->update();

        $rows = $this->getEntityManager()->getRepository(WfoSetting::class)
            ->findBy(['effectiveFrom' => new \DateTime('2026-12-12')]);
        $changed = array_map(fn (WfoSetting $s) => $s->getName() . '=' . $s->getValue(), $rows);
        sort($changed);
        $this->assertEquals(['allow_makeup_before=1', 'makeup_weeks=3'], $changed);
        $this->assertCount(2, $this->getEntityManager()->getRepository(WfoHistory::class)->findAll());
    }

    public function testFutureDatedChangeIsLoggedWithDifferentOldAndNewValues(): void
    {
        $testCaseParams = $this->getTestCases('WfoSettingsAPITestCases.yaml', 'Update')['Update makeupWeeks from today'][0];
        $this->populateFixtures('WfoSettings.yaml', null, true);
        $this->createKernelWithMockServices([Services::AUTH_USER => $this->getMockAuthUser($testCaseParams)]);
        $this->registerMockDateTimeHelper($testCaseParams);
        $testCaseParams->setBody(
            [WfoSettingsAPI::PARAMETER_EFFECTIVE_FROM => '2026-12-26'] + $testCaseParams->getBody()
        );
        $api = $this->getApiEndpointMock(WfoSettingsAPI::class, $testCaseParams);
        $api->update();

        /** @var WfoHistory $history */
        $history = $this->getEntityManager()->getRepository(WfoHistory::class)->findAll()[0];
        $this->assertEquals('2', $history->getOldValue()['makeup_weeks']);
        $this->assertEquals('3', $history->getNewValue()['makeup_weeks']);
    }

    public function testDeleteIsNotImplemented(): void
    {
        $api = new WfoSettingsAPI($this->getRequest());
        $this->expectException(NotImplementedException::class);
        $api->delete();
    }

    public function testGetValidationRuleForDeleteIsNotImplemented(): void
    {
        $api = new WfoSettingsAPI($this->getRequest());
        $this->expectException(NotImplementedException::class);
        $api->getValidationRuleForDelete();
    }
}
