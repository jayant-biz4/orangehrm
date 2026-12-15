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

namespace OrangeHRM\Tests\Wfo\Service;

use DateTime;
use DateTimeZone;
use OrangeHRM\Config\Config;
use OrangeHRM\Core\Api\V2\Exception\InvalidParamException;
use OrangeHRM\Core\Service\DateTimeHelperService;
use OrangeHRM\Entity\WfoSetting;
use OrangeHRM\Framework\Services;
use OrangeHRM\Tests\Util\KernelTestCase;
use OrangeHRM\Tests\Util\TestDataService;
use OrangeHRM\Wfo\Service\WfoSettingsService;

/**
 * @group Wfo
 * @group Service
 */
class WfoSettingsServiceTest extends KernelTestCase
{
    public function testSaveSettingsRejectsPastEffectiveFrom(): void
    {
        TestDataService::populate(
            Config::get(Config::PLUGINS_DIR) . '/orangehrmWfoPlugin/test/fixtures/WfoSettings.yaml'
        );
        $helper = $this->getMockBuilder(DateTimeHelperService::class)
            ->onlyMethods(['getNow'])
            ->getMock();
        $helper->method('getNow')->willReturn(new DateTime('2026-12-12 10:00:00', new DateTimeZone('UTC')));
        $this->createKernelWithMockServices([Services::DATETIME_HELPER_SERVICE => $helper]);

        $this->expectException(InvalidParamException::class);
        (new WfoSettingsService())->saveSettings(
            [WfoSettingsService::MAKEUP_WEEKS => '3'],
            new DateTime('2026-12-11')
        );
    }

    protected function tearDown(): void
    {
        TestDataService::truncateSpecificTables([WfoSetting::class]);
    }

    public function testNormalisePresenceSources(): void
    {
        $service = new WfoSettingsService();
        $this->assertSame('["essl","teams"]', $service->normalisePresenceSources(['teams', 'essl', 'teams']));
    }

    public function testInvalidStoredPresenceSourcesReadAsNone(): void
    {
        $service = $this->getMockBuilder(WfoSettingsService::class)->onlyMethods(['getConfig'])->getMock();
        $service->method('getConfig')->willReturn('not json');
        $this->assertSame([], $service->getPresenceSources());
    }
}
