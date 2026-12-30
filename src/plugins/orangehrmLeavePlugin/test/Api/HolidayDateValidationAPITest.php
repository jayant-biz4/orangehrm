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

namespace OrangeHRM\Tests\Leave\Api;

use DateTime;
use OrangeHRM\Config\Config;
use OrangeHRM\Core\Api\V2\RequestParams;
use OrangeHRM\Core\Service\DateTimeHelperService;
use OrangeHRM\Entity\Holiday;
use OrangeHRM\Framework\Cache\FilesystemAdapter;
use OrangeHRM\Framework\Services;
use OrangeHRM\Leave\Api\HolidayDateValidationAPI;
use OrangeHRM\Leave\Dao\HolidayDao;
use OrangeHRM\Leave\Service\HolidayService;
use OrangeHRM\Tests\Util\EndpointTestCase;
use OrangeHRM\Tests\Util\MockObject;
use OrangeHRM\Tests\Util\TestDataService;

/**
 * @group Leave
 * @group APIv2
 */
class HolidayDateValidationAPITest extends EndpointTestCase
{
    private function getApi(?array $result, array $query, ?callable $check = null): HolidayDateValidationAPI
    {
        $holidayService = $this->getMockBuilder(HolidayService::class)
            ->onlyMethods(['validateHolidayGroup', 'getHolidayDao'])
            ->getMock();
        $holidayDao = $this->getMockBuilder(HolidayDao::class)
            ->onlyMethods(['getHolidayById', 'getGroupOf'])
            ->getMock();
        $holidayDao->method('getHolidayById')->willReturnCallback(function (int $id) {
            $holiday = new Holiday();
            $holiday->setId($id);
            return $holiday;
        });
        $holidayDao->method('getGroupOf')->willReturnCallback(fn (Holiday $holiday) => [$holiday]);
        $holidayService->method('getHolidayDao')->willReturn($holidayDao);
        $holidayService->expects($this->once())
            ->method('validateHolidayGroup')
            ->willReturnCallback(
                function (DateTime $date, bool $recurring, array $locationIds, array $excludeIds) use ($result, $check) {
                    if ($check) {
                        $check($date, $recurring, $locationIds, $excludeIds);
                    }
                    return $result;
                }
            );
        $this->createKernelWithMockServices([Services::DATETIME_HELPER_SERVICE => new DateTimeHelperService()]);

        /** @var MockObject&HolidayDateValidationAPI $api */
        $api = $this->getApiEndpointMockBuilder(
            HolidayDateValidationAPI::class,
            [RequestParams::PARAM_TYPE_QUERY => $query]
        )->onlyMethods(['getHolidayService'])->getMock();
        $api->method('getHolidayService')->willReturn($holidayService);
        return $api;
    }

    public function testValidDate(): void
    {
        $api = $this->getApi(null, ['date' => '2030-01-01']);
        $this->assertEquals(['valid' => true, 'reason' => null, 'location' => null], $api->getAll()->normalize());
    }

    public function testClash(): void
    {
        $api = $this->getApi(
            ['reason' => HolidayService::VALIDATION_CLASH, 'location' => ['id' => 2, 'name' => 'Kandy']],
            ['date' => '2030-01-01', 'recurring' => 'true']
        );
        $this->assertEquals(
            ['valid' => false, 'reason' => 'clash', 'location' => ['id' => 2, 'name' => 'Kandy']],
            $api->getAll()->normalize()
        );
    }

    public function testUpdateExcludesSelf(): void
    {
        $api = $this->getApi(
            null,
            ['date' => '2030-01-01', 'holidayId' => 9],
            function (DateTime $date, bool $recurring, array $locationIds, array $excludeIds) {
                $this->assertSame([9], $excludeIds);
                $this->assertSame('2030-01-01', $date->format('Y-m-d'));
                $this->assertFalse($recurring);
                $this->assertSame([], $locationIds);
            }
        );
        $api->getAll();
    }

    // Real services over HolidayService.yml (Colombo 1, Kandy 2 with Kandy Fair on 2027-04-01, Galle 3)

    private function realApi(array $query): HolidayDateValidationAPI
    {
        return new HolidayDateValidationAPI($this->getRequest($query));
    }

    private function loadGroupFixtures(): void
    {
        TestDataService::populate(
            Config::get(Config::PLUGINS_DIR) . '/orangehrmLeavePlugin/test/fixtures/HolidayService.yml'
        );
        $cache = new FilesystemAdapter();
        $cache->clear();
        $this->createKernelWithMockServices([
            Services::CACHE => $cache,
            Services::DATETIME_HELPER_SERVICE => new DateTimeHelperService(),
            Services::HOLIDAY_SERVICE => new HolidayService(),
        ]);
    }

    public function testValidationLeavesOutTheWholeGroup(): void
    {
        $this->loadGroupFixtures();
        $rows = (new HolidayService())->createHolidayGroup('Holi', new DateTime('2027-06-10'), false, 8, [1, 2]);
        $first = $rows[0]->getId();

        $this->assertEquals(
            ['valid' => true, 'reason' => null, 'location' => null],
            $this->realApi(['date' => '2027-06-10', 'holidayId' => $first, 'locationIds' => ['1', '2']])
                ->getAll()->normalize()
        );
        $this->assertEquals(
            ['valid' => false, 'reason' => 'clash', 'location' => ['id' => 2, 'name' => 'Kandy']],
            $this->realApi(['date' => '2027-04-01', 'holidayId' => $first, 'locationIds' => ['1', '2']])
                ->getAll()->normalize()
        );
    }

    public function testBothLocationParamsLocationIdsWins(): void
    {
        $this->loadGroupFixtures();
        $this->assertEquals(
            ['valid' => false, 'reason' => 'clash', 'location' => ['id' => 2, 'name' => 'Kandy']],
            $this->realApi(['date' => '2027-04-01', 'locationId' => '1', 'locationIds' => ['2']])
                ->getAll()->normalize()
        );
    }

    public function testValidationLocationIdAloneStillWorks(): void
    {
        $this->loadGroupFixtures();
        $this->assertEquals(
            ['valid' => true, 'reason' => null, 'location' => null],
            $this->realApi(['date' => '2027-04-01', 'locationId' => '1'])->getAll()->normalize()
        );
        $this->assertEquals(
            ['valid' => false, 'reason' => 'clash', 'location' => ['id' => 2, 'name' => 'Kandy']],
            $this->realApi(['date' => '2027-04-01', 'locationId' => '2'])->getAll()->normalize()
        );
    }

    public function testLocationIdsRule(): void
    {
        $this->loadGroupFixtures();
        $rules = (new HolidayDateValidationAPI($this->getRequest()))->getValidationRuleForGetAll();
        $this->assertTrue($this->validate(['date' => '2027-04-01', 'recurring' => 'false', 'locationIds' => ['1', '3']], $rules));
        $this->expectInvalidParamException();
        $this->validate(['date' => '2027-04-01', 'recurring' => 'false', 'locationIds' => ['1', '999']], $rules);
    }

    public function testNotImplemented(): void
    {
        $api = new HolidayDateValidationAPI($this->getRequest());
        $this->expectNotImplementedException();
        $api->create();
    }
}
