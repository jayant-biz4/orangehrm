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

namespace OrangeHRM\Tests\Leave\Service;

use DateTime;
use OrangeHRM\Config\Config;
use OrangeHRM\Entity\Holiday;
use OrangeHRM\Framework\Cache\FilesystemAdapter;
use OrangeHRM\Framework\Services;
use OrangeHRM\Leave\Dao\HolidayDao;
use OrangeHRM\Leave\Api\Model\HolidayModel;
use OrangeHRM\Leave\Dto\HolidaySearchFilterParams;
use OrangeHRM\Leave\Service\HolidayGroupException;
use OrangeHRM\Leave\Service\HolidayService;
use OrangeHRM\ORM\Doctrine;
use OrangeHRM\Pim\Service\EmployeeService;
use OrangeHRM\Tests\Util\KernelTestCase;
use OrangeHRM\Tests\Util\TestDataService;

/**
 * @group Leave
 * @group Service
 */
class HolidayServiceTest extends KernelTestCase
{
    private HolidayService $holidayService;
    private $fixture;
    private FilesystemAdapter $cache;

    protected function setUp(): void
    {
        $this->fixture = Config::get(Config::PLUGINS_DIR) . '/orangehrmLeavePlugin/test/fixtures/HolidayService.yml';
        $this->holidayService = new HolidayService();
        $cache = new FilesystemAdapter();
        $cache->clear();
        $this->cache = $cache;
        $this->createKernelWithMockServices([Services::CACHE => $cache, Services::EMPLOYEE_SERVICE => new EmployeeService()]);
    }

    public function testGetSetHolidayDao(): void
    {
        $this->assertTrue($this->holidayService->getHolidayDao() instanceof HolidayDao);
    }

    public function testSaveHoliday(): void
    {
        $holidays = TestDataService::loadObjectList(Holiday::class, $this->fixture, 'Holiday');
        $holiday = $holidays[0];

        $holidayDao = $this->getMockBuilder(HolidayDao::class)
            ->onlyMethods(['saveHoliday'])
            ->getMock();
        $holidayDao->expects($this->once())
            ->method('saveHoliday')
            ->with($holiday)
            ->will($this->returnValue($holiday));

        $holidayService = $this->getMockBuilder(HolidayService::class)
            ->onlyMethods(['getHolidayDao'])
            ->getMock();
        $holidayService->expects($this->once())
            ->method('getHolidayDao')
            ->willReturn($holidayDao);

        $this->assertTrue($holidayService->saveHoliday($holiday) instanceof Holiday);
    }

    private function newHoliday(string $date, bool $recurring, ?int $locationId): Holiday
    {
        $holiday = new Holiday();
        $holiday->setName('Test');
        $holiday->setDate(new DateTime($date));
        $holiday->setRecurring($recurring);
        $holiday->setLength(Holiday::HOLIDAY_FULL_DAY_LENGTH);
        $holiday->getDecorator()->setLocationById($locationId);
        return $holiday;
    }

    public function testIsHolidayForEmployee(): void
    {
        TestDataService::populate($this->fixture);
        $this->assertTrue($this->holidayService->isHoliday(new DateTime('2021-08-20'), 1));
        $this->assertFalse($this->holidayService->isHoliday(new DateTime('2021-08-20'), 2));
        $this->assertTrue($this->holidayService->isHoliday(new DateTime('2022-01-26'), 2));
        $this->assertFalse($this->holidayService->isHoliday(new DateTime('2021-08-20'), 999));
    }

    public function testGetLocationIdForUser(): void
    {
        TestDataService::populate($this->fixture);
        $this->assertEquals(1, $this->holidayService->getLocationIdForUser(1));
        $this->assertNull($this->holidayService->getLocationIdForUser(2));
        $this->assertNull($this->holidayService->getLocationIdForUser(null));
    }

    public function testIsHolidayWithoutEmployeeKeepsGlobalBehaviour(): void
    {
        TestDataService::populate($this->fixture);
        $this->assertTrue($this->holidayService->isHoliday(new DateTime('2021-08-20'), null));
        $this->assertTrue($this->holidayService->isHoliday(new DateTime('2021-08-20')));
    }

    public function testValidateOrgWideClashesWithLocationHoliday(): void
    {
        TestDataService::populate($this->fixture);
        $this->assertSame(
            HolidayService::VALIDATION_CLASH,
            $this->holidayService->validateHoliday($this->newHoliday('2021-08-20', false, null))
        );
    }

    public function testValidateLocationClashesWithOrgWide(): void
    {
        TestDataService::populate($this->fixture);
        $this->assertSame(
            HolidayService::VALIDATION_CLASH,
            $this->holidayService->validateHoliday($this->newHoliday('2027-01-26', false, 3))
        );
    }

    public function testValidateRecurringLocationClashesWithDatedOrgWide(): void
    {
        TestDataService::populate($this->fixture);
        Doctrine::getEntityManager()->persist($this->newHoliday('2028-05-01', false, null));
        Doctrine::getEntityManager()->flush();
        $this->assertSame(
            HolidayService::VALIDATION_CLASH,
            $this->holidayService->validateHoliday($this->newHoliday('2020-05-01', true, 1))
        );
    }

    public function testValidateOrgWideRecurringClashesWithDatedLocation(): void
    {
        TestDataService::populate($this->fixture);
        Doctrine::getEntityManager()->persist($this->newHoliday('2027-03-15', false, 1));
        Doctrine::getEntityManager()->flush();
        $this->assertSame(
            HolidayService::VALIDATION_CLASH,
            $this->holidayService->validateHoliday($this->newHoliday('2020-03-15', true, null))
        );
    }

    public function testValidateSameLocationClash(): void
    {
        TestDataService::populate($this->fixture);
        $this->assertSame(
            HolidayService::VALIDATION_CLASH,
            $this->holidayService->validateHoliday($this->newHoliday('2021-08-20', false, 1))
        );
    }

    public function testValidateAllLocationsRejected(): void
    {
        TestDataService::populate($this->fixture);
        $this->assertSame(
            HolidayService::VALIDATION_ALL_LOCATIONS,
            $this->holidayService->validateHoliday($this->newHoliday('2021-08-20', false, 3))
        );
    }

    public function testValidateTwoLocationsAllowed(): void
    {
        TestDataService::populate($this->fixture);
        Doctrine::getEntityManager()->remove(Doctrine::getEntityManager()->getReference(Holiday::class, 7));
        Doctrine::getEntityManager()->flush();
        $this->assertNull($this->holidayService->validateHoliday($this->newHoliday('2021-08-20', false, 3)));
    }

    public function testValidateIgnoresItselfOnUpdate(): void
    {
        TestDataService::populate($this->fixture);
        $holiday = Doctrine::getEntityManager()->getRepository(Holiday::class)->find(6);
        $this->assertNull($this->holidayService->validateHoliday($holiday));
    }

    public function testCacheKeyDiffersByLocation(): void
    {
        TestDataService::populate($this->fixture);
        $search = function (int $locationId): array {
            $params = new HolidaySearchFilterParams();
            $params->setFromDate(new DateTime('2021-08-01'));
            $params->setToDate(new DateTime('2021-08-31'));
            $params->setLocationFilter(HolidaySearchFilterParams::LOCATION_FILTER_EFFECTIVE, $locationId);
            return array_map(fn (Holiday $h) => $h->getId(), $this->holidayService->searchHolidays($params));
        };
        $this->assertSame([6], $search(1));
        $this->assertSame([7], $search(2));
    }

    public function testCachedLocationHolidayNormalizesAfterCacheRoundTrip(): void
    {
        TestDataService::populate($this->fixture);
        $search = function (): array {
            $params = new HolidaySearchFilterParams();
            $params->setFromDate(new DateTime('2021-08-01'));
            $params->setToDate(new DateTime('2021-08-31'));
            $params->setLocationFilter(HolidaySearchFilterParams::LOCATION_FILTER_EFFECTIVE, 1);
            return $this->holidayService->searchHolidays($params);
        };
        $search(); // fills the cache
        Doctrine::getEntityManager()->clear();
        $holidays = $search(); // served from the serialised cache
        $this->assertCount(1, $holidays);
        $this->assertEquals(
            ['id' => 1, 'name' => 'Colombo'],
            (new HolidayModel($holidays[0]))->toArray()['location']
        );
    }

    public function testSearchHolidaysNoneRecurring(): void
    {
        $fixture = [
            [
                'id' => 1,
                'recurring' => 0,
                'name' => 'Public Holiday',
                'date' => new DateTime('2009-03-22'),
                'length' => 4
            ],
            [
                'id' => 2,
                'recurring' => 0,
                'name' => 'Public Holiday',
                'date' => new DateTime('2010-05-22'),
                'length' => 8
            ],
            [
                'id' => 3,
                'recurring' => 0,
                'name' => 'Public Holiday',
                'date' => new DateTime('2010-05-27'),
                'length' => 4
            ],
            [
                'id' => 4,
                'recurring' => 0,
                'name' => 'Public Holiday',
                'date' => new DateTime('2010-06-27'),
                'length' => 8
            ]
        ];

        $holidays = TestDataService::loadObjectListFromArray(Holiday::class, $fixture);

        $holidayDao = $this->getMockBuilder(HolidayDao::class)
            ->onlyMethods(['searchHolidays'])
            ->getMock();
        $holidayDao->expects($this->once())
            ->method('searchHolidays')
            ->will($this->returnValue($holidays));

        $holidayService = $this->getMockBuilder(HolidayService::class)
            ->onlyMethods(['getHolidayDao'])
            ->getMock();
        $holidayService->expects($this->once())
            ->method('getHolidayDao')
            ->willReturn($holidayDao);

        $holidaySearchFilterParams = new HolidaySearchFilterParams();
        $holidaySearchFilterParams->setFromDate(new DateTime("2009-01-01"));
        $holidaySearchFilterParams->setToDate(new DateTime("2010-12-31"));
        $result = $holidayService->searchHolidays($holidaySearchFilterParams);

        $this->compareHolidays($holidays, $result);
    }

    public function testSearchHolidaysRecurringCurrentYear(): void
    {
        $fixture = [
            [
                'id' => 1,
                'recurring' => 0,
                'name' => 'Public Holiday',
                'date' => new DateTime('2010-03-22'),
                'length' => 4
            ],
            [
                'id' => 2,
                'recurring' => 1,
                'name' => 'Public Holiday',
                'date' => new DateTime('2010-04-01'),
                'length' => 8
            ],
            [
                'id' => 3,
                'recurring' => 0,
                'name' => 'Public Holiday',
                'date' => new DateTime('2010-05-27'),
                'length' => 4
            ],
            [
                'id' => 4,
                'recurring' => 0,
                'name' => 'Public Holiday',
                'date' => new DateTime('2010-06-27'),
                'length' => 8
            ]
        ];

        $holidays = TestDataService::loadObjectListFromArray(Holiday::class, $fixture);

        $holidayDao = $this->getMockBuilder(HolidayDao::class)
            ->onlyMethods(['searchHolidays'])
            ->getMock();
        $holidayDao->expects($this->once())
            ->method('searchHolidays')
            ->will($this->returnValue($holidays));

        $holidayService = $this->getMockBuilder(HolidayService::class)
            ->onlyMethods(['getHolidayDao'])
            ->getMock();
        $holidayService->expects($this->once())
            ->method('getHolidayDao')
            ->willReturn($holidayDao);

        $holidaySearchFilterParams = new HolidaySearchFilterParams();
        $holidaySearchFilterParams->setFromDate(new DateTime("2010-01-01"));
        $holidaySearchFilterParams->setToDate(new DateTime("2010-12-31"));
        $result = $holidayService->searchHolidays($holidaySearchFilterParams);

        $this->compareHolidays($holidays, $result);
    }

    public function testSearchHolidaysRecurringOtherYear(): void
    {
        $fixture = [
            [
                'id' => 2,
                'recurring' => 1,
                'name' => 'Public Holiday',
                'date' => new DateTime('2008-04-01'),
                'length' => 8
            ],
            [
                'id' => 3,
                'recurring' => 0,
                'name' => 'Public Holiday',
                'date' => new DateTime('2010-05-27'),
                'length' => 4
            ],
            [
                'id' => 4,
                'recurring' => 1,
                'name' => 'Public Holiday',
                'date' => new DateTime('2010-06-27'),
                'length' => 8
            ],
            [
                'id' => 5,
                'recurring' => 0,
                'name' => 'Another Holiday',
                'date' => new DateTime('2010-09-13'),
                'length' => 8
            ],
            [
                'id' => 7,
                'recurring' => 1,
                'name' => 'Another Holiday',
                'date' => new DateTime('2012-09-13'),
                'length' => 8
            ]
        ];

        $holidays = TestDataService::loadObjectListFromArray(Holiday::class, $fixture);

        $holidayDao = $this->getMockBuilder(HolidayDao::class)
            ->onlyMethods(['searchHolidays'])
            ->getMock();
        $holidayDao->expects($this->once())
            ->method('searchHolidays')
            ->will($this->returnValue($holidays));

        $holidayService = $this->getMockBuilder(HolidayService::class)
            ->onlyMethods(['getHolidayDao'])
            ->getMock();
        $holidayService->expects($this->once())
            ->method('getHolidayDao')
            ->willReturn($holidayDao);

        $holidaySearchFilterParams = new HolidaySearchFilterParams();
        $holidaySearchFilterParams->setFromDate(new DateTime("2010-01-01"));
        $holidaySearchFilterParams->setToDate(new DateTime("2010-12-31"));
        $result = $holidayService->searchHolidays($holidaySearchFilterParams);

        $expectedArray = [
            [
                'id' => 2,
                'recurring' => 1,
                'name' => 'Public Holiday',
                'date' => new DateTime('2010-04-01'),
                'length' => 8
            ],
            [
                'id' => 3,
                'recurring' => 0,
                'name' => 'Public Holiday',
                'date' => new DateTime('2010-05-27'),
                'length' => 4
            ],
            [
                'id' => 4,
                'recurring' => 1,
                'name' => 'Public Holiday',
                'date' => new DateTime('2010-06-27'),
                'length' => 8
            ],
            [
                'id' => 5,
                'recurring' => 0,
                'name' => 'Another Holiday',
                'date' => new DateTime('2010-09-13'),
                'length' => 8
            ],
            [
                'id' => 7,
                'recurring' => 1,
                'name' => 'Another Holiday',
                'date' => new DateTime('2010-09-13'),
                'length' => 8
            ]
        ];
        $expected = TestDataService::loadObjectListFromArray(Holiday::class, $expectedArray);

        $this->compareHolidays($expected, $result);
    }

    public function testSearchHolidaysRecurringMultiYear(): void
    {
        $fixture = [
            [
                'id' => 1,
                'recurring' => 0,
                'name' => 'Public Holiday',
                'date' => new DateTime('2008-03-22'),
                'length' => 4
            ],
            [
                'id' => 2,
                'recurring' => 1,
                'name' => 'Public Holiday',
                'date' => new DateTime('2008-04-01'),
                'length' => 8
            ],
            [
                'id' => 3,
                'recurring' => 0,
                'name' => 'Public Holiday',
                'date' => new DateTime('2010-05-27'),
                'length' => 4
            ],
            [
                'id' => 4,
                'recurring' => 1,
                'name' => 'Public Holiday',
                'date' => new DateTime('2010-06-27'),
                'length' => 8
            ],
            [
                'id' => 5,
                'recurring' => 0,
                'name' => 'Another Holiday',
                'date' => new DateTime('2010-09-13'),
                'length' => 8
            ],
            [
                'id' => 6,
                'recurring' => 0,
                'name' => 'Another Holiday',
                'date' => new DateTime('2011-01-13'),
                'length' => 8
            ],
            [
                'id' => 7,
                'recurring' => 1,
                'name' => 'Another Holiday',
                'date' => new DateTime('2012-09-13'),
                'length' => 8
            ]
        ];

        $holidays = TestDataService::loadObjectListFromArray(Holiday::class, $fixture);

        $holidayDao = $this->getMockBuilder(HolidayDao::class)
            ->onlyMethods(['searchHolidays'])
            ->getMock();
        $holidayDao->expects($this->once())
            ->method('searchHolidays')
            ->will($this->returnValue($holidays));

        $holidayService = $this->getMockBuilder(HolidayService::class)
            ->onlyMethods(['getHolidayDao'])
            ->getMock();
        $holidayService->expects($this->once())
            ->method('getHolidayDao')
            ->willReturn($holidayDao);

        $holidaySearchFilterParams = new HolidaySearchFilterParams();
        $holidaySearchFilterParams->setFromDate(new DateTime("2005-01-01"));
        $holidaySearchFilterParams->setToDate(new DateTime("2013-07-01"));
        $result = $holidayService->searchHolidays($holidaySearchFilterParams);

        $expectedArray = [
            [
                'id' => 2,
                'recurring' => 1,
                'name' => 'Public Holiday',
                'date' => new DateTime('2005-04-01'),
                'length' => 8
            ],
            [
                'id' => 4,
                'recurring' => 1,
                'name' => 'Public Holiday',
                'date' => new DateTime('2005-06-27'),
                'length' => 8
            ],
            [
                'id' => 7,
                'recurring' => 1,
                'name' => 'Another Holiday',
                'date' => new DateTime('2005-09-13'),
                'length' => 8
            ],
            [
                'id' => 2,
                'recurring' => 1,
                'name' => 'Public Holiday',
                'date' => new DateTime('2006-04-01'),
                'length' => 8
            ],
            [
                'id' => 4,
                'recurring' => 1,
                'name' => 'Public Holiday',
                'date' => new DateTime('2006-06-27'),
                'length' => 8
            ],
            [
                'id' => 7,
                'recurring' => 1,
                'name' => 'Another Holiday',
                'date' => new DateTime('2006-09-13'),
                'length' => 8
            ],
            [
                'id' => 2,
                'recurring' => 1,
                'name' => 'Public Holiday',
                'date' => new DateTime('2007-04-01'),
                'length' => 8
            ],
            [
                'id' => 4,
                'recurring' => 1,
                'name' => 'Public Holiday',
                'date' => new DateTime('2007-06-27'),
                'length' => 8
            ],
            [
                'id' => 7,
                'recurring' => 1,
                'name' => 'Another Holiday',
                'date' => new DateTime('2007-09-13'),
                'length' => 8
            ],
            [
                'id' => 1,
                'recurring' => 0,
                'name' => 'Public Holiday',
                'date' => new DateTime('2008-03-22'),
                'length' => 4
            ],
            [
                'id' => 2,
                'recurring' => 1,
                'name' => 'Public Holiday',
                'date' => new DateTime('2008-04-01'),
                'length' => 8
            ],
            [
                'id' => 4,
                'recurring' => 1,
                'name' => 'Public Holiday',
                'date' => new DateTime('2008-06-27'),
                'length' => 8
            ],
            [
                'id' => 7,
                'recurring' => 1,
                'name' => 'Another Holiday',
                'date' => new DateTime('2008-09-13'),
                'length' => 8
            ],
            [
                'id' => 2,
                'recurring' => 1,
                'name' => 'Public Holiday',
                'date' => new DateTime('2009-04-01'),
                'length' => 8
            ],
            [
                'id' => 4,
                'recurring' => 1,
                'name' => 'Public Holiday',
                'date' => new DateTime('2009-06-27'),
                'length' => 8
            ],
            [
                'id' => 7,
                'recurring' => 1,
                'name' => 'Another Holiday',
                'date' => new DateTime('2009-09-13'),
                'length' => 8
            ],
            [
                'id' => 2,
                'recurring' => 1,
                'name' => 'Public Holiday',
                'date' => new DateTime('2010-04-01'),
                'length' => 8
            ],
            [
                'id' => 3,
                'recurring' => 0,
                'name' => 'Public Holiday',
                'date' => new DateTime('2010-05-27'),
                'length' => 4
            ],
            [
                'id' => 4,
                'recurring' => 1,
                'name' => 'Public Holiday',
                'date' => new DateTime('2010-06-27'),
                'length' => 8
            ],
            [
                'id' => 5,
                'recurring' => 0,
                'name' => 'Another Holiday',
                'date' => new DateTime('2010-09-13'),
                'length' => 8
            ],
            [
                'id' => 7,
                'recurring' => 1,
                'name' => 'Another Holiday',
                'date' => new DateTime('2010-09-13'),
                'length' => 8
            ],
            [
                'id' => 6,
                'recurring' => 0,
                'name' => 'Another Holiday',
                'date' => new DateTime('2011-01-13'),
                'length' => 8
            ],
            [
                'id' => 2,
                'recurring' => 1,
                'name' => 'Public Holiday',
                'date' => new DateTime('2011-04-01'),
                'length' => 8
            ],
            [
                'id' => 4,
                'recurring' => 1,
                'name' => 'Public Holiday',
                'date' => new DateTime('2011-06-27'),
                'length' => 8
            ],
            [
                'id' => 7,
                'recurring' => 1,
                'name' => 'Another Holiday',
                'date' => new DateTime('2011-09-13'),
                'length' => 8
            ],
            [
                'id' => 2,
                'recurring' => 1,
                'name' => 'Public Holiday',
                'date' => new DateTime('2012-04-01'),
                'length' => 8
            ],
            [
                'id' => 4,
                'recurring' => 1,
                'name' => 'Public Holiday',
                'date' => new DateTime('2012-06-27'),
                'length' => 8
            ],
            [
                'id' => 7,
                'recurring' => 1,
                'name' => 'Another Holiday',
                'date' => new DateTime('2012-09-13'),
                'length' => 8
            ],
            [
                'id' => 2,
                'recurring' => 1,
                'name' => 'Public Holiday',
                'date' => new DateTime('2013-04-01'),
                'length' => 8
            ],
            [
                'id' => 4,
                'recurring' => 1,
                'name' => 'Public Holiday',
                'date' => new DateTime('2013-06-27'),
                'length' => 8
            ]
        ];

        $expected = TestDataService::loadObjectListFromArray(Holiday::class, $expectedArray);
        $this->compareHolidays($expected, $result);
    }

    public function testSearchHolidaysRecurringPartYear(): void
    {
        $fixture = [
            [
                'id' => 2,
                'recurring' => 1,
                'name' => 'Public Holiday',
                'date' => new DateTime('2008-04-01'),
                'length' => 8
            ],
            [
                'id' => 4,
                'recurring' => 1,
                'name' => 'Public Holiday',
                'date' => new DateTime('2010-06-27'),
                'length' => 8
            ],
            [
                'id' => 5,
                'recurring' => 0,
                'name' => 'Another Holiday',
                'date' => new DateTime('2010-09-13'),
                'length' => 8
            ],
            [
                'id' => 7,
                'recurring' => 1,
                'name' => 'Another Holiday',
                'date' => new DateTime('2012-09-13'),
                'length' => 8
            ]
        ];

        $holidays = TestDataService::loadObjectListFromArray(Holiday::class, $fixture);

        $holidayDao = $this->getMockBuilder(HolidayDao::class)
            ->onlyMethods(['searchHolidays'])
            ->getMock();
        $holidayDao->expects($this->once())
            ->method('searchHolidays')
            ->will($this->returnValue($holidays));

        $holidayService = $this->getMockBuilder(HolidayService::class)
            ->onlyMethods(['getHolidayDao'])
            ->getMock();
        $holidayService->expects($this->once())
            ->method('getHolidayDao')
            ->willReturn($holidayDao);

        $holidaySearchFilterParams = new HolidaySearchFilterParams();
        $holidaySearchFilterParams->setFromDate(new DateTime("2010-06-11"));
        $holidaySearchFilterParams->setToDate(new DateTime("2010-11-02"));
        $result = $holidayService->searchHolidays($holidaySearchFilterParams);

        $expectedArray = [
            [
                'id' => 4,
                'recurring' => 1,
                'name' => 'Public Holiday',
                'date' => new DateTime('2010-06-27'),
                'length' => 8
            ],
            [
                'id' => 5,
                'recurring' => 0,
                'name' => 'Another Holiday',
                'date' => new DateTime('2010-09-13'),
                'length' => 8
            ],
            [
                'id' => 7,
                'recurring' => 1,
                'name' => 'Another Holiday',
                'date' => new DateTime('2010-09-13'),
                'length' => 8
            ]
        ];

        $expected = TestDataService::loadObjectListFromArray(Holiday::class, $expectedArray);
        $this->compareHolidays($expected, $result);
    }

    protected function compareHolidays($expected, $actual): void
    {
        $this->assertEquals(count($expected), count($actual));
        for ($i = 0; $i < count($expected); $i++) {
            $this->compareHoliday($expected[$i], $actual[$i]);
        }
    }

    protected function compareHoliday(Holiday $expected, Holiday $actual): void
    {
        $this->assertEquals($expected->isRecurring(), $actual->isRecurring());
        $this->assertEquals($expected->getName(), $actual->getName());
        $this->assertEquals($expected->getDate(), $actual->getDate());
        $this->assertEquals($expected->getLength(), $actual->getLength());
    }

    public function testSearchHolidaysCheckUniqueness()
    {
        $fixture = [
            [
                'id' => 1,
                'recurring' => 0,
                'name' => 'Public Holiday',
                'date' => new DateTime('2008-03-22'),
                'length' => 4
            ],
            [
                'id' => 2,
                'recurring' => 1,
                'name' => 'Public Holiday',
                'date' => new DateTime('2008-04-01'),
                'length' => 8
            ],
            [
                'id' => 3,
                'recurring' => 0,
                'name' => 'Public Holiday',
                'date' => new DateTime('2010-05-27'),
                'length' => 4
            ],
            [
                'id' => 4,
                'recurring' => 1,
                'name' => 'Public Holiday',
                'date' => new DateTime('2010-06-27'),
                'length' => 8
            ],
            [
                'id' => 5,
                'recurring' => 0,
                'name' => 'Another Holiday',
                'date' => new DateTime('2010-09-13'),
                'length' => 8
            ],
            [
                'id' => 6,
                'recurring' => 0,
                'name' => 'Another Holiday',
                'date' => new DateTime('2011-01-13'),
                'length' => 8
            ],
            [
                'id' => 7,
                'recurring' => 1,
                'name' => 'Another Holiday',
                'date' => new DateTime('2012-09-13'),
                'length' => 8
            ]
        ];

        $holidays = TestDataService::loadObjectListFromArray(Holiday::class, $fixture);

        $holidayDao = $this->getMockBuilder(HolidayDao::class)
            ->onlyMethods(['searchHolidays'])
            ->getMock();
        $holidayDao->expects($this->once())
            ->method('searchHolidays')
            ->will($this->returnValue($holidays));

        $holidayService = $this->getMockBuilder(HolidayService::class)
            ->onlyMethods(['getHolidayDao'])
            ->getMock();
        $holidayService->expects($this->once())
            ->method('getHolidayDao')
            ->willReturn($holidayDao);

        $expectedArray = [
            [
                'id' => 2,
                'recurring' => 1,
                'name' => 'Public Holiday',
                'date' => new DateTime('2005-04-01'),
                'length' => 8
            ],
            [
                'id' => 4,
                'recurring' => 1,
                'name' => 'Public Holiday',
                'date' => new DateTime('2005-06-27'),
                'length' => 8
            ],
            [
                'id' => 7,
                'recurring' => 1,
                'name' => 'Another Holiday',
                'date' => new DateTime('2005-09-13'),
                'length' => 8
            ],
            [
                'id' => 2,
                'recurring' => 1,
                'name' => 'Public Holiday',
                'date' => new DateTime('2006-04-01'),
                'length' => 8
            ],
            [
                'id' => 4,
                'recurring' => 1,
                'name' => 'Public Holiday',
                'date' => new DateTime('2006-06-27'),
                'length' => 8
            ],
            [
                'id' => 7,
                'recurring' => 1,
                'name' => 'Another Holiday',
                'date' => new DateTime('2006-09-13'),
                'length' => 8
            ],
            [
                'id' => 2,
                'recurring' => 1,
                'name' => 'Public Holiday',
                'date' => new DateTime('2007-04-01'),
                'length' => 8
            ],
            [
                'id' => 4,
                'recurring' => 1,
                'name' => 'Public Holiday',
                'date' => new DateTime('2007-06-27'),
                'length' => 8
            ],
            [
                'id' => 7,
                'recurring' => 1,
                'name' => 'Another Holiday',
                'date' => new DateTime('2007-09-13'),
                'length' => 8
            ],
            [
                'id' => 1,
                'recurring' => 0,
                'name' => 'Public Holiday',
                'date' => new DateTime('2008-03-22'),
                'length' => 4
            ],
            [
                'id' => 2,
                'recurring' => 1,
                'name' => 'Public Holiday',
                'date' => new DateTime('2008-04-01'),
                'length' => 8
            ],
            [
                'id' => 4,
                'recurring' => 1,
                'name' => 'Public Holiday',
                'date' => new DateTime('2008-06-27'),
                'length' => 8
            ],
            [
                'id' => 7,
                'recurring' => 1,
                'name' => 'Another Holiday',
                'date' => new DateTime('2008-09-13'),
                'length' => 8
            ],
            [
                'id' => 2,
                'recurring' => 1,
                'name' => 'Public Holiday',
                'date' => new DateTime('2009-04-01'),
                'length' => 8
            ],
            [
                'id' => 4,
                'recurring' => 1,
                'name' => 'Public Holiday',
                'date' => new DateTime('2009-06-27'),
                'length' => 8
            ],
            [
                'id' => 7,
                'recurring' => 1,
                'name' => 'Another Holiday',
                'date' => new DateTime('2009-09-13'),
                'length' => 8
            ],
            [
                'id' => 2,
                'recurring' => 1,
                'name' => 'Public Holiday',
                'date' => new DateTime('2010-04-01'),
                'length' => 8
            ],
            [
                'id' => 3,
                'recurring' => 0,
                'name' => 'Public Holiday',
                'date' => new DateTime('2010-05-27'),
                'length' => 4
            ],
            [
                'id' => 4,
                'recurring' => 1,
                'name' => 'Public Holiday',
                'date' => new DateTime('2010-06-27'),
                'length' => 8
            ],
            [
                'id' => 5,
                'recurring' => 0,
                'name' => 'Another Holiday',
                'date' => new DateTime('2010-09-13'),
                'length' => 8
            ],
            [
                'id' => 7,
                'recurring' => 1,
                'name' => 'Another Holiday',
                'date' => new DateTime('2010-09-13'),
                'length' => 8
            ],
            [
                'id' => 6,
                'recurring' => 0,
                'name' => 'Another Holiday',
                'date' => new DateTime('2011-01-13'),
                'length' => 8
            ],
            [
                'id' => 2,
                'recurring' => 1,
                'name' => 'Public Holiday',
                'date' => new DateTime('2011-04-01'),
                'length' => 8
            ],
            [
                'id' => 4,
                'recurring' => 1,
                'name' => 'Public Holiday',
                'date' => new DateTime('2011-06-27'),
                'length' => 8
            ],
            [
                'id' => 7,
                'recurring' => 1,
                'name' => 'Another Holiday',
                'date' => new DateTime('2011-09-13'),
                'length' => 8
            ],
            [
                'id' => 2,
                'recurring' => 1,
                'name' => 'Public Holiday',
                'date' => new DateTime('2012-04-01'),
                'length' => 8
            ],
            [
                'id' => 4,
                'recurring' => 1,
                'name' => 'Public Holiday',
                'date' => new DateTime('2012-06-27'),
                'length' => 8
            ],
            [
                'id' => 7,
                'recurring' => 1,
                'name' => 'Another Holiday',
                'date' => new DateTime('2012-09-13'),
                'length' => 8
            ],
            [
                'id' => 2,
                'recurring' => 1,
                'name' => 'Public Holiday',
                'date' => new DateTime('2013-04-01'),
                'length' => 8
            ],
            [
                'id' => 4,
                'recurring' => 1,
                'name' => 'Public Holiday',
                'date' => new DateTime('2013-06-27'),
                'length' => 8
            ]
        ];

        // check offset = 0, limit = 5
        $holidaySearchFilterParams = new HolidaySearchFilterParams();
        $holidaySearchFilterParams->setFromDate(new DateTime("2005-01-01"));
        $holidaySearchFilterParams->setToDate(new DateTime("2013-07-01"));
        $holidaySearchFilterParams->setLimit(5);
        $holidaySearchFilterParams->setOffset(0);
        $result = $holidayService->searchHolidays($holidaySearchFilterParams);

        $expected = TestDataService::loadObjectListFromArray(Holiday::class, array_slice($expectedArray, 0, 5));
        $this->compareHolidays($expected, $result);

        // check offset = 1, limit = 5
        $holidaySearchFilterParams = new HolidaySearchFilterParams();
        $holidaySearchFilterParams->setFromDate(new DateTime("2005-01-01"));
        $holidaySearchFilterParams->setToDate(new DateTime("2013-07-01"));
        $holidaySearchFilterParams->setLimit(5);
        $holidaySearchFilterParams->setOffset(1);
        $result = $holidayService->searchHolidays($holidaySearchFilterParams);

        $expected = TestDataService::loadObjectListFromArray(Holiday::class, array_slice($expectedArray, 1, 5));
        $this->compareHolidays($expected, $result);

        // check offset = 3, limit = 5
        $holidaySearchFilterParams = new HolidaySearchFilterParams();
        $holidaySearchFilterParams->setFromDate(new DateTime("2005-01-01"));
        $holidaySearchFilterParams->setToDate(new DateTime("2013-07-01"));
        $holidaySearchFilterParams->setLimit(5);
        $holidaySearchFilterParams->setOffset(3);
        $result = $holidayService->searchHolidays($holidaySearchFilterParams);

        $expected = TestDataService::loadObjectListFromArray(Holiday::class, array_slice($expectedArray, 3, 5));
        $this->compareHolidays($expected, $result);

        // check uniqueness (limit = 0)
        $holidaySearchFilterParams = new HolidaySearchFilterParams();
        $holidaySearchFilterParams->setFromDate(new DateTime("2005-01-01"));
        $holidaySearchFilterParams->setToDate(new DateTime("2013-07-01"));
        $holidaySearchFilterParams->setLimit(0);
        $result = $holidayService->searchHolidays($holidaySearchFilterParams);

        $expected = TestDataService::loadObjectListFromArray(Holiday::class, $expectedArray);
        $this->compareHolidays($expected, $result);
    }

    /**
     * Stored rows of a holiday name, read with a fresh query (not the entity manager)
     * @return array<int, array{id: int, location_id: int|null, date: string, recurring: int, length: int}>
     */
    private function storedRows(string $name): array
    {
        $rows = Doctrine::getEntityManager()->getConnection()->fetchAllAssociative(
            'SELECT id, location_id, date, recurring, length FROM ohrm_holiday WHERE description = ? ORDER BY id',
            [$name]
        );
        return array_map(fn (array $row) => [
            'id' => (int)$row['id'],
            'location_id' => $row['location_id'] === null ? null : (int)$row['location_id'],
            'date' => $row['date'],
            'recurring' => (int)$row['recurring'],
            'length' => (int)$row['length'],
        ], $rows);
    }

    private function insertRow(string $name, string $date, ?int $locationId): int
    {
        $connection = Doctrine::getEntityManager()->getConnection();
        $connection->insert('ohrm_holiday', [
            'description' => $name,
            'date' => $date,
            'recurring' => 0,
            'length' => 8,
            'location_id' => $locationId,
        ]);
        return (int)$connection->lastInsertId();
    }

    private function ids(array $holidays): array
    {
        return array_map(fn (Holiday $holiday) => $holiday->getId(), $holidays);
    }

    public function testGroupRefusedWhenTargetPlusOthersCoverEveryLocation(): void
    {
        TestDataService::populate($this->fixture);
        $this->assertSame(
            ['reason' => HolidayService::VALIDATION_ALL_LOCATIONS, 'location' => null],
            $this->holidayService->validateHolidayGroup(new DateTime('2027-03-10'), false, [1, 2], [])
        );
        try {
            $this->holidayService->createHolidayGroup('Holi', new DateTime('2027-03-10'), false, 8, [1, 2]);
            $this->fail('Expected HolidayGroupException');
        } catch (HolidayGroupException $e) {
            $this->assertSame(HolidayService::VALIDATION_ALL_LOCATIONS, $e->getReason());
            $this->assertNull($e->getLocation());
        }
        $this->assertSame([], $this->storedRows('Holi'));
    }

    public function testGroupClashNamesTheLocation(): void
    {
        TestDataService::populate($this->fixture);
        $this->assertSame(
            ['reason' => HolidayService::VALIDATION_CLASH, 'location' => ['id' => 2, 'name' => 'Kandy']],
            $this->holidayService->validateHolidayGroup(new DateTime('2027-04-01'), false, [1, 2], [])
        );
    }

    public function testOrgWideTargetClashesWithAnyRow(): void
    {
        TestDataService::populate($this->fixture);
        $this->assertSame(
            ['reason' => HolidayService::VALIDATION_CLASH, 'location' => null],
            $this->holidayService->validateHolidayGroup(new DateTime('2027-04-01'), false, [], [])
        );
        $this->assertNull($this->holidayService->validateHolidayGroup(new DateTime('2027-06-30'), false, [], []));
    }

    public function testCreateGroupWritesOneRowPerLocation(): void
    {
        TestDataService::populate($this->fixture);
        $rows = $this->holidayService->createHolidayGroup('Holi', new DateTime('2027-06-01'), false, 4, [2, 1]);
        $this->assertCount(2, $rows);
        $stored = $this->storedRows('Holi');
        $this->assertSame([1, 2], array_column($stored, 'location_id'));
        foreach ($stored as $row) {
            $this->assertSame(['2027-06-01', 0, 4], [$row['date'], $row['recurring'], $row['length']]);
        }

        $this->holidayService->createHolidayGroup('Vesak', new DateTime('2027-06-02'), true, 8, [1, 2, 3]);
        $this->assertSame([null], array_column($this->storedRows('Vesak'), 'location_id'));
        $this->assertSame(1, $this->storedRows('Vesak')[0]['recurring']);

        $this->holidayService->createHolidayGroup('Poson', new DateTime('2027-06-03'), false, 8, []);
        $this->assertSame([null], array_column($this->storedRows('Poson'), 'location_id'));
    }

    public function testUpdateGroupUnchangedIsValid(): void
    {
        TestDataService::populate($this->fixture);
        $rows = $this->holidayService->createHolidayGroup('Holi', new DateTime('2027-06-10'), false, 8, [1, 2]);
        $ids = $this->ids($rows);
        $saved = $this->holidayService->updateHolidayGroup(
            $rows[0],
            'Holi',
            new DateTime('2027-06-10'),
            false,
            8,
            [1, 2],
            null
        );
        $this->assertSame($ids, $this->ids($saved));
        $this->assertSame($ids, array_column($this->storedRows('Holi'), 'id'));
    }

    public function testUpdateGroupAddsAndRemovesOneLocation(): void
    {
        TestDataService::populate($this->fixture);
        $rows = $this->holidayService->createHolidayGroup('Holi', new DateTime('2027-06-10'), false, 8, [1, 2]);
        [$a] = $this->ids($rows);

        $saved = $this->holidayService->updateHolidayGroup($rows[0], 'Holi', new DateTime('2027-06-10'), false, 8, [1], null);
        $this->assertSame([$a], $this->ids($saved));
        $this->assertSame([[$a, 1]], array_map(fn ($r) => [$r['id'], $r['location_id']], $this->storedRows('Holi')));

        $saved = $this->holidayService->updateHolidayGroup($saved[0], 'Holi', new DateTime('2027-06-10'), false, 8, [1, 3], null);
        $stored = $this->storedRows('Holi');
        $this->assertCount(2, $saved);
        $this->assertSame($a, $stored[0]['id']);
        $this->assertSame([1, 3], array_column($stored, 'location_id'));
    }

    public function testUpdateGroupToOrgWideAndBack(): void
    {
        TestDataService::populate($this->fixture);
        $rows = $this->holidayService->createHolidayGroup('Holi', new DateTime('2027-06-10'), false, 8, [1, 2]);
        [$a] = $this->ids($rows);

        $saved = $this->holidayService->updateHolidayGroup($rows[1], 'Holi', new DateTime('2027-06-10'), false, 8, [], null);
        $this->assertSame([$a], $this->ids($saved));
        $this->assertSame([[$a, null]], array_map(fn ($r) => [$r['id'], $r['location_id']], $this->storedRows('Holi')));

        $saved = $this->holidayService->updateHolidayGroup($saved[0], 'Holi', new DateTime('2027-06-10'), false, 8, [1, 2], null);
        $stored = $this->storedRows('Holi');
        $this->assertCount(2, $saved);
        $this->assertSame([$a, 1], [$stored[0]['id'], $stored[0]['location_id']]);
        $this->assertSame(2, $stored[1]['location_id']);
    }

    public function testUpdateGroupDeletesExtraOrgWideRows(): void
    {
        TestDataService::populate($this->fixture);
        $first = $this->insertRow('Poya', '2027-06-20', null);
        $this->insertRow('Poya', '2027-06-20', null);
        $row = Doctrine::getEntityManager()->getRepository(Holiday::class)->find($first);

        $this->holidayService->updateHolidayGroup($row, 'Poya', new DateTime('2027-06-20'), false, 8, [1], null);
        $this->assertSame([[$first, 1]], array_map(fn ($r) => [$r['id'], $r['location_id']], $this->storedRows('Poya')));
    }

    public function testUpdateGroupMovesDateOfEveryRow(): void
    {
        TestDataService::populate($this->fixture);
        $row = Doctrine::getEntityManager()->getRepository(Holiday::class)->find(10);
        // 2027-01-26 (the brief's example) is taken by the org-wide recurring Republic Day, so 09-05 is used
        $saved = $this->holidayService->updateHolidayGroup(
            $row,
            'Harvest Day',
            new DateTime('2027-09-05'),
            true,
            8,
            [1, 2],
            null
        );
        $this->assertSame([10, 11], $this->ids($saved));
        $this->assertSame(['2027-09-05', '2027-09-05'], array_column($this->storedRows('Harvest Day'), 'date'));
    }

    public function testUpdateGroupOnlyTouchesLoadedIds(): void
    {
        TestDataService::populate($this->fixture);
        $rows = $this->holidayService->createHolidayGroup('Holi', new DateTime('2027-06-25'), false, 8, [1, 2]);
        [$a, $b] = $this->ids($rows);
        $c = $this->insertRow('Holi', '2027-06-25', 3);

        $this->holidayService->updateHolidayGroup($rows[0], 'Holi', new DateTime('2027-06-25'), false, 8, [1], [$a, $b]);
        $this->assertSame(
            [[$a, 1], [$c, 3]],
            array_map(fn ($r) => [$r['id'], $r['location_id']], $this->storedRows('Holi'))
        );
    }

    public function testValidateHolidayUnchangedForSingleRows(): void
    {
        TestDataService::populate($this->fixture);
        $this->assertNull($this->holidayService->validateHoliday($this->newHoliday('2027-06-30', false, 1)));
        $this->assertSame(
            HolidayService::VALIDATION_CLASH,
            $this->holidayService->validateHoliday($this->newHoliday('2027-04-01', false, 2))
        );
        $this->assertSame(
            HolidayService::VALIDATION_CLASH,
            $this->holidayService->validateHoliday($this->newHoliday('2027-03-10', false, null))
        );
        $this->assertSame(
            HolidayService::VALIDATION_ALL_LOCATIONS,
            $this->holidayService->validateHoliday($this->newHoliday('2021-08-20', false, 3))
        );
    }

    public function testFailedGroupWriteClearsCache(): void
    {
        TestDataService::populate($this->fixture);
        $key = HolidayService::LEAVE_HOLIDAYS_CACHE_KEY_PREFIX . '.test';
        $this->cache->get($key, fn () => 'cached');
        $this->assertTrue($this->cache->hasItem($key));

        $failingDao = new class () extends HolidayDao {
            private int $calls = 0;

            protected function persist($entity): void
            {
                if (++$this->calls === 2) {
                    throw new \RuntimeException('Second write fails');
                }
                parent::persist($entity);
            }
        };
        $holidayService = $this->getMockBuilder(HolidayService::class)
            ->onlyMethods(['getHolidayDao'])
            ->getMock();
        $holidayService->method('getHolidayDao')->willReturn($failingDao);

        try {
            $holidayService->createHolidayGroup('Holi', new DateTime('2027-06-15'), false, 8, [1, 2]);
            $this->fail('Expected RuntimeException');
        } catch (\RuntimeException $e) {
            $this->assertSame('Second write fails', $e->getMessage());
        }
        $this->assertFalse($this->cache->hasItem($key));
        $this->assertSame([], $this->storedRows('Holi'));
    }

    public function testHolidayGroupsListKeepsYearsApart(): void
    {
        TestDataService::populate($this->fixture);
        $harvest = fn (array $result) => array_values(array_filter(
            $result['items'],
            fn (array $item) => $item['rows'][0]->getName() === 'Harvest Day'
        ));

        $items = $harvest($this->holidayService->getHolidayGroups(
            new DateTime('2027-01-01'),
            new DateTime('2028-12-31'),
            null,
            false,
            0,
            0
        ));
        $this->assertCount(2, $items);
        $this->assertSame(['2027-09-05', '2028-09-05'], array_map(fn ($i) => $i['rows'][0]->getDate()->format('Y-m-d'), $items));

        $items = $harvest($this->holidayService->getHolidayGroups(
            new DateTime('2027-01-01'),
            new DateTime('2027-12-31'),
            null,
            false,
            0,
            0
        ));
        $this->assertCount(1, $items);
        $this->assertSame([10, 11], $items[0]['ids']);
        $this->assertSame(['Colombo', 'Kandy'], array_column($items[0]['locations'], 'name'));
    }

    public function testHolidayGroupsFilterSortAndPage(): void
    {
        TestDataService::populate($this->fixture);
        $from = new DateTime('2027-01-01');
        $to = new DateTime('2027-12-31');
        $names = fn (array $result) => array_map(fn (array $item) => $item['rows'][0]->getName(), $result['items']);

        $all = $this->holidayService->getHolidayGroups($from, $to, null, false, 0, 0);
        $this->assertSame(
            ['Republic Day', 'Local fair', 'Kandy Fair', 'Public Holiday', 'Home Holiday', 'Harvest Day'],
            $names($all)
        );
        $this->assertSame(6, $all['total']);

        $this->assertSame(['Local fair'], $names($this->holidayService->getHolidayGroups($from, $to, 3, false, 0, 0)));
        $this->assertSame(
            ['Republic Day', 'Public Holiday', 'Home Holiday'],
            $names($this->holidayService->getHolidayGroups($from, $to, null, true, 0, 0))
        );

        $page = $this->holidayService->getHolidayGroups($from, $to, null, false, 2, 1);
        $this->assertSame(['Local fair', 'Kandy Fair'], $names($page));
        $this->assertSame(6, $page['total']);
    }
}
