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
use OrangeHRM\Entity\OptionalHoliday;
use OrangeHRM\Framework\Services;
use OrangeHRM\Leave\Dao\OptionalHolidayDao;
use OrangeHRM\Leave\Service\HolidayGroupException;
use OrangeHRM\Leave\Service\HolidayService;
use OrangeHRM\Leave\Service\LeavePolicyService;
use OrangeHRM\Leave\Service\OptionalHolidayService;
use OrangeHRM\ORM\Doctrine;
use OrangeHRM\Pim\Service\EmployeeService;
use OrangeHRM\Tests\Util\KernelTestCase;
use OrangeHRM\Tests\Util\TestDataService;

/**
 * Fork patch (leave policy rules): which optional holidays apply to an employee (real database).
 *
 * @group Leave
 * @group Service
 */
class OptionalHolidayServiceTest extends KernelTestCase
{
    protected function setUp(): void
    {
        TestDataService::populate(
            Config::get(Config::PLUGINS_DIR) . '/orangehrmLeavePlugin/test/fixtures/OptionalHolidayService.yml'
        );
        $this->createKernelWithMockServices([
            Services::HOLIDAY_SERVICE => new HolidayService(),
            Services::EMPLOYEE_SERVICE => new EmployeeService(),
        ]);
    }

    public function testOrgWideAndOwnLocationMatchOtherLocationDoesNot(): void
    {
        $dates = (new OptionalHolidayService())->getOptionalHolidayDatesForEmployee(
            1,
            new DateTime('2026-12-01'),
            new DateTime('2026-12-31')
        );
        sort($dates);
        $this->assertSame(['2026-12-21', '2026-12-22'], $dates);
    }

    public function testEmployeeWithoutLocationGetsOrgWideOnly(): void
    {
        $dates = (new OptionalHolidayService())->getOptionalHolidayDatesForEmployee(
            2,
            new DateTime('2026-12-01'),
            new DateTime('2026-12-31')
        );
        $this->assertSame(['2026-12-21'], $dates);
    }

    public function testGetOptionalHolidayPicksStatuses(): void
    {
        $picks = $this->getPicks(1);

        $this->assertSame(
            [
                ['id' => 5, 'date' => '2027-01-14', 'name' => 'Past org-wide', 'status' => 'past'],
                ['id' => 6, 'date' => '2027-04-07', 'name' => 'Colombo taken', 'status' => 'taken'],
                ['id' => 8, 'date' => '2027-07-16', 'name' => 'Org-wide pending', 'status' => 'pending'],
                ['id' => 9, 'date' => '2027-10-29', 'name' => 'Colombo available', 'status' => 'available'],
            ],
            $picks
        );
    }

    public function testGetOptionalHolidayPicksEmployeeWithoutLocation(): void
    {
        $this->assertSame([5, 8], array_column($this->getPicks(2), 'id'));
    }

    public function testGetOptionalHolidayPicksWithoutConfiguredType(): void
    {
        $picks = $this->getPicks(1, null);

        $this->assertSame(['past', 'past', 'available', 'available'], array_column($picks, 'status'));
    }

    /**
     * @return array<int, array{id: int, name: string, date: string, location_id: int|null}>
     */
    private function storedOptionalRows(string $name): array
    {
        $rows = Doctrine::getEntityManager()->getConnection()->fetchAllAssociative(
            'SELECT id, name, date, location_id FROM ohrm_optional_holiday WHERE name = ? ORDER BY id',
            [$name]
        );
        return array_map(fn (array $row) => [
            'id' => (int)$row['id'],
            'name' => $row['name'],
            'date' => $row['date'],
            'location_id' => $row['location_id'] === null ? null : (int)$row['location_id'],
        ], $rows);
    }

    private function insertOptionalRow(string $name, string $date, ?int $locationId): int
    {
        $connection = Doctrine::getEntityManager()->getConnection();
        $connection->insert('ohrm_optional_holiday', ['name' => $name, 'date' => $date, 'location_id' => $locationId]);
        return (int)$connection->lastInsertId();
    }

    private function locationIdsOf(array $rows): array
    {
        return array_map(fn (OptionalHoliday $row) => $row->getLocation()?->getId(), $rows);
    }

    public function testOptionalGroupCreateSomeAllNone(): void
    {
        $service = new OptionalHolidayService();
        $rows = $service->createOptionalHolidayGroup('Fair', new DateTime('2028-02-10'), [2, 1, 2]);
        $this->assertSame([1, 2], $this->locationIdsOf($rows));
        $this->assertCount(2, $this->storedOptionalRows('Fair'));

        $rows = $service->createOptionalHolidayGroup('Fest', new DateTime('2028-02-11'), [1, 2, 3]);
        $this->assertSame([null], $this->locationIdsOf($rows));
        $this->assertCount(1, $this->storedOptionalRows('Fest'));

        $rows = $service->createOptionalHolidayGroup('Gala', new DateTime('2028-02-12'), []);
        $this->assertSame([null], $this->locationIdsOf($rows));
        $this->assertSame([null], array_column($this->storedOptionalRows('Gala'), 'location_id'));
    }

    public function testOptionalGroupClashNamesTheLocation(): void
    {
        $this->insertOptionalRow('Taken', '2028-03-01', 2);
        $service = new OptionalHolidayService();
        $this->assertSame(
            ['reason' => OptionalHolidayService::VALIDATION_CLASH, 'location' => ['id' => 2, 'name' => 'Kandy']],
            $service->validateOptionalHolidayGroup(new DateTime('2028-03-01'), [1, 2], [])
        );
        $this->assertNull($service->validateOptionalHolidayGroup(new DateTime('2028-03-01'), [1, 3], []));
        try {
            $service->createOptionalHolidayGroup('Fair', new DateTime('2028-03-01'), [1, 2]);
            $this->fail('Expected HolidayGroupException');
        } catch (HolidayGroupException $e) {
            $this->assertSame(OptionalHolidayService::VALIDATION_CLASH, $e->getReason());
            $this->assertSame(['id' => 2, 'name' => 'Kandy'], $e->getLocation());
        }
        $this->assertSame([], $this->storedOptionalRows('Fair'));
    }

    public function testOptionalOrgWideClashesWithAnyRow(): void
    {
        $service = new OptionalHolidayService();
        $this->insertOptionalRow('Taken', '2028-03-02', 3);
        $this->assertSame(
            ['reason' => OptionalHolidayService::VALIDATION_CLASH, 'location' => null],
            $service->validateOptionalHolidayGroup(new DateTime('2028-03-02'), [], [])
        );
        $this->insertOptionalRow('Everyone', '2028-03-03', null);
        $this->assertSame(
            ['reason' => OptionalHolidayService::VALIDATION_CLASH, 'location' => null],
            $service->validateOptionalHolidayGroup(new DateTime('2028-03-03'), [1], [])
        );
    }

    public function testOptionalUpdateAddsAndRemovesOneLocation(): void
    {
        $service = new OptionalHolidayService();
        $rows = $service->createOptionalHolidayGroup('Fair', new DateTime('2028-04-01'), [1, 2]);
        [$first, $second] = [$rows[0]->getId(), $rows[1]->getId()];

        $rows = $service->updateOptionalHolidayGroup($rows[0], 'Fair', new DateTime('2028-04-01'), [1], null);
        $this->assertSame([$first], array_map(fn ($r) => $r->getId(), $rows));
        $this->assertSame([$first], array_column($this->storedOptionalRows('Fair'), 'id'));

        $rows = $service->updateOptionalHolidayGroup($rows[0], 'Fair', new DateTime('2028-04-01'), [1, 3], null);
        $this->assertSame([1, 3], array_column($this->storedOptionalRows('Fair'), 'location_id'));
        $this->assertSame($first, $rows[0]->getId());
        $this->assertNotContains($second, array_column($this->storedOptionalRows('Fair'), 'id'));
    }

    public function testOptionalUpdateUnchangedIsValid(): void
    {
        $service = new OptionalHolidayService();
        $rows = $service->createOptionalHolidayGroup('Fair', new DateTime('2028-04-02'), [1, 2]);
        $ids = array_map(fn ($r) => $r->getId(), $rows);

        $saved = $service->updateOptionalHolidayGroup($rows[0], 'Fair', new DateTime('2028-04-02'), [1, 2], $ids);
        $this->assertSame($ids, array_map(fn ($r) => $r->getId(), $saved));
    }

    public function testOptionalUpdateOnlyTouchesLoadedIds(): void
    {
        $service = new OptionalHolidayService();
        $rows = $service->createOptionalHolidayGroup('Fair', new DateTime('2028-04-03'), [1, 2]);
        $loaded = array_map(fn ($r) => $r->getId(), $rows);
        $lateId = $this->insertOptionalRow('Fair', '2028-04-03', 3);

        $service->updateOptionalHolidayGroup($rows[0], 'Fair', new DateTime('2028-04-03'), [1], $loaded);
        $this->assertSame([$loaded[0], $lateId], array_column($this->storedOptionalRows('Fair'), 'id'));
    }

    public function testOptionalFailedWriteRollsBack(): void
    {
        $failingDao = new class () extends OptionalHolidayDao {
            private int $calls = 0;

            protected function persist($entity): void
            {
                if (++$this->calls === 2) {
                    throw new \RuntimeException('Second write fails');
                }
                parent::persist($entity);
            }
        };
        $service = $this->getMockBuilder(OptionalHolidayService::class)
            ->onlyMethods(['getOptionalHolidayDao'])
            ->getMock();
        $service->method('getOptionalHolidayDao')->willReturn($failingDao);

        try {
            $service->createOptionalHolidayGroup('Fair', new DateTime('2028-05-01'), [1, 2]);
            $this->fail('Expected RuntimeException');
        } catch (\RuntimeException $e) {
            $this->assertSame('Second write fails', $e->getMessage());
        }
        $this->assertSame([], $this->storedOptionalRows('Fair'));
    }

    public function testOptionalEveryLocationIsOrgWide(): void
    {
        $service = new OptionalHolidayService();
        $this->insertOptionalRow('Taken', '2028-06-01', 1);
        // [1, 2, 3] is every location, so it is org-wide and clashes with the row on any location
        $this->assertSame(
            ['reason' => OptionalHolidayService::VALIDATION_CLASH, 'location' => null],
            $service->validateOptionalHolidayGroup(new DateTime('2028-06-01'), [], [])
        );
        $this->expectException(HolidayGroupException::class);
        $service->createOptionalHolidayGroup('Fair', new DateTime('2028-06-01'), [3, 2, 1]);
    }

    public function testOptionalGroupsSortAndPage(): void
    {
        $this->insertOptionalRow('Colombo taken', '2027-04-07', 2);
        $service = new OptionalHolidayService();
        $list = fn (?int $locationId, bool $orgWide, string $field, string $order, int $limit, int $offset) => $service
            ->getOptionalHolidayGroups(
                new DateTime('2027-01-01'),
                new DateTime('2027-12-31'),
                $locationId,
                $orgWide,
                $field,
                $order,
                $limit,
                $offset
            );
        $names = fn (array $result) => array_map(fn ($g) => $g['rows'][0]->getName(), $result['items']);

        $result = $list(null, false, 'optionalHoliday.date', 'ASC', 0, 0);
        $this->assertSame(6, $result['total']);
        $this->assertSame(
            ['Org-wide, out of range', 'Past org-wide', 'Colombo taken', 'Kandy only 2027', 'Org-wide pending', 'Colombo available'],
            $names($result)
        );
        $this->assertSame(['Colombo', 'Kandy'], array_column($result['items'][2]['locations'], 'name'));

        $result = $list(null, false, 'optionalHoliday.date', 'DESC', 2, 1);
        $this->assertSame(6, $result['total']);
        $this->assertSame(['Org-wide pending', 'Kandy only 2027'], $names($result));

        $result = $list(null, false, 'optionalHoliday.name', 'ASC', 0, 0);
        $this->assertSame('Colombo available', $names($result)[0]);
        $this->assertSame('Past org-wide', $names($result)[5]);

        $this->assertSame(['Colombo taken', 'Kandy only 2027'], $names($list(2, false, 'optionalHoliday.date', 'ASC', 0, 0)));
        $this->assertSame(
            ['Org-wide, out of range', 'Past org-wide', 'Org-wide pending'],
            $names($list(null, true, 'optionalHoliday.date', 'ASC', 0, 0))
        );
    }

    private function getPicks(int $empNumber, ?int $optionalTypeId = 1): array
    {
        $policyService = $this->getMockBuilder(LeavePolicyService::class)
            ->onlyMethods(['getIntSetting'])
            ->getMock();
        $policyService->method('getIntSetting')->willReturn($optionalTypeId);
        $this->createKernelWithMockServices([
            Services::HOLIDAY_SERVICE => new HolidayService(),
            Services::EMPLOYEE_SERVICE => new EmployeeService(),
            LeavePolicyService::SERVICE_ID => $policyService,
        ]);
        return (new OptionalHolidayService())->getOptionalHolidayPicks(
            $empNumber,
            new DateTime('2027-01-06'),
            new DateTime('2027-12-31'),
            new DateTime('2027-06-14')
        );
    }
}
