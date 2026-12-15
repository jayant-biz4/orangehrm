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
use OrangeHRM\Installer\Migration\Fork\AttendanceSources\SchemaUpdate as AttendanceSourcesSchemaUpdate;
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
        // Sources: the built-in ones, essl (office presence, its module on) and teams (not office presence)
        $connection = $this->getEntityManager()->getConnection();
        foreach (AttendanceSourcesSchemaUpdate::BUILT_IN_SOURCES as $key) {
            AttendanceSourcesSchemaUpdate::insertSource($connection, $key, null, false);
        }
        AttendanceSourcesSchemaUpdate::insertSource($connection, 'essl', 'essl_device', true);
        AttendanceSourcesSchemaUpdate::insertSource($connection, 'teams', 'teams_bot', false);
        $this->setEsslModuleStatus(true);
    }

    protected function tearDown(): void
    {
        TestDataService::truncateSpecificTables([WfoHistory::class, WfoSetting::class]);
        $this->getEntityManager()->getConnection()
            ->executeStatement("DELETE FROM ohrm_attendance_source WHERE source_key = 'nodefinition'");
    }

    /**
     * Update in place: rows of other tables may point at the module
     */
    private function setEsslModuleStatus(bool $enabled): void
    {
        $connection = $this->getEntityManager()->getConnection();
        if ($connection->fetchOne("SELECT id FROM ohrm_module WHERE name = 'essl_device'") === false) {
            $connection->insert('ohrm_module', ['name' => 'essl_device', 'status' => 0, 'display_name' => 'eSSL Device']);
        }
        $connection->update('ohrm_module', ['status' => $enabled ? 1 : 0], ['name' => 'essl_device']);
    }

    private function getSettingsOutput(): array
    {
        $testCaseParams = $this->getTestCases('WfoSettingsAPITestCases.yaml', 'GetOne')['Get settings - defaults'][0];
        $this->createKernelWithMockServices([Services::AUTH_USER => $this->getMockAuthUser($testCaseParams)]);
        $this->registerMockDateTimeHelper($testCaseParams);
        $api = $this->getApiEndpointMock(WfoSettingsAPI::class, $testCaseParams);
        return $api->getOne()->normalize();
    }

    private function setPresenceSourcesConfig(string $value): void
    {
        $this->getEntityManager()->getConnection()
            ->update('hs_hr_config', ['value' => $value], ['name' => 'wfo.presence_sources']);
    }

    public function testGetWithEsslModuleOff(): void
    {
        $this->populateFixtures('WfoSettings.yaml', null, true);
        $this->setEsslModuleStatus(false);
        $data = $this->getSettingsOutput();

        $this->assertEquals(['essl'], $data['presenceSources']);
        $this->assertEquals([['key' => 'essl', 'active' => false]], $data['availableSources']);
        $this->assertFalse($data['presenceSourceActive']);
    }

    public function testGetWithConfiguredSourceWithoutRow(): void
    {
        $this->populateFixtures('WfoSettings.yaml', null, true);
        $this->setPresenceSourcesConfig('["gone"]');
        $data = $this->getSettingsOutput();

        $this->assertEquals(['gone'], $data['presenceSources']);
        $this->assertFalse($data['presenceSourceActive']);
    }

    public function testGetWithConfiguredSourceWithoutDefinition(): void
    {
        $this->populateFixtures('WfoSettings.yaml', null, true);
        AttendanceSourcesSchemaUpdate::insertSource(
            $this->getEntityManager()->getConnection(),
            'nodefinition',
            null,
            true
        );
        $this->setPresenceSourcesConfig('["nodefinition"]');
        $data = $this->getSettingsOutput();

        $this->assertFalse($data['presenceSourceActive']);
    }

    public function testUpdateWithoutPresenceSourcesKeepsThem(): void
    {
        $testCaseParams = $this->getTestCases('WfoSettingsAPITestCases.yaml', 'Update')['Update makeupWeeks from today'][0];
        $this->populateFixtures('WfoSettings.yaml', null, true);
        $this->setPresenceSourcesConfig('["essl","teams"]');
        $this->createKernelWithMockServices([Services::AUTH_USER => $this->getMockAuthUser($testCaseParams)]);
        $this->registerMockDateTimeHelper($testCaseParams);
        $this->getApiEndpointMock(WfoSettingsAPI::class, $testCaseParams)->update();

        $this->assertEquals('["essl","teams"]', $this->getEntityManager()->getConnection()->fetchOne(
            "SELECT value FROM hs_hr_config WHERE name = 'wfo.presence_sources'"
        ));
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
