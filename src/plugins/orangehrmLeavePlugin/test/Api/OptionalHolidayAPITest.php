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

use OrangeHRM\Config\Config;
use OrangeHRM\Core\Api\CommonParams;
use OrangeHRM\Core\Api\V2\Exception\InvalidParamException;
use OrangeHRM\Core\Service\DateTimeHelperService;
use OrangeHRM\Framework\Cache\FilesystemAdapter;
use OrangeHRM\Framework\Services;
use OrangeHRM\Leave\Api\OptionalHolidayAPI;
use OrangeHRM\Leave\Service\HolidayService;
use OrangeHRM\Leave\Service\OptionalHolidayService;
use OrangeHRM\ORM\Doctrine;
use OrangeHRM\Tests\Util\EndpointTestCase;
use OrangeHRM\Tests\Util\TestDataService;

/**
 * Real services over OptionalHolidayService.yml (Colombo 1, Kandy 2, Galle 3).
 * @group Leave
 * @group APIv2
 */
class OptionalHolidayAPITest extends EndpointTestCase
{
    protected function setUp(): void
    {
        TestDataService::populate(
            Config::get(Config::PLUGINS_DIR) . '/orangehrmLeavePlugin/test/fixtures/OptionalHolidayService.yml'
        );
        $cache = new FilesystemAdapter();
        $cache->clear();
        $this->createKernelWithMockServices([
            Services::CACHE => $cache,
            Services::DATETIME_HELPER_SERVICE => new DateTimeHelperService(),
            Services::HOLIDAY_SERVICE => new HolidayService(),
            OptionalHolidayService::SERVICE_ID => new OptionalHolidayService(),
        ]);
    }

    private function api(array $query = [], array $body = [], ?int $id = null): OptionalHolidayAPI
    {
        return new OptionalHolidayAPI(
            $this->getRequest($query, $body, $id === null ? [] : [CommonParams::PARAMETER_ID => $id])
        );
    }

    private function poyaBody(array $more = []): array
    {
        return array_merge(
            [OptionalHolidayAPI::PARAMETER_NAME => 'Poya', OptionalHolidayAPI::PARAMETER_DATE => '2027-08-10'],
            $more
        );
    }

    private function year(array $more = []): array
    {
        return array_merge(
            [OptionalHolidayAPI::FILTER_FROM_DATE => '2027-01-01', OptionalHolidayAPI::FILTER_TO_DATE => '2027-12-31'],
            $more
        );
    }

    private function storedPoya(): array
    {
        $rows = Doctrine::getEntityManager()->getConnection()->fetchAllAssociative(
            "SELECT id, location_id FROM ohrm_optional_holiday WHERE name = 'Poya' ORDER BY id"
        );
        return array_map(
            fn (array $row) => [(int)$row['id'], $row['location_id'] === null ? null : (int)$row['location_id']],
            $rows
        );
    }

    private function createPoya(array $locationIds): array
    {
        return $this->api([], $this->poyaBody([OptionalHolidayAPI::PARAMETER_LOCATION_IDS => $locationIds]))
            ->create()->normalize();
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
        $this->createPoya([1, 2]);
        $items = $this->api([
            OptionalHolidayAPI::FILTER_FROM_DATE => '2027-08-01',
            OptionalHolidayAPI::FILTER_TO_DATE => '2027-08-31',
        ])->getAll()->normalize();
        $this->assertCount(2, $items);
        $this->assertSame(['id', 'name', 'date', 'location'], array_keys($items[0]));
        $this->assertEqualsCanonicalizing(
            [['id' => 1, 'name' => 'Colombo'], ['id' => 2, 'name' => 'Kandy']],
            array_column($items, 'location')
        );
    }

    public function testGroupedListFilterPagingTotal(): void
    {
        $this->createPoya([2, 1]);
        $grouped = [OptionalHolidayAPI::FILTER_GROUPED => 'true'];
        $names = fn (array $items) => array_column($items, 'name');

        $result = $this->api($this->year($grouped + [OptionalHolidayAPI::FILTER_LOCATION_ID => 2]))->getAll();
        $items = $result->normalize();
        $this->assertSame(['Kandy only 2027', 'Poya'], $names($items));
        $this->assertEquals([['id' => 1, 'name' => 'Colombo'], ['id' => 2, 'name' => 'Kandy']], $items[1]['locations']);
        $this->assertCount(2, $items[1]['ids']);
        $this->assertArrayNotHasKey('location', $items[1]);
        $this->assertSame(2, $result->getMeta()->get(CommonParams::PARAMETER_TOTAL));

        $result = $this->api($this->year($grouped + [OptionalHolidayAPI::FILTER_ORG_WIDE_ONLY => 'true']))->getAll();
        $this->assertSame(['Org-wide, out of range', 'Past org-wide', 'Org-wide pending'], $names($result->normalize()));

        $result = $this->api($this->year($grouped + [CommonParams::PARAMETER_LIMIT => 2, CommonParams::PARAMETER_OFFSET => 1]))
            ->getAll();
        $this->assertSame(['Past org-wide', 'Colombo taken'], $names($result->normalize()));
        $this->assertSame(7, $result->getMeta()->get(CommonParams::PARAMETER_TOTAL));
    }

    public function testGroupedOptionalSortsByRequestedField(): void
    {
        $this->createPoya([1, 2]);
        $items = $this->api($this->year([
            OptionalHolidayAPI::FILTER_GROUPED => 'true',
            CommonParams::PARAMETER_SORT_FIELD => 'optionalHoliday.name',
            CommonParams::PARAMETER_SORT_ORDER => 'DESC',
        ]))->getAll()->normalize();
        $this->assertSame(
            [
                'Poya',
                'Past org-wide',
                'Org-wide, out of range',
                'Org-wide pending',
                'Kandy only 2027',
                'Colombo taken',
                'Colombo available',
            ],
            array_column($items, 'name')
        );
    }

    public function testGroupedRejectsEmployeeFilters(): void
    {
        $this->assertInvalidOn(OptionalHolidayAPI::FILTER_CURRENT_EMPLOYEE, fn () => $this->api($this->year([
            OptionalHolidayAPI::FILTER_GROUPED => 'true',
            OptionalHolidayAPI::FILTER_CURRENT_EMPLOYEE => 'true',
        ]))->getAll());
        $this->assertInvalidOn(OptionalHolidayAPI::FILTER_INCLUDE_ORG_WIDE, fn () => $this->api($this->year([
            OptionalHolidayAPI::FILTER_GROUPED => 'true',
            OptionalHolidayAPI::FILTER_LOCATION_ID => 1,
            OptionalHolidayAPI::FILTER_INCLUDE_ORG_WIDE => 'true',
        ]))->getAll());
    }

    public function testGetOneCarriesItsGroup(): void
    {
        $ids = $this->createPoya([1, 2])['ids'];
        $item = $this->api([], [], $ids[1])->getOne()->normalize();
        $this->assertSame($ids[1], $item['id']);
        $this->assertEquals(['id' => 2, 'name' => 'Kandy'], $item['location']);
        $this->assertSame($ids, $item['ids']);
        $this->assertEquals([['id' => 1, 'name' => 'Colombo'], ['id' => 2, 'name' => 'Kandy']], $item['locations']);
    }

    public function testCreateWithLocationIds(): void
    {
        $item = $this->createPoya([2, 1, 2]);
        $stored = $this->storedPoya();
        $this->assertSame([1, 2], array_column($stored, 1));
        $this->assertSame(array_column($stored, 0), $item['ids']);
        $this->assertSame($stored[0][0], $item['id']);
        $this->assertSame(['Poya', '2027-08-10'], [$item['name'], $item['date']]);
        $this->assertArrayNotHasKey('location', $item);

        foreach (['Vesak' => [1, 2, 3], 'Poson' => []] as $name => $locationIds) {
            $item = $this->api([], [
                OptionalHolidayAPI::PARAMETER_NAME => $name,
                OptionalHolidayAPI::PARAMETER_DATE => $name === 'Vesak' ? '2027-08-11' : '2027-08-12',
                OptionalHolidayAPI::PARAMETER_LOCATION_IDS => $locationIds,
            ])->create()->normalize();
            $this->assertCount(1, $item['ids']);
            $this->assertSame([], $item['locations']);
        }

        // old locationId still works (single-row path)
        $item = $this->api([], [
            OptionalHolidayAPI::PARAMETER_NAME => 'Esala',
            OptionalHolidayAPI::PARAMETER_DATE => '2027-08-13',
            OptionalHolidayAPI::PARAMETER_LOCATION_ID => 3,
        ])->create()->normalize();
        $this->assertEquals(['id' => 3, 'name' => 'Galle'], $item['location']);
        $this->assertArrayNotHasKey('ids', $item);

        // 2027-04-07 is taken in Colombo
        $this->assertInvalidOn(OptionalHolidayAPI::PARAMETER_DATE, fn () => $this->api([], [
            OptionalHolidayAPI::PARAMETER_NAME => 'Clash',
            OptionalHolidayAPI::PARAMETER_DATE => '2027-04-07',
            OptionalHolidayAPI::PARAMETER_LOCATION_IDS => [1, 2],
        ])->create(), OptionalHolidayService::VALIDATION_CLASH);
    }

    public function testLocationIdsRules(): void
    {
        $create = (new OptionalHolidayAPI($this->getRequest()))->getValidationRuleForCreate();
        $this->assertTrue($this->validate($this->poyaBody([OptionalHolidayAPI::PARAMETER_LOCATION_IDS => [1, 3]]), $create));
        $this->assertInvalidOn(
            OptionalHolidayAPI::PARAMETER_LOCATION_IDS,
            fn () => $this->validate($this->poyaBody([OptionalHolidayAPI::PARAMETER_LOCATION_IDS => [999]]), $create)
        );
        $update = (new OptionalHolidayAPI($this->getRequest()))->getValidationRuleForUpdate();
        $this->assertTrue($this->validate($this->poyaBody([
            CommonParams::PARAMETER_ID => 2,
            OptionalHolidayAPI::PARAMETER_LOCATION_IDS => [1],
            CommonParams::PARAMETER_IDS => [2],
        ]), $update));
        $list = (new OptionalHolidayAPI($this->getRequest()))->getValidationRuleForGetAll();
        $this->assertTrue($this->validate($this->year([OptionalHolidayAPI::FILTER_GROUPED => 'true']), $list));
    }

    public function testUpdateGroupViaApi(): void
    {
        $ids = $this->createPoya([1, 2])['ids'];
        [$a, $b] = $ids;

        $item = $this->api([], $this->poyaBody([
            OptionalHolidayAPI::PARAMETER_LOCATION_IDS => [2],
            CommonParams::PARAMETER_IDS => $ids,
        ]), $a)->update()->normalize();
        $this->assertSame($b, $item['id']);
        $this->assertSame([[$b, 2]], $this->storedPoya());

        $item = $this->api([], $this->poyaBody([OptionalHolidayAPI::PARAMETER_LOCATION_IDS => [2, 3]]), $b)
            ->update()->normalize();
        $stored = $this->storedPoya();
        $this->assertSame($b, $stored[0][0]);
        $this->assertSame([2, 3], array_column($stored, 1));
        $this->assertSame(array_column($stored, 0), $item['ids']);
        $this->assertEquals([['id' => 3, 'name' => 'Galle'], ['id' => 2, 'name' => 'Kandy']], $item['locations']);
    }

    public function testUpdateWhenLoadedIdsLackTheUrlId(): void
    {
        [$a, $b] = $this->createPoya([1, 2])['ids'];
        $this->assertInvalidOn(CommonParams::PARAMETER_IDS, fn () => $this->api([], $this->poyaBody([
            OptionalHolidayAPI::PARAMETER_LOCATION_IDS => [1],
            CommonParams::PARAMETER_IDS => [$b],
        ]), $a)->update());
        $this->assertSame([[$a, 1], [$b, 2]], $this->storedPoya());
    }

    public function testUpdateWithoutLocationIdsKeepsSingleRowPath(): void
    {
        $item = $this->api([], [
            OptionalHolidayAPI::PARAMETER_NAME => 'Colombo renamed',
            OptionalHolidayAPI::PARAMETER_DATE => '2026-12-22',
            OptionalHolidayAPI::PARAMETER_LOCATION_ID => 1,
        ], 2)->update()->normalize();
        $this->assertSame(['id', 'name', 'date', 'location'], array_keys($item));
        $this->assertSame('Colombo renamed', $item['name']);
    }
}
