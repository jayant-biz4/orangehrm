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

namespace OrangeHRM\Tests\Leave\Dao;

use DateTime;
use OrangeHRM\Config\Config;
use OrangeHRM\Entity\Holiday;
use OrangeHRM\Leave\Dao\HolidayDao;
use OrangeHRM\Leave\Dto\HolidaySearchFilterParams;
use OrangeHRM\ORM\Doctrine;
use OrangeHRM\Tests\Util\TestCase;
use OrangeHRM\Tests\Util\TestDataService;

/**
 * @group Leave
 * @group Dao
 */
class HolidayDaoTest extends TestCase
{
    private HolidayDao $holidayDao;
    private string $fixture;

    protected function setUp(): void
    {
        $this->holidayDao = new HolidayDao();
        $this->fixture = Config::get(Config::PLUGINS_DIR) . '/orangehrmLeavePlugin/test/fixtures/HolidayDao.yml';
        TestDataService::populate($this->fixture);
    }

    public function testGetHolidayById(): void
    {
        $holiday = $this->holidayDao->getHolidayById(1);

        $this->assertTrue($holiday instanceof Holiday);
        $this->assertEquals(1, $holiday->isRecurring());
        $this->assertEquals("2010-05-27", $holiday->getDate()->format('Y-m-d'));
    }

    public function testSaveHoliday(): void
    {
        /** @var Holiday $holiday */
        $holiday = TestDataService::fetchObject(Holiday::class, 1);

        $holiday->setLength(4);
        $holiday->setRecurring(false);
        $holiday->setDate(new DateTime("2010-05-30"));

        $this->holidayDao->saveHoliday($holiday);
        /** @var Holiday $savedHoliday */
        $savedHoliday = TestDataService::fetchObject(Holiday::class, $holiday->getId());

        $this->assertEquals($holiday->getLength(), $savedHoliday->getLength());
        $this->assertEquals($holiday->isRecurring(), $savedHoliday->isRecurring());
        $this->assertEquals($holiday->getDate(), $savedHoliday->getDate());
    }

    public function testSaveHolidayWithNoId(): void
    {
        $holiday = new Holiday();
        $holiday->setLength(4);
        $holiday->setName("for dummies");

        $savedHoliday = $this->holidayDao->saveHoliday($holiday);

        $this->assertEquals($holiday->getName(), $savedHoliday->getName());
        $this->assertIsInt($holiday->getId());
    }

    public function testSearchHolidaysWithoutFromToDates(): void
    {
        $holidaySearchFilterParams = new HolidaySearchFilterParams();
        $holidays = $this->holidayDao->searchHolidays($holidaySearchFilterParams);

        $this->assertCount(6, $holidays);
        foreach ($holidays as $holiday) {
            $this->assertTrue($holiday->isRecurring());
        }
    }

    public function testSearchHolidaysWithoutFromToDatesAndExcludeRecurring(): void
    {
        $holidaySearchFilterParams = new HolidaySearchFilterParams();
        $holidaySearchFilterParams->setExcludeRecurring(true);
        $holidays = $this->holidayDao->searchHolidays($holidaySearchFilterParams);

        $this->assertCount(0, $holidays);
    }

    public function testSearchHolidaysWithoutFromDateAndExcludeRecurring(): void
    {
        $holidaySearchFilterParams = new HolidaySearchFilterParams();
        $holidaySearchFilterParams->setToDate(new DateTime('2021-07-25'));
        $holidaySearchFilterParams->setExcludeRecurring(true);
        $holidays = $this->holidayDao->searchHolidays($holidaySearchFilterParams);

        $this->assertCount(0, $holidays);
    }

    public function testSearchHolidaysWithoutToDateAndExcludeRecurring(): void
    {
        $holidaySearchFilterParams = new HolidaySearchFilterParams();
        $holidaySearchFilterParams->setFromDate(new DateTime('2021-07-23'));
        $holidaySearchFilterParams->setExcludeRecurring(true);
        $holidays = $this->holidayDao->searchHolidays($holidaySearchFilterParams);

        $this->assertCount(0, $holidays);
    }

    public function testSearchHolidaysExcludeRecurring(): void
    {
        $holidaySearchFilterParams = new HolidaySearchFilterParams();
        $holidaySearchFilterParams->setFromDate(new DateTime('2010-05-28'));
        $holidaySearchFilterParams->setToDate(new DateTime('2010-08-28'));
        $holidaySearchFilterParams->setExcludeRecurring(true);
        $holidays = $this->holidayDao->searchHolidays($holidaySearchFilterParams);

        $this->assertCount(2, $holidays);
        $this->assertEquals('Fullmoon Day', $holidays[0]->getName());
        $this->assertEquals('Personal Holiday', $holidays[1]->getName());

        $holidaySearchFilterParams->setFromDate(new DateTime('2010-05-28'));
        $holidaySearchFilterParams->setToDate(new DateTime('2010-08-27'));
        $holidaySearchFilterParams->setExcludeRecurring(true);
        $holidays = $this->holidayDao->searchHolidays($holidaySearchFilterParams);
        $this->assertCount(1, $holidays);
        $this->assertEquals('Fullmoon Day', $holidays[0]->getName());

        $holidaySearchFilterParams->setFromDate(new DateTime('2010-08-28'));
        $holidaySearchFilterParams->setToDate(new DateTime('2010-08-28'));
        $holidaySearchFilterParams->setExcludeRecurring(true);
        $holidays = $this->holidayDao->searchHolidays($holidaySearchFilterParams);
        $this->assertCount(1, $holidays);
        $this->assertEquals('Personal Holiday', $holidays[0]->getName());
    }

    public function testSearchHolidays(): void
    {
        $holidaySearchFilterParams = new HolidaySearchFilterParams();
        $holidaySearchFilterParams->setFromDate(new DateTime('2010-05-27'));
        $holidaySearchFilterParams->setToDate(new DateTime('2010-08-28'));
        $holidays = $this->holidayDao->searchHolidays($holidaySearchFilterParams);

        $this->assertCount(8, $holidays);
        $this->assertEquals('Public Holiday', $holidays[0]->getName());
        $this->assertEquals('Fullmoon Day', $holidays[1]->getName());
        $this->assertEquals('Home Holiday', $holidays[2]->getName());
        $this->assertEquals('Personal Holiday', $holidays[3]->getName());
        $this->assertEquals('Sports Day', $holidays[4]->getName());
        $this->assertEquals('Father`s Day', $holidays[5]->getName());
        $this->assertEquals('Colombo Day', $holidays[6]->getName());
        $this->assertEquals('Christmas Day', $holidays[7]->getName());
    }

    public function testGetHolidayByDate(): void
    {
        $holiday = $this->holidayDao->getHolidayByDate(new DateTime('2010-05-27'));
        $this->assertEquals('Public Holiday', $holiday->getName());

        $holiday = $this->holidayDao->getHolidayByDate(new DateTime('2011-05-27'));
        $this->assertEquals('Public Holiday', $holiday->getName());

        $holiday = $this->holidayDao->getHolidayByDate(new DateTime('2021-05-27'));
        $this->assertEquals('Public Holiday', $holiday->getName());

        $holiday = $this->holidayDao->getHolidayByDate(new DateTime('2000-07-25'));
        $this->assertEquals('Father`s Day', $holiday->getName());

        $holiday = $this->holidayDao->getHolidayByDate(new DateTime('2021-07-25'));
        // Not getting `Constitution Day` since `Father`s Day` added as recurring but same date in fixtures
        $this->assertEquals('Father`s Day', $holiday->getName());
    }

    private function ids(array $holidays): array
    {
        return array_map(fn (Holiday $h) => $h->getId(), $holidays);
    }

    public function testGetHolidayForLocationByDateOrgWide(): void
    {
        $this->assertEquals(8, $this->holidayDao->getHolidayForLocationByDate(new DateTime('2021-12-25'), 1)->getId());
    }

    public function testGetHolidayForLocationByDateOwnLocation(): void
    {
        $this->assertEquals(11, $this->holidayDao->getHolidayForLocationByDate(new DateTime('2021-08-20'), 1)->getId());
        $this->assertEquals(10, $this->holidayDao->getHolidayForLocationByDate(new DateTime('2021-08-20'), 2)->getId());
    }

    public function testGetHolidayForLocationByDateIgnoresOtherLocationRecurring(): void
    {
        $this->assertNull($this->holidayDao->getHolidayForLocationByDate(new DateTime('2022-09-10'), 2));
        $this->assertEquals(9, $this->holidayDao->getHolidayForLocationByDate(new DateTime('2022-09-10'), 1)->getId());
    }

    public function testGetHolidayForLocationByDateNoLocation(): void
    {
        $this->assertNull($this->holidayDao->getHolidayForLocationByDate(new DateTime('2021-08-20'), null));
        $this->assertEquals(8, $this->holidayDao->getHolidayForLocationByDate(new DateTime('2021-12-25'), null)->getId());
    }

    public function testSearchHolidaysLocationFilters(): void
    {
        $params = new HolidaySearchFilterParams();
        $params->setFromDate(new DateTime('2021-01-01'));
        $params->setToDate(new DateTime('2021-12-31'));

        $params->setLocationFilter(HolidaySearchFilterParams::LOCATION_FILTER_LOCATION, 1);
        $this->assertEquals([11, 9], $this->ids($this->holidayDao->searchHolidays($params)));

        $params->setLocationFilter(HolidaySearchFilterParams::LOCATION_FILTER_ORG_WIDE);
        $ids = $this->ids($this->holidayDao->searchHolidays($params));
        $this->assertContains(8, $ids);
        foreach ([9, 10, 11] as $id) {
            $this->assertNotContains($id, $ids);
        }

        $params->setLocationFilter(HolidaySearchFilterParams::LOCATION_FILTER_EFFECTIVE, 2);
        $ids = $this->ids($this->holidayDao->searchHolidays($params));
        $this->assertContains(10, $ids);
        $this->assertContains(8, $ids);
        $this->assertNotContains(9, $ids);
        $this->assertNotContains(11, $ids);

        $params->setLocationFilter(null);
        $ids = $this->ids($this->holidayDao->searchHolidays($params));
        foreach ([8, 9, 10, 11] as $id) {
            $this->assertContains($id, $ids);
        }
    }

    public function testGetSameDateHolidaysDated(): void
    {
        $ids = $this->ids($this->holidayDao->getSameDateHolidays(new DateTime('2021-08-20'), false, null));
        sort($ids);
        $this->assertEquals([10, 11], $ids);
        $this->assertEquals([10], $this->ids($this->holidayDao->getSameDateHolidays(new DateTime('2021-08-20'), false, 11)));
    }

    public function testGetSameDateHolidaysRecurringMatch(): void
    {
        $this->assertEquals([8], $this->ids($this->holidayDao->getSameDateHolidays(new DateTime('2030-12-25'), false, null)));
        $this->assertEquals([9], $this->ids($this->holidayDao->getSameDateHolidays(new DateTime('2030-09-10'), true, null)));
    }

    public function testGetLocationCount(): void
    {
        $this->assertEquals(2, $this->holidayDao->getLocationCount());
    }

    public function testDeleteHolidays(): void
    {
        $toTobedeletedIds = [1, 2];
        $result = $this->holidayDao->deleteHolidays($toTobedeletedIds);
        $this->assertEquals(2, $result);
    }

    public function testSameDateHolidaysExcludesIdList(): void
    {
        $date = new DateTime('2021-08-20');
        $this->assertSame([], $this->holidayDao->getSameDateHolidays($date, false, [10, 11]));
        $this->assertEquals([11], $this->ids($this->holidayDao->getSameDateHolidays($date, false, [10])));
        $this->assertEquals([10, 11], $this->ids($this->holidayDao->getSameDateHolidays($date, false, [])));
    }

    public function testGetAllLocationIds(): void
    {
        $this->assertSame([1, 2], $this->holidayDao->getAllLocationIds());
    }

    public function testGetGroupOf(): void
    {
        $connection = Doctrine::getEntityManager()->getConnection();
        $connection->insert('ohrm_holiday', [
            'description' => 'Christmas Day', 'date' => '2025-12-25', 'recurring' => 1, 'length' => 8, 'location_id' => 2,
        ]);
        $other = (int)$connection->lastInsertId();
        $connection->insert('ohrm_holiday', [
            'description' => 'Christmas Day', 'date' => '2025-12-25', 'recurring' => 1, 'length' => 4, 'location_id' => 1,
        ]);
        $this->assertSame([8, $other], $this->ids($this->holidayDao->getGroupOf($this->holidayDao->getHolidayById(8))));
        $this->assertSame([10], $this->ids($this->holidayDao->getGroupOf($this->holidayDao->getHolidayById(10))));
    }

    public function testFailedGroupWriteRollsBack(): void
    {
        $connection = Doctrine::getEntityManager()->getConnection();
        $before = $connection->fetchAllAssociative('SELECT * FROM ohrm_holiday ORDER BY id');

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
        $rows = [];
        foreach ([1, 2] as $locationId) {
            $holiday = new Holiday();
            $holiday->setName('Holi');
            $holiday->setDate(new DateTime('2027-03-25'));
            $holiday->setRecurring(false);
            $holiday->setLength(8);
            $holiday->getDecorator()->setLocationById($locationId);
            $rows[] = $holiday;
        }

        try {
            $failingDao->writeHolidayGroup($rows, [1]);
            $this->fail('Expected RuntimeException');
        } catch (\RuntimeException $e) {
            $this->assertSame('Second write fails', $e->getMessage());
        }
        $this->assertSame($before, $connection->fetchAllAssociative('SELECT * FROM ohrm_holiday ORDER BY id'));
    }

    public function testWriteHolidayGroupSavesAndDeletes(): void
    {
        $holiday = new Holiday();
        $holiday->setName('Holi');
        $holiday->setDate(new DateTime('2027-03-25'));
        $holiday->setRecurring(false);
        $holiday->setLength(8);
        $this->holidayDao->writeHolidayGroup([$holiday], [1]);

        $this->assertNull($this->holidayDao->getHolidayById(1));
        $this->assertSame('Holi', $this->holidayDao->getHolidayById($holiday->getId())->getName());
    }
}
