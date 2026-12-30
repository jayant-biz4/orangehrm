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
use OrangeHRM\Core\Api\CommonParams;
use OrangeHRM\Core\Api\V2\RequestParams;
use OrangeHRM\Core\Api\V2\Exception\InvalidParamException;
use OrangeHRM\Core\Service\DateTimeHelperService;
use OrangeHRM\Entity\Holiday;
use OrangeHRM\Framework\Cache\FilesystemAdapter;
use OrangeHRM\Framework\Services;
use OrangeHRM\Leave\Api\HolidayAPI;
use OrangeHRM\Leave\Dao\HolidayDao;
use OrangeHRM\Leave\Dto\HolidaySearchFilterParams;
use OrangeHRM\Leave\Service\HolidayService;
use OrangeHRM\ORM\Doctrine;
use OrangeHRM\Tests\Util\EndpointTestCase;
use OrangeHRM\Tests\Util\MockObject;
use OrangeHRM\Tests\Util\TestDataService;

/**
 * @group Leave
 * @group APIv2
 */
class HolidayAPITest extends EndpointTestCase
{
    protected function loadFixtures(): void
    {
        $this->fixture = Config::get(
            Config::PLUGINS_DIR
        ) . '/orangehrmLeavePlugin/test/fixtures/HolidayDao.yml';
        TestDataService::populate($this->fixture);
    }

    public function testGetOne(): void
    {
        $holidayDao = $this->getMockBuilder(HolidayDao::class)
            ->onlyMethods(['getHolidayById', 'getGroupOf'])
            ->getMock();

        $holiday = new Holiday();
        $holiday->setId(1);
        $holiday->setRecurring(true);
        $holiday->setName('Christmas');
        $holiday->setDate(new DateTime('2021-12-25'));
        $holiday->setLength(0);

        $holidayDao->expects($this->exactly(1))
            ->method('getHolidayById')
            ->with(1)
            ->will($this->returnValue($holiday));
        $holidayDao->expects($this->once())
            ->method('getGroupOf')
            ->with($holiday)
            ->willReturn([$holiday]);

        $holidayService = $this->getMockBuilder(HolidayService::class)
            ->onlyMethods(['getHolidayDao'])
            ->getMock();

        $holidayService->expects($this->exactly(2))
            ->method('getHolidayDao')
            ->willReturn($holidayDao);

        $this->createKernelWithMockServices(
            [
                Services::DATETIME_HELPER_SERVICE => new DateTimeHelperService(),
            ]
        );

        /** @var MockObject&HolidayAPI $api */
        $api = $this->getApiEndpointMockBuilder(
            HolidayAPI::class,
            [
                RequestParams::PARAM_TYPE_ATTRIBUTE => [
                    CommonParams::PARAMETER_ID => 1
                ]
            ]
        )->onlyMethods(['getHolidayService'])
            ->getMock();
        $api->expects($this->exactly(2))
            ->method('getHolidayService')
            ->will($this->returnValue($holidayService));

        $result = $api->getOne();
        $this->assertEquals(
            [
                "id" => 1,
                "name" => "Christmas",
                "date" => "2021-12-25",
                "recurring" => true,
                "length" => 0,
                "lengthName" => "Full Day",
                "location" => null,
                "ids" => [1],
                "locations" => [],
            ],
            $result->normalize()
        );
    }

    public function testGetValidationRuleForGetOne(): void
    {
        $api = new HolidayAPI($this->getRequest());
        $rules = $api->getValidationRuleForGetOne();
        $this->assertTrue(
            $this->validate(
                [CommonParams::PARAMETER_ID => 1],
                $rules
            )
        );
    }

    public function testUpdate()
    {
        $holidayDao = $this->getMockBuilder(HolidayDao::class)
            ->onlyMethods(['saveHoliday', 'getHolidayById'])
            ->getMock();

        $holiday = new Holiday();
        $holiday->setId(1);
        $holiday->setRecurring(true);
        $holiday->setName('Christmas');
        $holiday->setDate(new DateTime('2021-12-25'));
        $holiday->setLength(0);

        $holidayDao->expects($this->exactly(1))
            ->method('getHolidayById')
            ->with(1)
            ->willReturn($holiday);

        $holidayDao->expects($this->exactly(1))
            ->method('saveHoliday')
            ->will(
                $this->returnCallback(
                    function (Holiday $holiday) {
                        return $holiday;
                    }
                )
            );

        $holidayService = $this->getMockBuilder(HolidayService::class)
            ->onlyMethods(['getHolidayDao', 'getCache', 'validateHoliday'])
            ->getMock();

        $holidayService->expects($this->exactly(1))
            ->method('getCache');

        $holidayService->method('validateHoliday')->willReturn(null);

        $holidayService->expects($this->exactly(2))
            ->method('getHolidayDao')
            ->willReturn($holidayDao);

        $this->createKernelWithMockServices(
            [
                Services::DATETIME_HELPER_SERVICE => new DateTimeHelperService(),
            ]
        );

        /** @var MockObject&HolidayAPI $api */
        $api = $this->getApiEndpointMockBuilder(
            HolidayAPI::class,
            [
                RequestParams::PARAM_TYPE_ATTRIBUTE => [
                    CommonParams::PARAMETER_ID => 1
                ],
                RequestParams::PARAM_TYPE_BODY => [
                    HolidayAPI::PARAMETER_NAME => 'Christmas',
                    HolidayAPI::PARAMETER_DATE => '2021-12-25',
                    HolidayAPI::PARAMETER_LENGTH => 0,
                    HolidayAPI::PARAMETER_RECURRING => true,
                ]
            ]
        )->onlyMethods(['getHolidayService'])
            ->getMock();
        $api->expects($this->exactly(3))
            ->method('getHolidayService')
            ->will($this->returnValue($holidayService));

        $result = $api->update();
        $this->assertEquals(
            [
                "id" => 1,
                "name" => "Christmas",
                "date" => "2021-12-25",
                "recurring" => true,
                "length" => 0,
                "lengthName" => "Full Day",
                "location" => null
            ],
            $result->normalize()
        );
    }

    public function testGetValidationRuleForUpdate(): void
    {
        $api = new HolidayAPI($this->getRequest());
        $rules = $api->getValidationRuleForUpdate();
        $this->assertTrue(
            $this->validate(
                [
                    CommonParams::PARAMETER_ID => 1,
                    HolidayAPI::PARAMETER_NAME => 'Christmas',
                    HolidayAPI::PARAMETER_DATE => '2021-12-25',
                    HolidayAPI::PARAMETER_LENGTH => 0,
                    HolidayAPI::PARAMETER_RECURRING => true,
                ],
                $rules
            )
        );
    }

    public function testDelete()
    {
        $holidayDao = $this->getMockBuilder(HolidayDao::class)
            ->onlyMethods(['deleteHolidays'])
            ->getMock();

        $holiday = new Holiday();
        $holiday->setId(1);
        $holiday->setRecurring(true);
        $holiday->setName('Christmas');
        $holiday->setDate(new DateTime('2021-12-25'));
        $holiday->setLength(0);

        $holidayDao->expects($this->exactly(0))
            ->method('deleteHolidays')
            ->with([1])
            ->willReturn(1);

        $holidayService = $this->getMockBuilder(HolidayService::class)
            ->onlyMethods(['getHolidayDao'])
            ->getMock();

        $holidayService->expects($this->exactly(0))
            ->method('getHolidayDao')
            ->willReturn($holidayDao);

        /** @var MockObject&HolidayAPI $api */
        $api = $this->getApiEndpointMockBuilder(
            HolidayAPI::class,
            [
                RequestParams::PARAM_TYPE_ATTRIBUTE => [],
                RequestParams::PARAM_TYPE_BODY => [
                    CommonParams::PARAMETER_IDS => [1],
                ]
            ]
        )->onlyMethods(['getHolidayService'])
            ->getMock();

        $this->expectRecordNotFoundException();
        $result = $api->delete();
    }

    public function testGetValidationRuleForDelete(): void
    {
        $api = new HolidayAPI($this->getRequest());
        $rules = $api->getValidationRuleForDelete();
        $this->assertTrue(
            $this->validate(
                [
                    CommonParams::PARAMETER_IDS => [1],
                ],
                $rules
            )
        );
    }

    public function testCreate()
    {
        $this->loadFixtures();

        $holidayDao = $this->getMockBuilder(HolidayDao::class)
            ->onlyMethods(['saveHoliday', 'getHolidayById'])
            ->getMock();

        $holiday = new Holiday();
        $holiday->setId(1);
        $holiday->setRecurring(true);
        $holiday->setName('Christmas');
        $holiday->setDate(new DateTime('2021-12-25'));
        $holiday->setLength(0);

        $holidayDao->expects($this->never())
            ->method('getHolidayById')
            ->with(1, 1)
            ->willReturn($holiday);

        $holidayDao->expects($this->once())
            ->method('saveHoliday')
            ->will(
                $this->returnCallback(
                    function (Holiday $holiday) {
                        $holiday->setId(1);
                        return $holiday;
                    }
                )
            );

        $holidayService = $this->getMockBuilder(HolidayService::class)
            ->onlyMethods(['getHolidayDao', 'getCache', 'validateHoliday'])
            ->getMock();

        $holidayService->method('validateHoliday')->willReturn(null);

        $holidayService->expects($this->once())
            ->method('getHolidayDao')
            ->willReturn($holidayDao);

        $holidayService->expects($this->exactly(1))
            ->method('getCache');

        $this->createKernelWithMockServices(
            [
                Services::EMPLOYEE_SERVICE => $holidayService,
                Services::DATETIME_HELPER_SERVICE => new DateTimeHelperService(),
            ]
        );

        /** @var MockObject&HolidayAPI $api */
        $api = $this->getApiEndpointMockBuilder(
            HolidayAPI::class,
            [
                RequestParams::PARAM_TYPE_ATTRIBUTE => [],
                RequestParams::PARAM_TYPE_BODY => [
                    HolidayAPI::PARAMETER_NAME => 'Christmas',
                    HolidayAPI::PARAMETER_DATE => '2021-12-25',
                    HolidayAPI::PARAMETER_LENGTH => 0,
                    HolidayAPI::PARAMETER_RECURRING => true,
                ]
            ]
        )->onlyMethods(['getHolidayService'])
            ->getMock();
        $api->expects($this->exactly(2))
            ->method('getHolidayService')
            ->will($this->returnValue($holidayService));

        $result = $api->create();
        $this->assertEquals(
            [
                "id" => 1,
                "name" => "Christmas",
                "date" => "2021-12-25",
                "recurring" => true,
                "length" => 0,
                "lengthName" => "Full Day",
                "location" => null
            ],
            $result->normalize()
        );
    }

    public function testGetValidationRuleForCreate(): void
    {
        $api = new HolidayAPI($this->getRequest());
        $rules = $api->getValidationRuleForCreate();
        $this->assertTrue(
            $this->validate(
                [
                    HolidayAPI::PARAMETER_NAME => 'Christmas',
                    HolidayAPI::PARAMETER_DATE => '2021-12-25',
                    HolidayAPI::PARAMETER_LENGTH => 0,
                    HolidayAPI::PARAMETER_RECURRING => true,
                ],
                $rules
            )
        );
    }

    public function testGetAll()
    {
        $holidayService = $this->getMockBuilder(HolidayService::class)
            ->onlyMethods(['searchHolidays', 'searchHolidaysCount'])
            ->getMock();

        $holiday1 = new Holiday();
        $holiday1->setId(1);
        $holiday1->setRecurring(true);
        $holiday1->setName('Christmas');
        $holiday1->setDate(new DateTime('2021-12-25'));
        $holiday1->setLength(0);

        $holiday2 = new Holiday();
        $holiday2->setId(2);
        $holiday2->setRecurring(false);
        $holiday2->setName('Special');
        $holiday2->setDate(new DateTime('2021-08-21'));
        $holiday2->setLength(4);

        $holidayService->expects($this->exactly(1))
            ->method('searchHolidays')
            ->willReturn([$holiday1, $holiday2]);

        $holidayService->expects($this->exactly(1))
            ->method('searchHolidaysCount')
            ->willReturn(2);


        /** @var MockObject&HolidayAPI $api */
        $api = $this->getApiEndpointMockBuilder(
            HolidayAPI::class,
            [
                RequestParams::PARAM_TYPE_QUERY => [
                    HolidayAPI::FILTER_FROM_DATE => '2021-01-01',
                    HolidayAPI::FILTER_TO_DATE => '2021-12-31',
                ]
            ]
        )->onlyMethods(['getHolidayService'])
            ->getMock();
        $api->expects($this->exactly(2))
            ->method('getHolidayService')
            ->will($this->returnValue($holidayService));

        $this->createKernelWithMockServices(
            [
                Services::DATETIME_HELPER_SERVICE => new DateTimeHelperService(),
            ]
        );
        $result = $api->getAll();
        $this->assertEquals(
            [
                [
                    "id" => 1,
                    "name" => "Christmas",
                    "length" => 0,
                    "recurring" => true,
                    "date" => "2021-12-25",
                    'lengthName' => 'Full Day',
                    'location' => null
                ],
                [
                    "id" => 2,
                    "name" => "Special",
                    "length" => 4,
                    "recurring" => false,
                    "date" => "2021-08-21",
                    'lengthName' => 'Half Day',
                    'location' => null
                ]
            ],
            $result->normalize()
        );
    }

    private function createLocationServiceMock(?string $validation, array $methods = [])
    {
        $holidayDao = $this->getMockBuilder(HolidayDao::class)
            ->onlyMethods(['saveHoliday', 'getHolidayById'])
            ->getMock();
        $holidayDao->method('saveHoliday')->willReturnCallback(
            function (Holiday $holiday) {
                $holiday->setId(1);
                return $holiday;
            }
        );
        $holiday = new Holiday();
        $holiday->setId(1);
        $holiday->setRecurring(false);
        $holiday->setName('Colombo Day');
        $holiday->setDate(new DateTime('2021-09-10'));
        $holiday->setLength(0);
        $holiday->getDecorator()->setLocationById(1);
        $holidayDao->method('getHolidayById')->willReturn($holiday);

        $holidayService = $this->getMockBuilder(HolidayService::class)
            ->onlyMethods(array_merge(['getHolidayDao', 'getCache', 'validateHoliday'], $methods))
            ->getMock();
        $holidayService->method('getHolidayDao')->willReturn($holidayDao);
        $holidayService->method('validateHoliday')->willReturn($validation);
        return $holidayService;
    }

    private function getLocationApi(array $body, $service, array $query = [], array $extra = [])
    {
        $this->createKernelWithMockServices([Services::DATETIME_HELPER_SERVICE => new DateTimeHelperService()]);
        $api = $this->getApiEndpointMockBuilder(
            HolidayAPI::class,
            [
                RequestParams::PARAM_TYPE_ATTRIBUTE => [CommonParams::PARAMETER_ID => 1],
                RequestParams::PARAM_TYPE_BODY => $body,
                RequestParams::PARAM_TYPE_QUERY => array_merge(
                    [HolidayAPI::FILTER_FROM_DATE => '2021-01-01', HolidayAPI::FILTER_TO_DATE => '2021-12-31'],
                    $query
                ),
            ]
        )->onlyMethods(array_merge(['getHolidayService'], array_keys($extra)))
            ->getMock();
        $api->method('getHolidayService')->willReturn($service);
        foreach ($extra as $method => $value) {
            $api->method($method)->willReturn($value);
        }
        return $api;
    }

    private function baseBody(array $more = []): array
    {
        return array_merge(
            [
                HolidayAPI::PARAMETER_NAME => 'Colombo Day',
                HolidayAPI::PARAMETER_DATE => '2021-09-10',
                HolidayAPI::PARAMETER_LENGTH => 0,
                HolidayAPI::PARAMETER_RECURRING => false,
            ],
            $more
        );
    }

    public function testCreateLocationHoliday(): void
    {
        $this->loadFixtures();
        $api = $this->getLocationApi(
            $this->baseBody([HolidayAPI::PARAMETER_LOCATION_ID => 1]),
            $this->createLocationServiceMock(null)
        );
        $result = $api->create()->normalize();
        $this->assertEquals(['id' => 1, 'name' => 'Colombo'], $result['location']);
    }

    public function testCreateWithoutLocationIdIsOrgWide(): void
    {
        $this->loadFixtures();
        $api = $this->getLocationApi($this->baseBody(), $this->createLocationServiceMock(null));
        $this->assertNull($api->create()->normalize()['location']);
    }

    public function testCreateClashReturnsInvalidParam(): void
    {
        $this->loadFixtures();
        $api = $this->getLocationApi($this->baseBody(), $this->createLocationServiceMock(HolidayService::VALIDATION_CLASH));
        $this->expectInvalidParamException();
        $api->create();
    }

    public function testUpdateWithoutLocationIdKeepsLocation(): void
    {
        $this->loadFixtures();
        $api = $this->getLocationApi($this->baseBody(), $this->createLocationServiceMock(null));
        $this->assertEquals(['id' => 1, 'name' => 'Colombo'], $api->update()->normalize()['location']);
    }

    public function testUpdateWithNullLocationIdMakesOrgWide(): void
    {
        $this->loadFixtures();
        $api = $this->getLocationApi(
            $this->baseBody([HolidayAPI::PARAMETER_LOCATION_ID => null]),
            $this->createLocationServiceMock(null)
        );
        $this->assertNull($api->update()->normalize()['location']);
    }

    public function testGetValidationRuleForCreateRejectsUnknownLocation(): void
    {
        $this->loadFixtures();
        $api = new HolidayAPI($this->getRequest());
        $rules = $api->getValidationRuleForCreate();
        $this->assertTrue($this->validate($this->baseBody([HolidayAPI::PARAMETER_LOCATION_ID => 1]), $rules));
        $this->assertTrue($this->validate($this->baseBody([HolidayAPI::PARAMETER_LOCATION_ID => null]), $rules));
        $this->expectException(\OrangeHRM\Core\Api\V2\Exception\InvalidParamException::class);
        $this->validate($this->baseBody([HolidayAPI::PARAMETER_LOCATION_ID => 999]), $rules);
    }

    public function testGetAllLocationIdIncludeOrgWide(): void
    {
        $this->getAllWith(
            [HolidayAPI::FILTER_LOCATION_ID => 2, HolidayAPI::FILTER_INCLUDE_ORG_WIDE => 'true'],
            [],
            function (HolidaySearchFilterParams $p) {
                $this->assertEquals(HolidaySearchFilterParams::LOCATION_FILTER_EFFECTIVE, $p->getLocationFilter());
                $this->assertEquals(2, $p->getLocationId());
            }
        );
        $this->getAllWith(
            [HolidayAPI::FILTER_LOCATION_ID => 2, HolidayAPI::FILTER_INCLUDE_ORG_WIDE => 'false'],
            [],
            function (HolidaySearchFilterParams $p) {
                $this->assertEquals(HolidaySearchFilterParams::LOCATION_FILTER_LOCATION, $p->getLocationFilter());
            }
        );
    }

    private function getAllWith(array $query, array $extra, callable $expectFilter, $service = null): array
    {
        $service ??= $this->getMockBuilder(HolidayService::class)
            ->onlyMethods(['searchHolidays', 'searchHolidaysCount', 'getEmployeeLocationId'])
            ->getMock();
        $service->method('getEmployeeLocationId')->willReturn(1);
        $service->method('searchHolidaysCount')->willReturn(0);
        $service->expects($this->once())->method('searchHolidays')->with(
            $this->callback(
                function (HolidaySearchFilterParams $p) use ($expectFilter) {
                    $expectFilter($p);
                    return true;
                }
            )
        )->willReturn([]);
        $api = $this->getLocationApi([], $service, $query, $extra);
        return $api->getAll()->normalize();
    }

    public function testGetAllEffectiveForEmployee(): void
    {
        $userRoleManager = $this->getMockBuilder(\OrangeHRM\Core\Authorization\Helper\UserRoleManagerHelper::class)
            ->onlyMethods(['isEmployeeAccessible'])
            ->getMock();
        $userRoleManager->expects($this->once())->method('isEmployeeAccessible')
            ->with(1)->willReturn(true);
        $this->getAllWith(
            [HolidayAPI::FILTER_EMP_NUMBER => 1],
            ['getUserRoleManagerHelper' => $userRoleManager],
            function (HolidaySearchFilterParams $p) {
                $this->assertEquals(HolidaySearchFilterParams::LOCATION_FILTER_EFFECTIVE, $p->getLocationFilter());
                $this->assertEquals(1, $p->getLocationId());
            }
        );
    }

    public function testGetAllForInaccessibleEmployeeForbidden(): void
    {
        $userRoleManager = $this->getMockBuilder(\OrangeHRM\Core\Authorization\Helper\UserRoleManagerHelper::class)
            ->onlyMethods(['isEmployeeAccessible'])
            ->getMock();
        $userRoleManager->method('isEmployeeAccessible')->willReturn(false);
        $service = $this->getMockBuilder(HolidayService::class)->onlyMethods(['searchHolidays'])->getMock();
        $service->expects($this->never())->method('searchHolidays');
        $api = $this->getLocationApi(
            [],
            $service,
            [HolidayAPI::FILTER_EMP_NUMBER => 5],
            ['getUserRoleManagerHelper' => $userRoleManager]
        );
        $this->expectForbiddenException();
        $api->getAll();
    }

    public function testGetAllSelfEmpNumberAllowedViaHelper(): void
    {
        // The helper (entity access OR self) is what lets ESS users query their own empNumber
        $helper = $this->getMockBuilder(\OrangeHRM\Core\Authorization\Helper\UserRoleManagerHelper::class)
            ->onlyMethods(['isEmployeeAccessible'])
            ->getMock();
        $helper->expects($this->once())->method('isEmployeeAccessible')->with(7)->willReturn(true);
        $this->getAllWith(
            [HolidayAPI::FILTER_EMP_NUMBER => 7],
            ['getUserRoleManagerHelper' => $helper],
            function (HolidaySearchFilterParams $p) {
                $this->assertEquals(HolidaySearchFilterParams::LOCATION_FILTER_EFFECTIVE, $p->getLocationFilter());
            }
        );
    }

    public function testGetAllCurrentEmployeeWithoutEmployeeRecordIsOrgWide(): void
    {
        $authUser = $this->getMockBuilder(\OrangeHRM\Authentication\Auth\User::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getEmpNumber'])
            ->getMock();
        $authUser->method('getEmpNumber')->willReturn(null);
        $this->getAllWith(
            [HolidayAPI::FILTER_CURRENT_EMPLOYEE => 'true'],
            ['getAuthUser' => $authUser],
            function (HolidaySearchFilterParams $p) {
                $this->assertEquals(HolidaySearchFilterParams::LOCATION_FILTER_ORG_WIDE, $p->getLocationFilter());
            }
        );
    }

    public function testGetAllNoFiltersUnchanged(): void
    {
        $this->getAllWith(
            [],
            [],
            function (HolidaySearchFilterParams $p) {
                $this->assertNull($p->getLocationFilter());
            }
        );
    }

    public function testGetAllOrgWideOnlyAndLocationId(): void
    {
        $this->getAllWith(
            [HolidayAPI::FILTER_ORG_WIDE_ONLY => 'true', HolidayAPI::FILTER_LOCATION_ID => 2],
            [],
            function (HolidaySearchFilterParams $p) {
                $this->assertEquals(HolidaySearchFilterParams::LOCATION_FILTER_ORG_WIDE, $p->getLocationFilter());
            }
        );
        $this->getAllWith(
            [HolidayAPI::FILTER_LOCATION_ID => 2],
            [],
            function (HolidaySearchFilterParams $p) {
                $this->assertEquals(HolidaySearchFilterParams::LOCATION_FILTER_LOCATION, $p->getLocationFilter());
                $this->assertEquals(2, $p->getLocationId());
            }
        );
    }

    public function testGetValidationRuleForGetAll(): void
    {
        $api = new HolidayAPI($this->getRequest());
        $rules = $api->getValidationRuleForGetAll();
        $this->assertTrue(
            $this->validate(
                [
                    HolidayAPI::FILTER_FROM_DATE => '2021-01-01',
                    HolidayAPI::FILTER_TO_DATE => '2021-12-31',
                ],
                $rules
            )
        );
        $this->assertTrue(
            $this->validate(
                [
                    HolidayAPI::FILTER_FROM_DATE => '2021-01-01',
                    HolidayAPI::FILTER_TO_DATE => '2021-12-31',
                    HolidayAPI::FILTER_LOCATION_ID => 2,
                    HolidayAPI::FILTER_INCLUDE_ORG_WIDE => true,
                ],
                $rules
            )
        );
    }

    // Group paths: real services over HolidayService.yml (Colombo 1, Kandy 2, Galle 3)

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

    private function groupApi(array $query = [], array $body = [], ?int $id = null): HolidayAPI
    {
        return new HolidayAPI(
            $this->getRequest($query, $body, $id === null ? [] : [CommonParams::PARAMETER_ID => $id])
        );
    }

    private function listQuery(array $more = []): array
    {
        return array_merge(
            [HolidayAPI::FILTER_FROM_DATE => '2027-01-01', HolidayAPI::FILTER_TO_DATE => '2027-12-31'],
            $more
        );
    }

    private function holiBody(array $more = []): array
    {
        return array_merge(
            [
                HolidayAPI::PARAMETER_NAME => 'Holi',
                HolidayAPI::PARAMETER_DATE => '2027-06-10',
                HolidayAPI::PARAMETER_LENGTH => 0,
                HolidayAPI::PARAMETER_RECURRING => false,
            ],
            $more
        );
    }

    private function storedHoli(): array
    {
        $rows = Doctrine::getEntityManager()->getConnection()->fetchAllAssociative(
            "SELECT id, location_id FROM ohrm_holiday WHERE description = 'Holi' ORDER BY id"
        );
        return array_map(
            fn (array $row) => [(int)$row['id'], $row['location_id'] === null ? null : (int)$row['location_id']],
            $rows
        );
    }

    private function assertInvalidOn(string $param, callable $call, ?string $message = null): void
    {
        try {
            $call();
            $this->fail('Expected InvalidParamException');
        } catch (InvalidParamException $e) {
            $this->assertSame([$param], array_keys($e->getErrorBag()));
            if ($message !== null) {
                $this->assertSame($message, $e->getErrorBag()[$param]->getMessage());
            }
        }
    }

    public function testUngroupedListUnchanged(): void
    {
        $this->loadGroupFixtures();
        $this->groupApi([], $this->holiBody([HolidayAPI::PARAMETER_LOCATION_IDS => [1, 2]]))->create();

        $items = array_values(array_filter(
            $this->groupApi($this->listQuery())->getAll()->normalize(),
            fn (array $item) => $item['name'] === 'Holi'
        ));
        $this->assertCount(2, $items);
        $this->assertSame(['id', 'name', 'date', 'recurring', 'length', 'lengthName', 'location'], array_keys($items[0]));
        $this->assertEqualsCanonicalizing(
            [['id' => 1, 'name' => 'Colombo'], ['id' => 2, 'name' => 'Kandy']],
            array_column($items, 'location')
        );
    }

    public function testGroupedListMergesRecurringYears(): void
    {
        $this->loadGroupFixtures();
        $result = $this->groupApi($this->listQuery([HolidayAPI::FILTER_GROUPED => 'true']))->getAll();
        $harvest = array_values(array_filter($result->normalize(), fn (array $item) => $item['name'] === 'Harvest Day'));
        $this->assertCount(1, $harvest);
        $this->assertSame(10, $harvest[0]['id']);
        $this->assertSame('2027-09-05', $harvest[0]['date']);
        $this->assertSame([10, 11], $harvest[0]['ids']);
        $this->assertEquals([['id' => 1, 'name' => 'Colombo'], ['id' => 2, 'name' => 'Kandy']], $harvest[0]['locations']);
        $this->assertArrayNotHasKey('location', $harvest[0]);
    }

    public function testGroupedListFilterPagingTotal(): void
    {
        $this->loadGroupFixtures();
        $this->groupApi([], $this->holiBody([HolidayAPI::PARAMETER_LOCATION_IDS => [3, 1]]))->create();
        $grouped = [HolidayAPI::FILTER_GROUPED => 'true'];
        $names = fn (array $items) => array_column($items, 'name');

        $result = $this->groupApi($this->listQuery($grouped + [HolidayAPI::FILTER_LOCATION_ID => 3]))->getAll();
        $items = $result->normalize();
        $this->assertSame(['Local fair', 'Holi'], $names($items));
        $this->assertEquals([['id' => 1, 'name' => 'Colombo'], ['id' => 3, 'name' => 'Galle']], $items[1]['locations']);
        $this->assertSame(2, $result->getMeta()->get(CommonParams::PARAMETER_TOTAL));

        $result = $this->groupApi($this->listQuery($grouped + [HolidayAPI::FILTER_ORG_WIDE_ONLY => 'true']))->getAll();
        $this->assertSame(['Republic Day', 'Public Holiday', 'Home Holiday'], $names($result->normalize()));
        $this->assertSame(3, $result->getMeta()->get(CommonParams::PARAMETER_TOTAL));

        $result = $this->groupApi(
            $this->listQuery($grouped + [CommonParams::PARAMETER_LIMIT => 1, CommonParams::PARAMETER_OFFSET => 1])
        )->getAll();
        $this->assertSame(['Local fair'], $names($result->normalize()));
        $this->assertSame(7, $result->getMeta()->get(CommonParams::PARAMETER_TOTAL));
    }

    public function testGroupedRejectsEmployeeFilters(): void
    {
        $this->loadGroupFixtures();
        $this->assertInvalidOn(HolidayAPI::FILTER_CURRENT_EMPLOYEE, fn () => $this->groupApi($this->listQuery([
            HolidayAPI::FILTER_GROUPED => 'true',
            HolidayAPI::FILTER_CURRENT_EMPLOYEE => 'true',
        ]))->getAll());
    }

    public function testGroupedRejectsIncludeOrgWideAndEmpNumber(): void
    {
        $this->loadGroupFixtures();
        $this->assertInvalidOn(HolidayAPI::FILTER_INCLUDE_ORG_WIDE, fn () => $this->groupApi($this->listQuery([
            HolidayAPI::FILTER_GROUPED => 'true',
            HolidayAPI::FILTER_LOCATION_ID => 1,
            HolidayAPI::FILTER_INCLUDE_ORG_WIDE => 'true',
        ]))->getAll());
        $this->assertInvalidOn(HolidayAPI::FILTER_EMP_NUMBER, fn () => $this->groupApi($this->listQuery([
            HolidayAPI::FILTER_GROUPED => 'true',
            HolidayAPI::FILTER_EMP_NUMBER => 1,
        ]))->getAll());
    }

    public function testGetOneCarriesItsGroup(): void
    {
        $this->loadGroupFixtures();
        $item = $this->groupApi([], [], 11)->getOne()->normalize();
        $this->assertSame(11, $item['id']);
        $this->assertEquals(['id' => 2, 'name' => 'Kandy'], $item['location']);
        $this->assertSame([10, 11], $item['ids']);
        $this->assertEquals([['id' => 1, 'name' => 'Colombo'], ['id' => 2, 'name' => 'Kandy']], $item['locations']);
    }

    public function testCreateWithLocationIds(): void
    {
        $this->loadGroupFixtures();
        // some, with a duplicate id
        $item = $this->groupApi([], $this->holiBody([HolidayAPI::PARAMETER_LOCATION_IDS => [2, 1, 2]]))
            ->create()->normalize();
        $stored = $this->storedHoli();
        $this->assertSame([[$stored[0][0], 1], [$stored[1][0], 2]], $stored);
        $this->assertSame($stored[0][0], $item['id']);
        $this->assertSame(array_column($stored, 0), $item['ids']);
        $this->assertEquals([['id' => 1, 'name' => 'Colombo'], ['id' => 2, 'name' => 'Kandy']], $item['locations']);
        $this->assertArrayNotHasKey('location', $item);
        $this->assertSame(['Holi', '2027-06-10', false, 0], [$item['name'], $item['date'], $item['recurring'], $item['length']]);

        // all and none: one org-wide row
        foreach (['Vesak' => [1, 2, 3], 'Poson' => []] as $name => $locationIds) {
            $item = $this->groupApi([], $this->holiBody([
                HolidayAPI::PARAMETER_NAME => $name,
                HolidayAPI::PARAMETER_DATE => $name === 'Vesak' ? '2027-06-11' : '2027-06-12',
                HolidayAPI::PARAMETER_LOCATION_IDS => $locationIds,
            ]))->create()->normalize();
            $this->assertCount(1, $item['ids']);
            $this->assertSame([], $item['locations']);
        }

        // old locationId still works (single-row path)
        $item = $this->groupApi([], $this->holiBody([
            HolidayAPI::PARAMETER_NAME => 'Poya',
            HolidayAPI::PARAMETER_DATE => '2027-06-13',
            HolidayAPI::PARAMETER_LOCATION_ID => 3,
        ]))->create()->normalize();
        $this->assertEquals(['id' => 3, 'name' => 'Galle'], $item['location']);
        $this->assertArrayNotHasKey('ids', $item);

        // a failed group check is a 422 on date with the reason
        $this->assertInvalidOn(HolidayAPI::PARAMETER_DATE, fn () => $this->groupApi([], $this->holiBody([
            HolidayAPI::PARAMETER_NAME => 'Clash',
            HolidayAPI::PARAMETER_DATE => '2027-04-01',
            HolidayAPI::PARAMETER_LOCATION_IDS => [1, 2],
        ]))->create(), HolidayService::VALIDATION_CLASH);
    }

    public function testCreateLocationIdsWinOverLocationId(): void
    {
        $this->loadGroupFixtures();
        $item = $this->groupApi([], $this->holiBody([
            HolidayAPI::PARAMETER_LOCATION_ID => 3,
            HolidayAPI::PARAMETER_LOCATION_IDS => [1],
        ]))->create()->normalize();
        $this->assertEquals([['id' => 1, 'name' => 'Colombo']], $item['locations']);
    }

    public function testLocationIdsRules(): void
    {
        $this->loadGroupFixtures();
        $create = (new HolidayAPI($this->getRequest()))->getValidationRuleForCreate();
        $this->assertTrue($this->validate($this->holiBody([HolidayAPI::PARAMETER_LOCATION_IDS => [1, 2, 2]]), $create));
        $this->assertTrue($this->validate($this->holiBody([HolidayAPI::PARAMETER_LOCATION_IDS => []]), $create));
        $this->assertInvalidOn(
            HolidayAPI::PARAMETER_LOCATION_IDS,
            fn () => $this->validate($this->holiBody([HolidayAPI::PARAMETER_LOCATION_IDS => [1, 999]]), $create)
        );
        $this->assertInvalidOn(
            HolidayAPI::PARAMETER_LOCATION_IDS,
            fn () => $this->validate($this->holiBody([HolidayAPI::PARAMETER_LOCATION_IDS => ['x']]), $create)
        );

        $update = (new HolidayAPI($this->getRequest()))->getValidationRuleForUpdate();
        $this->assertTrue($this->validate($this->holiBody([
            CommonParams::PARAMETER_ID => 10,
            HolidayAPI::PARAMETER_LOCATION_IDS => [1],
            CommonParams::PARAMETER_IDS => [10, 11],
        ]), $update));
        $this->assertInvalidOn(CommonParams::PARAMETER_IDS, fn () => $this->validate($this->holiBody([
            CommonParams::PARAMETER_ID => 10,
            CommonParams::PARAMETER_IDS => 'x',
        ]), $update));

        $list = (new HolidayAPI($this->getRequest()))->getValidationRuleForGetAll();
        $this->assertTrue($this->validate($this->listQuery([HolidayAPI::FILTER_GROUPED => 'true']), $list));
    }

    public function testUpdateGroupViaApi(): void
    {
        $this->loadGroupFixtures();
        $ids = $this->groupApi([], $this->holiBody([HolidayAPI::PARAMETER_LOCATION_IDS => [1, 2]]))
            ->create()->normalize()['ids'];
        [$a, $b] = $ids;

        // remove the {id} row's location: the response id is the surviving lowest id
        $item = $this->groupApi([], $this->holiBody([
            HolidayAPI::PARAMETER_LOCATION_IDS => [2],
            CommonParams::PARAMETER_IDS => $ids,
        ]), $a)->update()->normalize();
        $this->assertSame($b, $item['id']);
        $this->assertSame([$b], $item['ids']);
        $this->assertSame([[$b, 2]], $this->storedHoli());

        // add one location, without ids (stored group)
        $item = $this->groupApi([], $this->holiBody([HolidayAPI::PARAMETER_LOCATION_IDS => [2, 3]]), $b)
            ->update()->normalize();
        $stored = $this->storedHoli();
        $this->assertSame($b, $stored[0][0]);
        $this->assertSame([2, 3], array_column($stored, 1));
        $this->assertSame(array_column($stored, 0), $item['ids']);
        $this->assertEquals([['id' => 3, 'name' => 'Galle'], ['id' => 2, 'name' => 'Kandy']], $item['locations']);
        $this->assertArrayNotHasKey('location', $item);
    }

    public function testUpdateWhenLoadedIdsLackTheUrlId(): void
    {
        $this->loadGroupFixtures();
        [$a, $b] = $this->groupApi([], $this->holiBody([HolidayAPI::PARAMETER_LOCATION_IDS => [1, 2]]))
            ->create()->normalize()['ids'];
        $this->assertInvalidOn(CommonParams::PARAMETER_IDS, fn () => $this->groupApi([], $this->holiBody([
            HolidayAPI::PARAMETER_LOCATION_IDS => [1],
            CommonParams::PARAMETER_IDS => [$b],
        ]), $a)->update());
        $this->assertSame([[$a, 1], [$b, 2]], $this->storedHoli());
    }

    public function testUpdateIgnoresIdsOutsideTheGroup(): void
    {
        $this->loadGroupFixtures();
        [$a, $b] = $this->groupApi([], $this->holiBody([HolidayAPI::PARAMETER_LOCATION_IDS => [1, 2]]))
            ->create()->normalize()['ids'];
        // 9 is Kandy Fair, another holiday: left alone
        $item = $this->groupApi([], $this->holiBody([
            HolidayAPI::PARAMETER_LOCATION_IDS => [1],
            CommonParams::PARAMETER_IDS => [$a, 9],
        ]), $a)->update()->normalize();
        $this->assertSame([$a], $item['ids']);
        // b was not loaded: untouched
        $this->assertSame([[$a, 1], [$b, 2]], $this->storedHoli());
        $this->assertNotNull(Doctrine::getEntityManager()->getRepository(Holiday::class)->find(9));
    }

    public function testUpdateGroupCheckFailureIsInvalidDate(): void
    {
        $this->loadGroupFixtures();
        [$a] = $this->groupApi([], $this->holiBody([HolidayAPI::PARAMETER_LOCATION_IDS => [1, 2]]))
            ->create()->normalize()['ids'];
        $this->assertInvalidOn(HolidayAPI::PARAMETER_DATE, fn () => $this->groupApi([], $this->holiBody([
            HolidayAPI::PARAMETER_DATE => '2027-04-01',
            HolidayAPI::PARAMETER_LOCATION_IDS => [1, 2],
        ]), $a)->update(), HolidayService::VALIDATION_CLASH);
    }
}
